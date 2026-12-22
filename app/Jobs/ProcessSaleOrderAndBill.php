<?php
// app/Jobs/ProcessSaleOrderAndBill.php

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

class ProcessSaleOrderAndBill implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 120;
    public int $backoff = 30;

    private const DB_CONN = 'sqlsrv';

    private string $slHeadTable;
    private string $slMpmTable;
    private string $slTransactionTable;

    public function __construct(
        public readonly array $orderData,
        public readonly int   $userId = 0,
    ) {
        $finYearSuffix            = $this->getCurrentFinYearSuffix();
        $this->slHeadTable        = "sl_head{$finYearSuffix}";
        $this->slMpmTable         = "sl_mpm{$finYearSuffix}";
        $this->slTransactionTable = "sl_transaction{$finYearSuffix}";
    }

    // =========================================================================
    //  QUEUE HANDLE
    // =========================================================================

    public function handle(ApiConfigService $apiConfigService): void
    {
        Log::info('[Job:SaleOrderBill] Started via queue', [
            'attempt'    => $this->attempts(),
            'partyCode'  => $this->orderData['Party_User_code'] ?? 'N/A',
            'partyOrder' => $this->orderData['Party_Order_No']  ?? 'N/A',
        ]);

        try {
            $this->process($apiConfigService);
        } catch (\Throwable $e) {
            Log::error('[Job:SaleOrderBill] Failed', [
                'error'   => $e->getMessage(),
                'attempt' => $this->attempts(),
            ]);
            throw $e;
        }
    }

    // =========================================================================
    //  ALL RETRIES EXHAUSTED
    // =========================================================================

    public function failed(\Throwable $e): void
    {
        Log::error('[Job:SaleOrderBill] All retries exhausted', [
            'error'     => $e->getMessage(),
            'orderData' => $this->orderData,
        ]);

        $invoiceNo = $this->orderData['Party_Order_No'] ?? null;
        if ($invoiceNo) {
            DB::connection(self::DB_CONN)
                ->table($this->slHeadTable)
                ->where('invoice_no', $invoiceNo)
                ->update([
                    'sync_status' => 2,
                    'sync_locked' => 0,
                    'sync_error'  => $e->getMessage(),
                    'updated_at'  => Carbon::now()->toDateTimeString(),
                ]);
        }
    }

    // =========================================================================
    //  CORE LOGIC
    // =========================================================================

    public function process(ApiConfigService $apiConfigService): array
    {
        $branch = DB::connection(self::DB_CONN)
            ->table('branches')
            ->where('branch_code', $this->orderData['Branch_Code'] ?? '')
            ->first();

        if (! $branch) {
            throw new \RuntimeException(
                'Branch not found for branch_code: ' . ($this->orderData['Branch_Code'] ?? 'N/A')
            );
        }

        $orderData                    = $this->orderData;
        $orderData['Party_User_code'] = $branch->accnt_user_code;
        $orderData['Order_Prefix']    = 'SO' . ($orderData['Branch_Code'] ?? '');

        Log::info('[Job:SaleOrderBill] Branch resolved', [
            'branch_code'     => $branch->branch_code,
            'accnt_user_code' => $branch->accnt_user_code,
            'order_prefix'    => $orderData['Order_Prefix'],
        ]);

        // ── STEP 1: Sale Order API call ───────────────────────────────────────
        $saleOrderPayload = $this->buildSaleOrderPayload($orderData);

        Log::info('[Job:SaleOrderBill] Sale Order Payload', [
            'payload' => $saleOrderPayload,
        ]);

        $saleOrderResult = $apiConfigService->call('POS_SALE_ORDER', $saleOrderPayload);

        if (! $saleOrderResult['success']) {
            throw new \RuntimeException(
                'Sale Order HTTP error: ' . json_encode($saleOrderResult['response'] ?? [])
            );
        }

        $saleOrderResponse = $saleOrderResult['response'];

        // ── Warning check: Party Order No already exists ──────────────────────
        $isAlreadyExists = isset($saleOrderResponse['Message'])
            && str_contains($saleOrderResponse['Message'], 'Party Order No. already exists');

        if ($isAlreadyExists) {
            $existingHead = DB::connection(self::DB_CONN)
                ->table($this->slHeadTable)
                ->where('invoice_no', $orderData['Party_Order_No'])
                ->first();

            if (! $existingHead || empty($existingHead->erp_order_no) || empty($existingHead->erp_order_code)) {
                throw new \RuntimeException(
                    'Sale Order already exists but erp_order_no/erp_order_code not found in sl_head: '
                    . ($saleOrderResponse['Message'] ?? '')
                );
            }

            $saleOrderResponse['Order_No']      = $existingHead->erp_order_no;
            $saleOrderResponse['LastSavedCode'] = (int) $existingHead->erp_order_code;

            Log::warning('[Job:SaleOrderBill] Sale Order already exists, using sl_head values', [
                'message'         => $saleOrderResponse['Message'],
                'order_no'        => $saleOrderResponse['Order_No'],
                'last_saved_code' => $saleOrderResponse['LastSavedCode'],
            ]);

        } elseif (! ($saleOrderResponse['Status'] ?? false)) {
            throw new \RuntimeException(
                'Sale Order failed: ' . ($saleOrderResponse['Message'] ?? 'Unknown error')
            );
        }

        $orderNo       = $saleOrderResponse['Order_No'];
        $lastSavedCode = $saleOrderResponse['LastSavedCode'];

        Log::info('[Job:SaleOrderBill] Sale Order created', compact('orderNo', 'lastSavedCode'));

        // ── STEP 2: Sale Order response sl_head mein update karo ─────────────
        DB::connection(self::DB_CONN)->beginTransaction();
        try {
            $this->updateSlHeadAfterOrder($orderData, $saleOrderResponse);
            DB::connection(self::DB_CONN)->commit();
        } catch (\Throwable $e) {
            DB::connection(self::DB_CONN)->rollBack();
            Log::error('[Job:SaleOrderBill] sl_head order update failed', ['error' => $e->getMessage()]);
            throw $e;
        }

        Log::info('[Job:SaleOrderBill] sl_head updated with order response', ['order_no' => $orderNo]);

        // ── STEP 3: Sale Bill payload build karo ─────────────────────────────
        $saleBillPayload = $this->buildSaleBillPayload($orderNo, $lastSavedCode, $orderData);

        Log::info('[Job:SaleOrderBill] Sale Bill Payload', [
            'payload' => $saleBillPayload,
        ]);

        // ── STEP 4: Sale Bill API call ────────────────────────────────────────
        $saleBillResult = $apiConfigService->call('POS_SALE_BILL', $saleBillPayload);

        if (! $saleBillResult['success']) {
            throw new \RuntimeException(
                'Sale Bill HTTP error: ' . json_encode($saleBillResult['response'] ?? [])
            );
        }

        $saleBillResponse = $saleBillResult['response'];

        if (! ($saleBillResponse['Status'] ?? false)) {
            throw new \RuntimeException(
                'Sale Bill failed: ' . ($saleBillResponse['Message'] ?? 'Unknown error')
            );
        }

        $invoiceNo = $saleBillResponse['Invoice_No'];

        Log::info('[Job:SaleOrderBill] Sale Bill created', compact('invoiceNo', 'orderNo'));

        // ── STEP 5: Sale Bill response sl_head mein update karo ──────────────
        $originalInvoiceNo = $orderData['Party_Order_No'];

        DB::connection(self::DB_CONN)->beginTransaction();
        try {
            $this->updateSlHeadAfterBill(
                $originalInvoiceNo,
                $saleBillPayload,
                $saleBillResponse,
                $saleOrderResponse,
                $orderData
            );
            DB::connection(self::DB_CONN)->commit();
        } catch (\Throwable $e) {
            DB::connection(self::DB_CONN)->rollBack();
            Log::error('[Job:SaleOrderBill] sl_head bill update failed', ['error' => $e->getMessage()]);
            throw $e;
        }

        Log::info('[Job:SaleOrderBill] Completed successfully', compact('invoiceNo', 'orderNo'));

        return [
            'success'    => true,
            'order_no'   => $orderNo,
            'invoice_no' => $invoiceNo,
        ];
    }

    // =========================================================================
    //  BUILD SALE ORDER PAYLOAD
    // =========================================================================

    private function buildSaleOrderPayload(array $d): array
{
    // ── sl_transaction se scheme data fetch karo ──────────────────────────
    $invoiceNo       = $d['Party_Order_No'] ?? null;
    $transactionRows = $invoiceNo
        ? DB::connection(self::DB_CONN)
            ->table($this->slTransactionTable)
            ->where('invoice_no', $invoiceNo)
            ->get()
            ->keyBy('item_code')
        : collect();

    Log::info('[Job:SaleOrderBill] buildSaleOrderPayload: sl_transaction fetched', [
        'invoice_no' => $invoiceNo,
        'count'      => $transactionRows->count(),
    ]);

    return [
        'Branch_Short_Name'           => $d['Branch_Short_Name']           ?? '',
        'Branch_Code'                 => $d['Branch_Code']                 ?? 0,
        'Order_Prefix'                => 'SO' . ($d['Branch_Code']         ?? ''),
        'Order_Date'                  => $d['Order_Date']                  ?? Carbon::now()->format('d/m/Y'),
        'Party_User_code'             => $d['Party_User_code']             ?? '',
        'Party_Order_No'              => $d['Party_Order_No']              ?? '',
        'External_Order_ID'           => $d['External_Order_ID']           ?? '',
        'Remarks'                     => $d['Remarks']                     ?? '',
        'Tax_Region'                  => $d['Tax_Region']                  ?? '',
        'RCU_Mem_Prefix'              => $d['RCU_Mem_Prefix']              ?? '',
        'RCU_Mem_Number'              => $d['RCU_Mem_Number']              ?? '',
        'RCU_Mobile_No'               => $d['RCU_Mobile_No']               ?? '',
        'RCU_Email'                   => $d['RCU_Email']                   ?? '',
        'RCU_First_Name'              => $d['RCU_First_Name']              ?? '',
        'RCU_Last_Name'               => $d['RCU_Last_Name']               ?? '',
        'RCU_State'                   => $d['RCU_State']                   ?? '',
        'RCU_PinCode'                 => $d['RCU_PinCode']                 ?? '',
        'RCU_Country'                 => $d['RCU_Country']                 ?? '',
        'RCU_City'                    => $d['RCU_City']                    ?? '',
        'RCU_GST_No'                  => $d['RCU_GST_No']                  ?? '',
        'Billing_FirstName'           => $d['Billing_FirstName']           ?? '',
        'Billing_MiddleName'          => $d['Billing_MiddleName']          ?? '',
        'Billing_LastName'            => $d['Billing_LastName']            ?? '',
        'Billing_MobileNo'            => $d['Billing_MobileNo']            ?? '',
        'Billing_EmailID'             => $d['Billing_EmailID']             ?? '',
        'Billing_Address1'            => $d['Billing_Address1']            ?? '',
        'Billing_Address2'            => $d['Billing_Address2']            ?? '',
        'Billing_Country'             => $d['Billing_Country']             ?? '',
        'Billing_State'               => $d['Billing_State']               ?? '',
        'Billing_City'                => $d['Billing_City']                ?? '',
        'Billing_PinCode'             => $d['Billing_PinCode']             ?? '',
        'Billing_ContactPerson'       => $d['Billing_ContactPerson']       ?? '',
        'Billing_Location'            => $d['Billing_Location']            ?? '',
        'Shipping_FirstName'          => $d['Shipping_FirstName']          ?? '',
        'Shipping_MiddleName'         => $d['Shipping_MiddleName']         ?? '',
        'Shipping_LastName'           => $d['Shipping_LastName']           ?? '',
        'Shipping_MobileNo'           => $d['Shipping_MobileNo']           ?? '',
        'Shipping_EmailID'            => $d['Shipping_EmailID']            ?? '',
        'Shipping_Address1'           => $d['Shipping_Address1']           ?? '',
        'Shipping_Address2'           => $d['Shipping_Address2']           ?? '',
        'Shipping_Country'            => $d['Shipping_Country']            ?? '',
        'Shipping_State'              => $d['Shipping_State']              ?? '',
        'Shipping_City'               => $d['Shipping_City']               ?? '',
        'Shipping_PinCode'            => $d['Shipping_PinCode']            ?? '',
        'Shipping_ContactPerson'      => $d['Shipping_ContactPerson']      ?? '',
        'Shipping_Location'           => $d['Shipping_Location']           ?? '',
        'Payment_Method'              => $d['Payment_Method']              ?? '',
        'Exfactory_Date'              => $d['Exfactory_Date']              ?? '',
        'Delivery_Date'               => $d['Delivery_Date']               ?? '',
        'Delivery_Time'               => $d['Delivery_Time']               ?? '',
        'Total_Other_Val_1'           => $d['Total_Other_Val_1']           ?? 0.0,
        'Total_Other_Val_2'           => $d['Total_Other_Val_2']           ?? 0.0,
        'Total_Other_Val_3'           => $d['Total_Other_Val_3']           ?? 0.0,
        'Total_Other_Val_4'           => $d['Total_Other_Val_4']           ?? 0.0,
        'Total_Other_Val_5'           => $d['Total_Other_Val_5']           ?? 0.0,
        'Total_Other_Val_6'           => $d['Total_Other_Val_6']           ?? 0.0,
        'Total_Other_Val_7'           => $d['Total_Other_Val_7']           ?? 0.0,
        'Indirect_Customer_User_Code' => $d['Indirect_Customer_User_Code'] ?? '',
        'ActEntryPartyUserCode'       => $d['ActEntryPartyUserCode']       ?? '',
        'Agent_Name'                  => $d['Agent_Name']                  ?? '',
        'Company_Name'                => $d['Company_Name']                ?? '',
        'Transport_Name'              => $d['Transport_Name']              ?? '',
        'Indirect_Order_No'           => $d['Indirect_Order_No']           ?? '',
        'Indirect_Order_Date'         => $d['Indirect_Order_Date']         ?? '',
        'Order_Type'                  => $d['Order_Type']                  ?? '',
        'Party_Order_Date'            => $d['Party_Order_Date']            ?? '',
        'Doc_Through'                 => $d['Doc_Through']                 ?? '',
        'Branch_Order_Date'           => $d['Branch_Order_Date']           ?? '',
        'Delv_Vessel_Fight_No'        => $d['Delv_Vessel_Fight_No']        ?? '',
        'AdvanceEntry' => [
            'CashAmount'       => $d['AdvanceEntry']['CashAmount']       ?? 0.0,
            'CreditCardAmount' => $d['AdvanceEntry']['CreditCardAmount'] ?? 0.0,
            'CreditCardNo'     => $d['AdvanceEntry']['CreditCardNo']     ?? null,
            'ChequeAmount'     => $d['AdvanceEntry']['ChequeAmount']     ?? 0.0,
            'ChequeNo'         => $d['AdvanceEntry']['ChequeNo']         ?? null,
            'ChequeDate'       => $d['AdvanceEntry']['ChequeDate']       ?? null,
            'CreditNoteAmount' => $d['AdvanceEntry']['CreditNoteAmount'] ?? 0.0,
        ],
        'ListItems' => collect($d['ListItems'] ?? [])->map(function ($item) use ($transactionRows) {

            $itemCode  = $item['LogicUser_Code'] ?? '';
            $txn       = $transactionRows->get($itemCode);

            $schmType  = $txn ? (int) $txn->schm_type  : 0;
            $offerType = $txn ? (int) $txn->offer_type : 0;
            $discount  = $txn ? (float) $txn->discount : 0.0;
            $couponDiscountAmt = $txn ? (float) $txn->coupon_discount_amt : 0.0;
            // scheme_code se sirf numeric part nikalo — e.g. "25% OFF" → 25.0
            $schemeCode    = $txn ? trim((string) $txn->scheme_code) : '';
            $schemePercent = $schemeCode
                ? (float) preg_replace('/[^0-9.]/', '', $schemeCode)
                : 0.0;

            // ── Routing logic ─────────────────────────────────────────────
            // schm_type=2 + offer_type=1 → scheme_code ka numeric → CD_P
            // schm_type=2 + offer_type=2 → scheme_code ka numeric → TD_P
            // baaki sab                  → discount value         → CD_Rs
            $cdP   = 0.0;
            $tdP   = 0.0;
            $cdRs  = 0.0;

            if ($schmType === 2 && $offerType === 1) {
                $cdP = $schemePercent;
            } elseif ($schmType === 2 && $offerType === 2) {
                $tdP = $schemePercent;
            } else {
                $cdRs = $discount;
            }

            Log::info('[Job:SaleOrderBill] ListItem discount resolved', [
                'item_code'      => $itemCode,
                'schm_type'      => $schmType,
                'offer_type'     => $offerType,
                'scheme_code'    => $schemeCode,
                'scheme_percent' => $schemePercent,
                'discount'       => $discount,
                'CD_P'           => $cdP,
                'TD_P'           => $tdP,
                'CD_Rs'          => $cdRs,
            ]);

            return [
                'LogicUser_Code' => $itemCode,
                'AddlItemCode'   => $item['AddlItemCode']   ?? '',
                'Order_Qty'      => $item['Order_Qty']      ?? 0,
                'Rate'           => $item['Rate']           ?? 0,
                'CD_P'           => $cdP,
                'TD_P'           => $tdP,
                'SPCD_P'         => 0.0,
                'CD_Rs'          => 0.0,
                'Scheme_Item'    => $cdRs,
                'Adjust_Item'    => $couponDiscountAmt,
                'Tax_Amount'     => $item['Tax_Amount']     ?? 0.0,
                'Remarks'        => $item['Remarks']        ?? '',
                'User_Column_1'  => $item['User_Column_1']  ?? '',
                'User_Column_2'  => $item['User_Column_2']  ?? '',
                'User_Column_3'  => $item['User_Column_3']  ?? '',
                'User_Column_4'  => $item['User_Column_4']  ?? '',
                'User_Column_5'  => $item['User_Column_5']  ?? '',
                'Item_Order_ID'  => $item['Item_Order_ID']  ?? '',
                'Exfactory_Date' => $item['Exfactory_Date'] ?? '',
                'Delivery_Date'  => $item['Delivery_Date']  ?? '',
                'ItemDetCode'    => $item['ItemDetCode']    ?? '',
                'Lot_Number'     => $item['Lot_Number']     ?? '',
            ];
        })->toArray(),
    ];
}

    // =========================================================================
    //  BUILD SALE BILL PAYLOAD
    // =========================================================================

    private function buildSaleBillPayload(string $orderNo, int $lastSavedCode, array $d = []): array
    {
        if (empty($d)) {
            $d = $this->orderData;
        }

        $billDate = $d['Order_Date'] ?? Carbon::now()->format('d/m/Y');

        // ── sl_transaction se discount data fetch karo ────────────────────────
        $invoiceNo       = $d['Party_Order_No'] ?? null;
        $transactionRows = $invoiceNo
            ? DB::connection(self::DB_CONN)
                ->table($this->slTransactionTable)
                ->where('invoice_no', $invoiceNo)
                ->get()
                ->keyBy('item_code')
            : collect();

        Log::info('[Job:SaleOrderBill] sl_transaction rows fetched', [
            'invoice_no' => $invoiceNo,
            'count'      => $transactionRows->count(),
        ]);

        return [
            'Doc_Type'            => $d['Order_Type']        ?? '',
            'Doc_Code'            => $lastSavedCode,
            'DeliveryAt'          => '',
            'Remarks1'            => $d['Remarks']           ?? '',
            'Remarks2'            => '',
            'Remarks3'            => '',
            'Insurance_Policy_No' => '',
            'Sale_BillNo'         => '',
            'CreditDays'          => 0.0,
            'Sale_Bill_Date'      => $billDate,
            'Declaration_No'      => '',
            'DeliveryAdd1'        => $d['Shipping_Address1'] ?? '',
            'DeliveryAdd2'        => $d['Shipping_Address2'] ?? '',
            'Cases'               => null,
            'Weight'              => null,
            'OrderNo'             => $orderNo,
            'OrderDate'           => $billDate,
            'AgentName'           => $d['Agent_Name']        ?? '',
            'CostCenter'          => '',
            'PVTMark'             => '',
            'Order_Id'            => '',
            'Tax_Form_Name'       => '',
            'Gst_State_Code'      => '',
            'GRNo'                => '',
            'GRDate'              => '',
            'BillSeries'          => 'J' . substr((string) ($d['Branch_Code'] ?? ''), 1),
            'Bill_Number'         => 0,
            'Bill_Date'           => $billDate,
            'WayBillNo'           => '',
            'CurrencyName'        => null,
            'ExchangeRate'        => 0.0,
            'PartyUserCode'       => $d['Party_User_code']   ?? '',
            'BranchCode'          => $d['Branch_Code']       ?? 0,
            'BranchShortName'     => $d['Branch_Short_Name'] ?? '',
            'Godown_Name'         => '',
            'TransporterName'     => $d['Transport_Name']    ?? '',
            'TransportMode'       => '',
            'RCU_Mem_Prefix'      => $d['RCU_Mem_Prefix']    ?? '',
            'RCU_Mem_Number'      => $d['RCU_Mem_Number']    ?? 0,
            'RCU_Mobile_No'       => $d['RCU_Mobile_No']     ?? '',
            'RCU_Email'           => $d['RCU_Email']         ?? '',
            'RCU_First_Name'      => $d['RCU_First_Name']    ?? '',
            'RCU_Last_Name'       => $d['RCU_Last_Name']     ?? '',
            'RCU_State'           => $d['RCU_State']         ?? '',
            'RCU_PinCode'         => $d['RCU_PinCode']       ?? '',
            'RCU_Country'         => $d['RCU_Country']       ?? '',
            'RCU_City'            => $d['RCU_City']          ?? '',
            'Billing_Address1'    => $d['Billing_Address1']  ?? '',
            'Billing_Address2'    => $d['Billing_Address2']  ?? '',
            'Challan_No'          => '',
            'Challan_Date'        => '',
            'CD_P'                => 0.0,
            'SpCD_P'              => 0.0,
            'TD_P'                => 0.0,
            'Freight'             => 0.0,
            'SpDiscountRs'        => 0.0,
            'Adjustment_Rs'       => 0.0,
            'Handling'            => 0.0,
            'Token_No'            => '',
            'PaymentMode'         => $d['Payment_Method']    ?? '',
            'Tax_Region'          => $d['Tax_Region']        ?? '',
            'Ext_NetSale_Value'   => 0.0,
            'STBranchCode'        => '',
            'InvoiceType'         => '',
            'BillingAddress' => [
                'Mobile_No'           => $d['Billing_MobileNo']      ?? '',
                'Contact_Person_Name' => $d['Billing_ContactPerson'] ?? '',
                'Company_Name'        => $d['Company_Name']          ?? '',
                'Country_Name'        => $d['Billing_Country']       ?? '',
                'City_Name'           => $d['Billing_City']          ?? '',
                'Pin_Code'            => $d['Billing_PinCode']       ?? '',
                'Address_1'           => $d['Billing_Address1']      ?? '',
                'Address_2'           => $d['Billing_Address2']      ?? '',
                'State_Name'          => $d['Billing_State']         ?? '',
                'Location_Name'       => $d['Billing_Location']      ?? '',
                'Email_Id'            => $d['Billing_EmailID']       ?? '',
                'Phone_Number'        => '',
            ],
            'ShippingAddress' => [
                'Mobile_No'           => $d['Shipping_MobileNo']      ?? '',
                'Contact_Person_Name' => $d['Shipping_ContactPerson'] ?? '',
                'Company_Name'        => $d['Company_Name']           ?? '',
                'Country_Name'        => $d['Shipping_Country']       ?? '',
                'City_Name'           => $d['Shipping_City']          ?? '',
                'Pin_Code'            => $d['Shipping_PinCode']       ?? '',
                'Address_1'           => $d['Shipping_Address1']      ?? '',
                'Address_2'           => $d['Shipping_Address2']      ?? '',
                'State_Name'          => $d['Shipping_State']         ?? '',
                'Location_Name'       => $d['Shipping_Location']      ?? '',
                'Email_Id'            => $d['Shipping_EmailID']       ?? '',
                'Phone_Number'        => '',
            ],
            'LstItems' => collect($d['ListItems'] ?? [])->map(function ($item) use ($transactionRows) {

                $itemCode = $item['LogicUser_Code'] ?? '';
                $txn      = $transactionRows->get($itemCode);

                $schmType  = $txn ? (int) $txn->schm_type  : 0;
                $offerType = $txn ? (int) $txn->offer_type : 0;
                $discount  = $txn ? (float) $txn->discount : 0.0;

                // ── Discount routing logic ────────────────────────────────────
                // schm_type=2 + offer_type=2 → TD_P
                // schm_type=2 + offer_type=1 → CD_P
                // schm_type≠2 + offer_type=1 → Scheme_Rs
                $tdP      = 0.0;
                $cdP      = 0.0;
                $schemeRs = 0.0;

                if ($schmType === 2 && $offerType === 2) {
                    $tdP = $discount;
                } else {
                    $cdP = $discount;
                }

                // Log::info('[Job:SaleOrderBill] LstItem discount resolved', [
                //     'item_code'  => $itemCode,
                //     'schm_type'  => $schmType,
                //     'offer_type' => $offerType,
                //     'discount'   => $discount,
                //     'TD_P'       => $tdP,
                //     'CD_P'       => $cdP,
                //     'Scheme_Rs'  => "",
                // ]);

                return [
                    'LogicUserCode'     => $itemCode,
                    'AddlItemCode'      => $item['AddlItemCode'] ?? '',
                    'Quantity'          => $item['Order_Qty'] ?? 0,
                    'Lot_No'            => $item['Lot_Number'] ?? '',
                    'Production_Unit'   => '',
                    'Rate'              => $item['Rate'] ?? 0,
                    'Mrp'               => 0.0 ?? 0.0,
                    'CD_P'              => 0.0 ?? 0.0,
                    'SPCD_P'            => 0.0 ?? 0.0,
                    'TD_P'              => 0.0 ?? 0.0,
                    'Scheme_Rs'         => 0.0 ?? 0.0,
                    'AdjustItem_Rs'     => 0.0 ?? 0.0,
                    'ItemDescription'   => 0.0 ?? 0.0,
                    'SchemePerUnit'     => 0.0 ?? 0.0,
                    'LabourPerUnit'     => 0.0 ?? 0.0,
                    'AdjustmentPerUnit' => 0.0 ?? 0.0,
                    'AdjustmentRs'      => 0.0 ?? 0.0,
                    'SaleOrSR'          => 'SL',
                ];
            })->toArray(),
            'TenderDetails' => $this->buildTenderDetails($d['AdvanceEntry'] ?? []),
        ];
    }

    private function buildTenderDetails(array $advance): array
    {
        if (empty($advance)) {
            return [];
        }

        $tenders = [];

        if (! empty($advance['CashAmount']) && $advance['CashAmount'] > 0)
            $tenders[] = ['TenderType' => 'CASH',   'CardName' => '', 'CardNo' => '',                              'GiftVoucherNo' => '', 'Amount' => (float) $advance['CashAmount']];

        if (! empty($advance['CreditCardAmount']) && $advance['CreditCardAmount'] > 0)
            $tenders[] = ['TenderType' => 'CARD',   'CardName' => '', 'CardNo' => $advance['CreditCardNo'] ?? '', 'GiftVoucherNo' => '', 'Amount' => (float) $advance['CreditCardAmount']];

        if (! empty($advance['ChequeAmount']) && $advance['ChequeAmount'] > 0)
            $tenders[] = ['TenderType' => 'CHEQUE', 'CardName' => '', 'CardNo' => $advance['ChequeNo']    ?? '', 'GiftVoucherNo' => '', 'Amount' => (float) $advance['ChequeAmount']];

        if (! empty($advance['CreditNoteAmount']) && $advance['CreditNoteAmount'] > 0)
            $tenders[] = ['TenderType' => 'CREDIT', 'CardName' => '', 'CardNo' => '',                              'GiftVoucherNo' => '', 'Amount' => (float) $advance['CreditNoteAmount']];

        return $tenders;
    }

    // =========================================================================
    //  STEP 2 — sl_head: Sale Order response update (bill still pending)
    // =========================================================================

    private function updateSlHeadAfterOrder(array $resolvedData, array $orderResponse): void
    {
        $invoiceNo = $resolvedData['Party_Order_No'] ?? null;

        if (! $invoiceNo) {
            Log::warning('[Job:SaleOrderBill] updateSlHeadAfterOrder: Party_Order_No missing');
            return;
        }

        $now = Carbon::now();

        $affected = DB::connection(self::DB_CONN)
            ->table($this->slHeadTable)
            ->where('invoice_no', $invoiceNo)
            ->update([
                'erp_order_no'         => $orderResponse['LastSavedDocNo'] ?? $orderResponse['Order_No'] ?? null,
                'erp_order_code'       => $orderResponse['LastSavedCode'] ?? null,
                'erp_order_message'    => $orderResponse['Message']       ?? null,
                'erp_order_status'     => ($orderResponse['Status'] ?? false) ? 1 : 0,
                'erp_order_print_file' => $orderResponse['PrintFile']     ?? null,

                'synced'               => 0,
                'sync_status'          => 0,
                'sync_error'           => null,
                'updated_at'           => $now->toDateTimeString(),
            ]);

        Log::info('[Job:SaleOrderBill] updateSlHeadAfterOrder done', [
            'invoice_no'   => $invoiceNo,
            'order_no'     => $orderResponse['Order_No'] ?? null,
            'rows_updated' => $affected,
        ]);
    }

    // =========================================================================
    //  STEP 5 — sl_head: Sale Bill response update (sync complete)
    // =========================================================================

    private function updateSlHeadAfterBill(
        string $invoiceNo,
        array  $billPayload,
        array  $billResponse,
        array  $orderResponse,
        array  $resolvedData = []
    ): void {
        $now = Carbon::now();

        $affected = DB::connection(self::DB_CONN)
            ->table($this->slHeadTable)
            ->where('invoice_no', $invoiceNo)
            ->update([
                'erp_invoice_no'       => $billResponse['Invoice_No']    ?? null,
                'erp_bill_code'        => $billResponse['LastSavedCode'] ?? null,
                'erp_bill_message'     => $billResponse['Message']       ?? null,
                'erp_bill_status'      => ($billResponse['Status'] ?? false) ? 1 : 0,
                'erp_bill_print_file'  => $billResponse['PrintFile']     ?? null,

                'synced'               => 1,
                'sync_status'          => 1,
                'sync_retry'           => 0,
                'sync_error'           => null,
                'sync_locked'          => 0,
                'sync_locked_at'       => null,
                'last_sync_at'         => $now->toDateTimeString(),
                'updated_at'           => $now->toDateTimeString(),
            ]);

        Log::info('[Job:SaleOrderBill] updateSlHeadAfterBill done', [
            'invoice_no'   => $invoiceNo,
            'erp_invoice'  => $billResponse['Invoice_No'] ?? null,
            'rows_updated' => $affected,
        ]);
    }

    // =========================================================================
    //  HELPERS
    // =========================================================================

    private function getCurrentFinYear(): string
    {
        $now  = Carbon::now();
        $year = $now->month >= 4 ? $now->year : $now->year - 1;
        return "{$year}-" . ($year + 1);
    }

    private function getCurrentFinYearSuffix(): string
    {
        $now  = Carbon::now();
        $year = $now->month >= 4 ? $now->year : $now->year - 1;
        return "{$year}" . ($year + 1);
    }
}