<?php
// app/Http/Controllers/Api/SaleBillController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ApiConfigService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SaleBillController extends Controller
{
    private const DB_CONN = 'sqlsrv';

    /**
     * Direct Sale Bill create karega bina Sale Order ke
     */
    public function createBill(Request $request, ApiConfigService $apiConfigService)
    {
        try {
            $validated = $request->validate([
                'Party_Order_No' => 'required|string',
                'Branch_Code' => 'required|string',
                'Party_User_code' => 'required|string',
                'Order_Date' => 'nullable|date_format:d/m/Y',
                'ListItems' => 'required|array|min:1',
                'ListItems.*.LogicUser_Code' => 'required|string',
                'ListItems.*.Order_Qty' => 'required|numeric|min:0',
                'ListItems.*.Rate' => 'required|numeric|min:0',
                'AdvanceEntry' => 'nullable|array',
                // ... other validation fields
            ]);

            // ── Get financial year tables ────────────────────────────────
            $finYearSuffix = $this->getCurrentFinYearSuffix();
            $slHeadTable = "sl_head{$finYearSuffix}";
            $slTransactionTable = "sl_transaction{$finYearSuffix}";

            // ── Check if bill already synced ─────────────────────────────
            $existingHead = DB::connection(self::DB_CONN)
                ->table($slHeadTable)
                ->where('invoice_no', $validated['Party_Order_No'])
                ->first();

            if ($existingHead && $existingHead->sync_status == 1) {
                return response()->json([
                    'success' => true,
                    'message' => 'Bill already synced',
                    'invoice_no' => $existingHead->erp_invoice_no,
                ]);
            }

            // ── Build Sale Bill Payload ──────────────────────────────────
            $payload = $this->buildPayload($validated, $slTransactionTable);

            // ── Call Sale Bill API ──────────────────────────────────────
            $result = $apiConfigService->call('ERP_SALE_BILL', $payload);

            if (! $result['success']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Sale Bill API failed',
                    'error' => $result['response'] ?? null,
                ], 500);
            }

            $response = $result['response'];

            if (! ($response['Status'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => $response['Message'] ?? 'Unknown error',
                ], 400);
            }

            // ── Update sl_head ──────────────────────────────────────────
            DB::connection(self::DB_CONN)->beginTransaction();
            try {
                $this->updateSlHead($slHeadTable, $validated, $response);
                DB::connection(self::DB_CONN)->commit();
            } catch (\Throwable $e) {
                DB::connection(self::DB_CONN)->rollBack();
                throw $e;
            }

            Log::info('[SaleBill] Created successfully', [
                'invoice_no' => $validated['Party_Order_No'],
                'erp_invoice' => $response['Invoice_No'] ?? null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Sale Bill created successfully',
                'data' => [
                    'invoice_no' => $response['Invoice_No'] ?? null,
                    'bill_code' => $response['LastSavedCode'] ?? null,
                    'print_file' => $response['PrintFile'] ?? null,
                ],
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('[SaleBill] Error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // =========================================================================
    //  BUILD PAYLOAD
    // =========================================================================

    private function buildPayload(array $d, string $transactionTable): array
    {
        $branch = DB::connection(self::DB_CONN)
            ->table('branches')
            ->where('branch_code', $d['Branch_Code'])
            ->first();

        if (!$branch || empty($branch->accnt_user_code)) {
            throw new \Exception(
                "Account user code not found for branch {$d['Branch_Code']}"
            );
        }

        $partyUserCode = trim($branch->accnt_user_code);

        // ── Fetch transaction data for discount/scheme ──────────────────
        $invoiceNo = $d['Party_Order_No'] ?? null;
        $transactionRows = $invoiceNo
            ? DB::connection(self::DB_CONN)
                ->table($transactionTable)
                ->where('invoice_no', $invoiceNo)
                ->get()
                ->keyBy('item_code')
            : collect();

        $billDate = $d['Order_Date'] ?? Carbon::now()->format('d/m/Y');

        return [
            'Doc_Type' => $d['Doc_Type'] ?? '',
            'Doc_Code' => 0,
            'DeliveryAt' => '',
            'Remarks1' => $d['Remarks'] ?? '',
            'Remarks2' => '',
            'Remarks3' => '',
            'Insurance_Policy_No' => '',
            'Sale_BillNo' => '',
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
            'BillSeries' => 'J' . substr((string) ($d['Branch_Code'] ?? ''), 1),
            'Bill_Number' => 0,
            'Bill_Date' => $billDate,
            'WayBillNo' => '',
            'CurrencyName' => null,
            'ExchangeRate' => 0.0,
            'PartyUserCode' => $partyUserCode ?? '',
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
            'Tax_Region' => $d['Tax_Region'] ?? '',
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
            'LstItems' => $this->buildItems($d['ListItems'] ?? [], $transactionRows),
            'TenderDetails' => $this->buildTenderDetails($d['AdvanceEntry'] ?? []),
        ];
    }

    // =========================================================================
    //  BUILD ITEMS WITH DISCOUNT/SCHEME LOGIC
    // =========================================================================

    private function buildItems(array $items, $transactionRows): array
    {
        return collect($items)->map(function ($item) use ($transactionRows) {
            $itemCode = $item['LogicUser_Code'] ?? '';
            $txn = $transactionRows->get($itemCode);

            // ── Default values ───────────────────────────────────────────
            $schmType = $txn ? (int) $txn->schm_type : 0;
            $offerType = $txn ? (int) $txn->offer_type : 0;
            $discount = $txn ? (float) $txn->discount : 0.0;
            $couponDiscountAmt = $txn ? (float) $txn->coupon_discount_amt : 0.0;

            // ── Scheme code se numeric value extract ─────────────────────
            $schemeCode = $txn ? trim((string) $txn->scheme_code) : '';
            $schemePercent = $schemeCode
                ? (float) preg_replace('/[^0-9.]/', '', $schemeCode)
                : 0.0;

            // ── Discount routing logic ──────────────────────────────────
            // schm_type=2 + offer_type=1 → scheme_code numeric → CD_P
            // schm_type=2 + offer_type=2 → scheme_code numeric → TD_P
            // baaki sab → discount value → Scheme_Rs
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

            // ── Extra: scheme per unit (if needed) ──────────────────────
            $schemePerUnit = 0.0;
            if ($schmType === 2 && $offerType === 1) {
                $schemePerUnit = $schemePercent;
            }

            return [
                'LogicUserCode' => $itemCode,
                'AddlItemCode' => $item['AddlItemCode'] ?? '',
                'Quantity' => $item['Order_Qty'] ?? 0,
                'Lot_No' => $item['Lot_Number'] ?? '',
                'Production_Unit' => '',
                'Rate' => $item['Rate'] ?? 0,
                'Mrp' => 0.0,
                'CD_P' => $cdP,
                'SPCD_P' => 0.0,
                'TD_P' => $tdP,
                'Scheme_Rs' => $schemeRs,
                'AdjustItem_Rs' => $couponDiscountAmt,
                'ItemDescription' => $item['ItemDescription'] ?? '',
                'SchemePerUnit' => $schemePerUnit,
                'LabourPerUnit' => 0.0,
                'AdjustmentPerUnit' => 0.0,
                'AdjustmentRs' => 0.0,
                'SaleOrSR' => 'SL',
            ];
        })->toArray();
    }

    // =========================================================================
    //  BUILD TENDER DETAILS
    // =========================================================================

    private function buildTenderDetails(array $advance): array
    {
        if (empty($advance)) {
            return [];
        }

        $tenders = [];

        if (! empty($advance['CashAmount']) && $advance['CashAmount'] > 0) {
            $tenders[] = [
                'TenderType' => 'CASH',
                'CardName' => '',
                'CardNo' => '',
                'GiftVoucherNo' => '',
                'Amount' => (float) $advance['CashAmount']
            ];
        }

        if (! empty($advance['CreditCardAmount']) && $advance['CreditCardAmount'] > 0) {
            $tenders[] = [
                'TenderType' => 'CARD',
                'CardName' => '',
                'CardNo' => $advance['CreditCardNo'] ?? '',
                'GiftVoucherNo' => '',
                'Amount' => (float) $advance['CreditCardAmount']
            ];
        }

        if (! empty($advance['ChequeAmount']) && $advance['ChequeAmount'] > 0) {
            $tenders[] = [
                'TenderType' => 'CHEQUE',
                'CardName' => '',
                'CardNo' => $advance['ChequeNo'] ?? '',
                'GiftVoucherNo' => '',
                'Amount' => (float) $advance['ChequeAmount']
            ];
        }

        if (! empty($advance['CreditNoteAmount']) && $advance['CreditNoteAmount'] > 0) {
            $tenders[] = [
                'TenderType' => 'CREDIT',
                'CardName' => '',
                'CardNo' => '',
                'GiftVoucherNo' => '',
                'Amount' => (float) $advance['CreditNoteAmount']
            ];
        }

        return $tenders;
    }

    // =========================================================================
    //  UPDATE SL_HEAD
    // =========================================================================

    private function updateSlHead(string $table, array $data, array $response): void
    {
        $invoiceNo = $data['Party_Order_No'] ?? null;

        if (! $invoiceNo) {
            Log::warning('[SaleBill] updateSlHead: Party_Order_No missing');
            return;
        }

        $now = Carbon::now();

        $affected = DB::connection(self::DB_CONN)
            ->table($table)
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

        Log::info('[SaleBill] sl_head updated', [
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