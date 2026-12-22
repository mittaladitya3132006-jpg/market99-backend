<?php
// app/Jobs/ProcessSaleBill.php

namespace App\Jobs;

use App\Services\ApiConfigService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessSaleBill implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public int $backoff = 30;

    private const MAX_MANUAL_RETRIES = 3;

    private const DB_CONN = 'sqlsrv';

    private string $slHeadTable;
    private string $slTransactionTable;
    private string $slMpmTable;

    // ── Store payload for failed logging ──────────────────────────────
    private ?array $lastPayload = null;

    public function __construct(
        public readonly array $orderData,
        public readonly int $userId = 0,
    ) {
        $finYearSuffix = $this->getCurrentFinYearSuffix();
        $this->slHeadTable = "sl_head{$finYearSuffix}";
        $this->slTransactionTable = "sl_transaction{$finYearSuffix}";
        $this->slMpmTable = "sl_mpm{$finYearSuffix}";
    }

    // =========================================================================
    //  QUEUE HANDLE
    // =========================================================================

    public function handle(ApiConfigService $apiConfigService): void
    {
        $invoiceNo = $this->orderData['Party_Order_No'] ?? 'N/A';


            $terminalCode = $this->orderData['Terminal_Code'] ?? null;
            $branchCode = $this->orderData['Branch_Code'] ?? null;

            if ($terminalCode === 'C' && (string) $branchCode === '5080') {
                return;
            }

        Log::info('[Job:SaleBill] Started', [
            'attempt' => $this->attempts(),
            'invoice_no' => $invoiceNo,
        ]);

        try {
            // ── Check if already synced ──────────────────────────────
            $existing = DB::connection(self::DB_CONN)
                ->table($this->slHeadTable)
                ->where('invoice_no', $invoiceNo)
                ->first();

            if ($existing && $existing->sync_status == 1) {
                Log::info('[Job:SaleBill] Already synced, skipping', [
                    'invoice_no' => $invoiceNo,
                    'erp_invoice' => $existing->erp_invoice_no,
                ]);
                return;
            }
            if ($existing && $existing->sync_status == 3) {
                Log::info('[Job:SaleBill] Permanently failed (max retries exhausted), skipping', [
                    'invoice_no' => $invoiceNo,
                    'sync_error' => $existing->sync_error,
                ]);
                return;
            }
            if ($existing && !empty($existing->erp_invoice_no)) {
                Log::info('[Job:SaleBill] erp_invoice_no already set, skipping entirely', [
                    'invoice_no' => $invoiceNo,
                    'erp_invoice_no' => $existing->erp_invoice_no,
                ]);
                return;
            }
            // ── Lock the record ──────────────────────────────────────
            DB::connection(self::DB_CONN)
                ->table($this->slHeadTable)
                ->where('invoice_no', $invoiceNo)
                ->update([
                    'sync_locked' => 1,
                    'sync_locked_at' => Carbon::now()->toDateTimeString(),
                    'sync_status' => 0,
                    'sync_retry' => DB::raw('sync_retry + 1'),
                ]);

            // ── Build payload ────────────────────────────────────────
            $payload = $this->buildPayload($this->orderData);
            $this->lastPayload = $payload; 
            Log::info('[Job:SaleBill] Payload built', [
                'invoice_no' => $invoiceNo,
                'items_count' => count($payload['LstItems'] ?? []),
                'tender_count' => count($payload['TenderDetails'] ?? []),
            ]);

            // ── Log payload in debug mode ────────────────────────────
            if (config('app.debug')) {
                Log::debug('[Job:SaleBill] Payload', [
                    'invoice_no' => $invoiceNo,
                    'payload' => $payload,
                ]);
            }

            // ── Call Sale Bill API ──────────────────────────────────
            $result = $apiConfigService->call('ERP_SALE_BILL', $payload);

            if (! $result['success']) {
                throw new \RuntimeException(
                    'Sale Bill HTTP error: ' . json_encode($result['response'] ?? [])
                );
            }

            $response = $result['response'];

            if (! ($response['Status'] ?? false)) {
                throw new \RuntimeException(
                    'Sale Bill failed: ' . ($response['Message'] ?? 'Unknown error')
                );
            }

            // ── Update sl_head ──────────────────────────────────────
            DB::connection(self::DB_CONN)->beginTransaction();
            try {
                $this->updateSlHead($invoiceNo, $response);
                DB::connection(self::DB_CONN)->commit();
            } catch (\Throwable $e) {
                DB::connection(self::DB_CONN)->rollBack();
                throw $e;
            }

            Log::info('[Job:SaleBill] Completed successfully', [
                'invoice_no' => $invoiceNo,
                'erp_invoice' => $response['Invoice_No'] ?? null,
            ]);

        } catch (\Throwable $e) {
            $errorMessage = $e->getMessage();

            $current = DB::connection(self::DB_CONN)
                ->table($this->slHeadTable)
                ->where('invoice_no', $invoiceNo)
                ->first();

            $retryCount = $current->sync_retry ?? 1;

            Log::error('[Job:SaleBill] Failed', [
                'invoice_no' => $invoiceNo,
                'error' => $errorMessage,
                'attempt' => $this->attempts(),
                'db_retry_count' => $retryCount,
                'payload' => $this->lastPayload, 
            ]);

            if ($retryCount >= self::MAX_MANUAL_RETRIES) {
                // ── Permanently failed — max retries exhausted ──────────
                Log::error('[Job:SaleBill] Max manual retries exhausted', [
                    'invoice_no' => $invoiceNo,
                    'error' => $errorMessage,
                    'db_retry_count' => $retryCount,
                ]);

                // ── Save failed payload to file exactly once, here ──────
                $this->logFailedPayload($invoiceNo, $errorMessage, true);

                DB::connection(self::DB_CONN)
                    ->table($this->slHeadTable)
                    ->where('invoice_no', $invoiceNo)
                    ->update([
                        'sync_status' => 3, // permanently failed
                        'sync_locked' => 0,
                        'sync_error' => 'Max retries: ' . $errorMessage,
                        'updated_at' => Carbon::now()->toDateTimeString(),
                    ]);
            } else {
                DB::connection(self::DB_CONN)
                    ->table($this->slHeadTable)
                    ->where('invoice_no', $invoiceNo)
                    ->update([
                        'sync_status' => 2,
                        'sync_error' => $errorMessage,
                        'updated_at' => Carbon::now()->toDateTimeString(),
                    ]);
            }

            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        $invoiceNo = $this->orderData['Party_Order_No'] ?? null;
        $errorMessage = $e->getMessage();

        Log::error('[Job:SaleBill] All retries exhausted (queue worker path)', [
            'invoice_no' => $invoiceNo,
            'error' => $errorMessage,
            'payload' => $this->lastPayload,
        ]);

        if (! $invoiceNo) {
            return;
        }

        $existing = DB::connection(self::DB_CONN)
            ->table($this->slHeadTable)
            ->where('invoice_no', $invoiceNo)
            ->first();

        if ($existing && $existing->sync_status == 3) {
            return;
        }

        $this->logFailedPayload($invoiceNo, $errorMessage, true);

        DB::connection(self::DB_CONN)
            ->table($this->slHeadTable)
            ->where('invoice_no', $invoiceNo)
            ->update([
                'sync_status' => 3,
                'sync_locked' => 0,
                'sync_error' => 'Max retries: ' . $errorMessage,
                'updated_at' => Carbon::now()->toDateTimeString(),
            ]);
    }

    // =========================================================================
    //  LOG FAILED PAYLOAD TO SEPARATE FILE
    // =========================================================================

    private function logFailedPayload(?string $invoiceNo, string $error, bool $isFinal = false): void
    {
        if (empty($this->lastPayload)) {
            return;
        }

        try {
            $logData = [
                'timestamp' => Carbon::now()->toDateTimeString(),
                'invoice_no' => $invoiceNo,
                'attempt' => $this->attempts(),
                'is_final_attempt' => $isFinal,
                'error' => $error,
                'payload' => $this->lastPayload,
            ];

            // ── Log to separate channel ──────────────────────────────
            Log::channel('sale_bill_failed')->error('Failed Sale Bill Payload', $logData);

            // ── Also save as JSON file for easy debugging ─────────────
            $filename = storage_path("logs/failed_payloads/{$invoiceNo}_" . date('Y-m-d') . '.json');
            $directory = dirname($filename);

            if (! is_dir($directory)) {
                mkdir($directory, 0777, true);
            }

            file_put_contents(
                $filename,
                json_encode($logData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            );

            Log::info('[Job:SaleBill] Failed payload saved', [
                'invoice_no' => $invoiceNo,
                'file' => $filename,
            ]);

        } catch (\Throwable $e) {
            Log::error('[Job:SaleBill] Failed to log payload', [
                'invoice_no' => $invoiceNo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // =========================================================================
    //  BUILD PAYLOAD
    // =========================================================================

    private function buildPayload(array $d): array
    {
        $branch = DB::connection(self::DB_CONN)
            ->table('branches')
            ->where('branch_code', $d['Branch_Code'])
            ->first();

        if (!$branch || empty($branch->Fin_Act_Code)) {
            throw new \Exception(
                "Account user code not found for branch {$d['Branch_Code']}"
            );
        }

        $partyUserCode = (int) ($branch->Fin_Act_Code ?? 0);

        $invoiceNo = $d['Party_Order_No'] ?? null;

        // ── Fetch doc_type from sl_head for SL/SR decision ──────────
        $headRow = $invoiceNo
            ? DB::connection(self::DB_CONN)
                ->table($this->slHeadTable)
                ->where('invoice_no', $invoiceNo)
                ->first()
            : null;

        $docType = (int) ($headRow->doc_type ?? 0);
        $seriesPrefix = match ($docType) {
            1 => 'J',
            2 => 'B',
            3 => 'R',
            default => 'J',
        };
        // ── Fetch transaction data for discount/scheme ──────────────
        $transactionRows = $invoiceNo
            ? DB::connection(self::DB_CONN)
                ->table($this->slTransactionTable)
                ->where('invoice_no', $invoiceNo)
                ->get()
                ->keyBy('item_code')
            : collect();

        // ── Fetch tender/payment mode data ───────────────────────────
        $mpmRows = $invoiceNo
            ? DB::connection(self::DB_CONN)
                ->table($this->slMpmTable)
                ->where('invoice_no', $invoiceNo)
                ->get()
            : collect();

        // ── Asli POS bill date/time — seedha sl_head.pos_bill_saved_at se
        // (yehi headRow already upar query hua hai doc_type ke liye).
        // $d['Order_Date'] sirf fallback hai (agar caller ne khud kuch
        // pass kiya ho ya pos_bill_saved_at kisi wajah se null nikle).
        // NOTE: 'order_date' column sl_head me exist nahi karta, isliye
        // pehle ye hamesha aaj ki date (sync-time) bhej raha tha ERP ko
        // yehi is fix ka reason hai. ──────────────────────────────────
        $posBillSavedAt = $headRow->pos_bill_saved_at ?? null;

        $billDate = $posBillSavedAt
            ? Carbon::parse($posBillSavedAt)->format('d/m/Y')
            : ($d['Order_Date'] ?? Carbon::now()->format('d/m/Y'));

        $posBillTimestamp = $posBillSavedAt
            ? Carbon::parse($posBillSavedAt)->format('d/m/Y H:i:s')
            : null;

        $tenderTotal = $mpmRows->sum(fn ($row) => (float) ($row->amount ?? 0));

        return [
            'Doc_Type' => $d['Order_Type'] ?? '',
            'Doc_Code' => 0,
            'DeliveryAt' => '',
            'Remarks1' => trim(
                ($d['Remarks'] ?? '')
                . ($posBillTimestamp ? ' | POS Bill: ' . $posBillTimestamp : '')
            ),
            'Remarks2' => $invoiceNo ?? '',
            'Remarks3' => $tenderTotal,
            'Insurance_Policy_No' => '',
            'Sale_BillNo' => '',
            'Ext_Bill_No' => $d['Ext_Bill_No'] ?? '',
            'CreditDays' => 0.0,
            'Sale_Bill_Date' => $billDate,
            'Declaration_No' => '',
            'DeliveryAdd1' => $d['Shipping_Address1'] ?? '',
            'DeliveryAdd2' => $d['Shipping_Address2'] ?? '',
            'Cases' => null,
            'Weight' => null,
            'OrderNo' => $invoiceNo ?? '',
            'OrderDate' => $billDate,
            'AgentName' => $d['Agent_Name'] ?? '',
            'CostCenter' => '',
            'PVTMark' => '',
            'Order_Id' => '',
            'Tax_Form_Name' => '',
            'Gst_State_Code' => '',
            'GRNo' => '',
            'GRDate' => '',
            'BillSeries' => $seriesPrefix . substr((string) ($d['Branch_Code'] ?? ''), 1),
            'Bill_Number' => 0,
            'Bill_Date' => $billDate,
            'WayBillNo' => '',
            'CurrencyName' => null,
            'ExchangeRate' => 0.0,
            'PartyUserCode' => $partyUserCode ?? '',
            'ActEntryPartyUserCode' => $d['ActEntryPartyUserCode'] ?? '',
            'BranchCode' => $d['Branch_Code'] ?? 0,
            'BranchShortName' => $d['Branch_Short_Name'] ?? '',
            'Godown_Name' => '',
            'TransporterName' => $d['Transport_Name'] ?? '',
            'TransportMode' => '',
            'RCU_Mem_Prefix' => $d['RCU_Mem_Prefix'] ?? '',
            'RCU_Mem_Number' => $d['RCU_Mem_Number'] ?? 0,
            'RCU_Mobile_No' => $d['RCU_Mobile_No'] ?? '',
            'RCU_Email' => $d['RCU_Email'] ?? '',
            'RCU_First_Name' => $d['RCU_First_Name'] ?? '',
            'RCU_Last_Name' => $d['RCU_Last_Name'] ?? '',
            'RCU_State' => $d['RCU_State'] ?? '',
            'RCU_PinCode' => $d['RCU_PinCode'] ?? '',
            'RCU_Country' => $d['RCU_Country'] ?? '',
            'RCU_City' => $d['RCU_City'] ?? '',
            'Billing_Address1' => $d['Billing_Address1'] ?? '',
            'Billing_Address2' => $d['Billing_Address2'] ?? '',
            'Challan_No' => '',
            'Challan_Date' => '',
            'CD_P' => 0.0,
            'SpCD_P' => 0.0,
            'TD_P' => 0.0,
            'Freight' => 0.0,
            'SpDiscountRs' => 0.0,
            'Adjustment_Rs' => 0.0,
            'Handling' => 0.0,
            'Token_No' => '',
            'PaymentMode' => $d['Payment_Method'] ?? '',
            'Tax_Region' => '',
            'Ext_NetSale_Value' => 0.0,
            'STBranchCode' => '',
            'InvoiceType' => '',
            'BillingAddress' => [
                'Mobile_No' => $d['Billing_MobileNo'] ?? '',
                'Contact_Person_Name' => $d['Billing_ContactPerson'] ?? '',
                'Company_Name' => $d['Company_Name'] ?? '',
                'Country_Name' => $d['Billing_Country'] ?? '',
                'City_Name' => $d['Billing_City'] ?? '',
                'Pin_Code' => $d['Billing_PinCode'] ?? '',
                'Address_1' => $d['Billing_Address1'] ?? '',
                'Address_2' => $d['Billing_Address2'] ?? '',
                'State_Name' => $d['Billing_State'] ?? '',
                'Location_Name' => $d['Billing_Location'] ?? '',
                'Email_Id' => $d['Billing_EmailID'] ?? '',
                'Phone_Number' => '',
            ],
            'ShippingAddress' => [
                'Mobile_No' => $d['Shipping_MobileNo'] ?? '',
                'Contact_Person_Name' => $d['Shipping_ContactPerson'] ?? '',
                'Company_Name' => $d['Company_Name'] ?? '',
                'Country_Name' => $d['Shipping_Country'] ?? '',
                'City_Name' => $d['Shipping_City'] ?? '',
                'Pin_Code' => $d['Shipping_PinCode'] ?? '',
                'Address_1' => $d['Shipping_Address1'] ?? '',
                'Address_2' => $d['Shipping_Address2'] ?? '',
                'State_Name' => $d['Shipping_State'] ?? '',
                'Location_Name' => $d['Shipping_Location'] ?? '',
                'Email_Id' => $d['Shipping_EmailID'] ?? '',
                'Phone_Number' => '',
            ],
            'LstItems' => $this->buildItems($d['ListItems'] ?? [], $transactionRows, $docType),
            'TenderDetails' => $this->buildTenderDetails($mpmRows),
        ];
    }

    // =========================================================================
    //  BUILD ITEMS WITH DISCOUNT/SCHEME LOGIC
    // =========================================================================

    private function buildItems(array $items, $transactionRows, int $docType = 0): array
    {
        return collect($items)->map(function ($item) use ($transactionRows, $docType) {
            $itemCode = $item['LogicUser_Code'] ?? '';
            $txn = $transactionRows->get($itemCode);

            $schmType = $txn ? (int) $txn->schm_type : 0;
            $offerType = $txn ? (int) $txn->offer_type : 0;
            $discount = $txn ? (float) $txn->discount : 0.0;
            $couponDiscountAmt = $txn ? (float) $txn->coupon_discount_amt : 0.0;

            $schemeCode = $txn ? trim((string) $txn->scheme_code) : '';
            $schemePercent = $schemeCode
                ? (float) preg_replace('/[^0-9.]/', '', $schemeCode)
                : 0.0;

            $cdP = 0.0;
            $tdP = 0.0;
            $schemeRs = 0.0;

            if ($schmType === 2 && $offerType === 1) {
                $cdP = $schemePercent;
            } elseif ($schmType === 2 && $offerType === 2) {
                $tdP = $schemePercent;
            } else {
                $schemeRs = $discount;
            }

            $schemePerUnit = 0.0;
            if ($schmType === 2 && $offerType === 1) {
                $schemePerUnit = $schemePercent;
            }

            return [
                'LogicUserCode' => $itemCode,
                'AddlItemCode' => $item['AddlItemCode'] ?? '',
                'Quantity' => (float) ($item['Order_Qty'] ?? 0),
                'Lot_No' => $item['Lot_Number'] ?? '',
                'Production_Unit' => '',
                'Rate' => (float) ($item['Rate'] ?? 0),
                'Mrp' => 0.0,
                'CD_P' => (float) $cdP,
                'SPCD_P' => 0.0,
                'TD_P' => (float) $tdP,
                'Scheme_Rs' => (float) $schemeRs,
                'AdjustItem_Rs' => (float) $couponDiscountAmt,
                'ItemDescription' => $item['ItemDescription'] ?? '',
                'SchemePerUnit' => 0.0,
                'LabourPerUnit' => 0.0,
                'AdjustmentPerUnit' => 0.0,
                'AdjustmentRs' => 0.0,
                'SaleOrSR' => $docType === 3 ? 'SR' : 'SL',
            ];
        })->toArray();
    }

    // =========================================================================
    //  BUILD TENDER DETAILS (from sl_mpm table)
    // =========================================================================

    private function buildTenderDetails($mpmRows): array
    {
        if ($mpmRows->isEmpty()) {
            return [];
        }

        $tenders = [];

        foreach ($mpmRows as $row) {
            $amount = (float) ($row->amount ?? 0);

            if ($amount <= 0) {
                continue;
            }

            $mode = strtoupper(trim($row->mode ?? ''));

            // CARD + UPI -> CARD, baaki sab (CASH, etc.) -> CASH
            $isCardOrUpi = in_array($mode, ['CARD', 'UPI'], true);
            $erpTenderType = $isCardOrUpi ? 'CARD' : 'CASH';

            $tenders[] = [
                'TenderType' => $erpTenderType,
                'CardName' => $isCardOrUpi ? 'EDC MACHINES' : '',
                'CardNo' => $isCardOrUpi ? '1006' : '',
                'GiftVoucherNo' => '',
                'Amount' => $amount,
            ];
        }

        return $tenders;
    }

    // =========================================================================
    //  UPDATE SL_HEAD
    // =========================================================================

    private function updateSlHead(string $invoiceNo, array $response): void
    {
        $now = Carbon::now();

        $affected = DB::connection(self::DB_CONN)
            ->table($this->slHeadTable)
            ->where('invoice_no', $invoiceNo)
            ->update([
                'erp_invoice_no' => $response['Invoice_No'] ?? null,
                'erp_bill_code' => $response['LastSavedCode'] ?? null,
                'erp_bill_message' => $response['Message'] ?? null,
                'erp_bill_status' => ($response['Status'] ?? false) ? 1 : 0,
                'erp_bill_print_file' => $response['PrintFile'] ?? null,

                'synced' => 1,
                'sync_status' => 1,
                'sync_retry' => 0,
                'sync_error' => null,
                'sync_locked' => 0,
                'sync_locked_at' => null,
                'last_sync_at' => $now->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);

        Log::info('[Job:SaleBill] sl_head updated', [
            'invoice_no' => $invoiceNo,
            'erp_invoice' => $response['Invoice_No'] ?? null,
            'rows_updated' => $affected,
        ]);
    }

    // =========================================================================
    //  HELPERS
    // =========================================================================

    private function getCurrentFinYearSuffix(): string
    {
        $now = Carbon::now();
        $year = $now->month >= 4 ? $now->year : $now->year - 1;
        return "{$year}" . ($year + 1);
    }
}