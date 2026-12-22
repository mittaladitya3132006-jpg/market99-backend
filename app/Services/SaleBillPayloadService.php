<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ⚠️ INTENTIONAL DUPLICATION: Ye ProcessSaleBill::buildPayload()/buildItems()/
 * buildTenderDetails() aur SaleBillSyncCommand::prepareOrderData() ko
 * line-for-line mirror karta hai. Isse Job class ko touch kiye bina "View
 * Payload" / "Push to ERP (edited)" feature invoice ke liye payload
 * on-demand (sync, queue ke bina) bana/bhej sakta hai.
 * Agar ProcessSaleBill me payload-logic badle, ye file bhi manually
 * update karo — dono kabhi drift nahi honi chahiye.
 */
class SaleBillPayloadService
{
    private const DB_CONN = 'sqlsrv';

    public function currentFyCode(?string $date = null): string
    {
        $dt = $date ? Carbon::parse($date) : Carbon::now();
        $year = $dt->month >= 4 ? $dt->year : $dt->year - 1;
        return "{$year}" . ($year + 1);
    }

    public function buildFromInvoice(string $invoiceNo, ?string $fyCode = null): array
    {
        $fyCode    = $fyCode ?? $this->currentFyCode();
        $headTable = "sl_head{$fyCode}";
        $tranTable = "sl_transaction{$fyCode}";
        $mpmTable  = "sl_mpm{$fyCode}";

        $head = DB::connection(self::DB_CONN)
            ->table($headTable)->where('invoice_no', $invoiceNo)->first();

        if (!$head) {
            throw new \RuntimeException("Invoice {$invoiceNo} not found in {$headTable}");
        }

        $transactions = DB::connection(self::DB_CONN)
            ->table($tranTable)->where('invoice_no', $invoiceNo)->get();

        $mpmRows = DB::connection(self::DB_CONN)
            ->table($mpmTable)->where('invoice_no', $invoiceNo)->get();

        $orderData = $this->prepareOrderData($head, $transactions);
        $docType   = (int) ($head->doc_type ?? 0);

        return $this->buildPayload(
            $orderData,
            $transactions->keyBy('item_code'),
            $mpmRows,
            $docType,
            $invoiceNo,
            $head->pos_bill_saved_at ?? null
        );
    }

    // ── SaleBillSyncCommand::prepareOrderData() se exact copy ──────────
    public function prepareOrderData($head, $transactions): array
    {
        $advanceEntry = [];
        if (!empty($head->advance_entry)) {
            $advanceEntry = is_string($head->advance_entry)
                ? json_decode($head->advance_entry, true)
                : (array) $head->advance_entry;
        }

        $listItems = [];
        foreach ($transactions as $txn) {
            $listItems[] = [
                'LogicUser_Code' => $txn->item_code ?? '',
                'AddlItemCode'   => $txn->addl_item_code ?? '',
                'Order_Qty'      => $txn->qty ?? 0,
                'Rate'           => $txn->rate ?? 0,
                'Tax_Amount'     => $txn->tax_amount ?? 0.0,
                'Remarks'        => $txn->remarks ?? '',
                'User_Column_1'  => $txn->user_column_1 ?? '',
                'User_Column_2'  => $txn->user_column_2 ?? '',
                'User_Column_3'  => $txn->user_column_3 ?? '',
                'User_Column_4'  => $txn->user_column_4 ?? '',
                'User_Column_5'  => $txn->user_column_5 ?? '',
                'Item_Order_ID'  => $txn->item_order_id ?? '',
                'Exfactory_Date' => $txn->exfactory_date ?? '',
                'Delivery_Date'  => $txn->delivery_date ?? '',
                'ItemDetCode'    => $txn->item_det_code ?? '',
                'Lot_Number'     => $txn->lot_number ?? '',
                'ItemDescription'=> $txn->item_description ?? '',
            ];
        }

        return [
            'Branch_Short_Name' => $head->branch_short_name ?? '',
            'Branch_Code' => $head->branch_code ?? 0,
            'Order_Date' => $head->pos_bill_saved_at 
                ? Carbon::parse($head->pos_bill_saved_at)->format('d/m/Y') 
                : Carbon::now()->format('d/m/Y'),
            'Party_User_code' => $head->party_user_code ?? '',
            'Party_Order_No' => $head->invoice_no ?? '',
            'External_Order_ID' => $head->external_order_id ?? '',
            'Remarks' => $head->remarks ?? '',
            'Tax_Region' => $head->tax_region ?? '',
            'RCU_Mem_Prefix' => $head->rcu_mem_prefix ?? '',
            'RCU_Mem_Number' => $head->rcu_mem_number ?? '',
            'RCU_Mobile_No' => $head->rcu_mobile_no ?? '',
            'RCU_Email' => $head->rcu_email ?? '',
            'RCU_First_Name' => $head->rcu_first_name ?? '',
            'RCU_Last_Name' => $head->rcu_last_name ?? '',
            'RCU_State' => $head->rcu_state ?? '',
            'RCU_PinCode' => $head->rcu_pincode ?? '',
            'RCU_Country' => $head->rcu_country ?? '',
            'RCU_City' => $head->rcu_city ?? '',
            'RCU_GST_No' => $head->rcu_gst_no ?? '',
            'Billing_FirstName' => $head->billing_first_name ?? '',
            'Billing_MiddleName' => $head->billing_middle_name ?? '',
            'Billing_LastName' => $head->billing_last_name ?? '',
            'Billing_MobileNo' => $head->billing_mobile_no ?? '',
            'Billing_EmailID' => $head->billing_email_id ?? '',
            'Billing_Address1' => $head->billing_address1 ?? '',
            'Billing_Address2' => $head->billing_address2 ?? '',
            'Billing_Country' => $head->billing_country ?? '',
            'Billing_State' => $head->billing_state ?? '',
            'Billing_City' => $head->billing_city ?? '',
            'Billing_PinCode' => $head->billing_pincode ?? '',
            'Billing_ContactPerson' => $head->billing_contact_person ?? '',
            'Billing_Location' => $head->billing_location ?? '',
            'Shipping_FirstName' => $head->shipping_first_name ?? '',
            'Shipping_MiddleName' => $head->shipping_middle_name ?? '',
            'Shipping_LastName' => $head->shipping_last_name ?? '',
            'Shipping_MobileNo' => $head->shipping_mobile_no ?? '',
            'Shipping_EmailID' => $head->shipping_email_id ?? '',
            'Shipping_Address1' => $head->shipping_address1 ?? '',
            'Shipping_Address2' => $head->shipping_address2 ?? '',
            'Shipping_Country' => $head->shipping_country ?? '',
            'Shipping_State' => $head->shipping_state ?? '',
            'Shipping_City' => $head->shipping_city ?? '',
            'Shipping_PinCode' => $head->shipping_pincode ?? '',
            'Shipping_ContactPerson' => $head->shipping_contact_person ?? '',
            'Shipping_Location' => $head->shipping_location ?? '',
            'Payment_Method' => $head->payment_method ?? '',
            'Exfactory_Date' => $head->exfactory_date ?? '',
            'Delivery_Date' => $head->delivery_date ?? '',
            'Delivery_Time' => $head->delivery_time ?? '',
            'Total_Other_Val_1' => $head->total_other_val_1 ?? 0.0,
            'Total_Other_Val_2' => $head->total_other_val_2 ?? 0.0,
            'Total_Other_Val_3' => $head->total_other_val_3 ?? 0.0,
            'Total_Other_Val_4' => $head->total_other_val_4 ?? 0.0,
            'Total_Other_Val_5' => $head->total_other_val_5 ?? 0.0,
            'Total_Other_Val_6' => $head->total_other_val_6 ?? 0.0,
            'Total_Other_Val_7' => $head->total_other_val_7 ?? 0.0,
            'Indirect_Customer_User_Code' => $head->indirect_customer_user_code ?? '',
            'ActEntryPartyUserCode' => $head->act_entry_party_user_code ?? '',
            'Agent_Name' => $head->agent_name ?? '',
            'Company_Name' => $head->company_name ?? '',
            'Transport_Name' => $head->transport_name ?? '',
            'Indirect_Order_No' => $head->indirect_order_no ?? '',
            'Indirect_Order_Date' => $head->indirect_order_date ?? '',
            'Order_Type' => $head->order_type ?? '',
            'Party_Order_Date' => $head->party_order_date ?? '',
            'Doc_Through' => $head->doc_through ?? '',
            'Branch_Order_Date' => $head->branch_order_date ?? '',
            'Delv_Vessel_Fight_No' => $head->delv_vessel_fight_no ?? '',
            'AdvanceEntry' => $advanceEntry,
            'ListItems' => $listItems,
            'Ext_Bill_No' => $head->ext_bill_no ?? '',
        ];
    }

    // ── ProcessSaleBill::buildPayload() se exact copy — bas transactionRows/
    //    mpmRows params se aate hain instead of internal query ─────────────
    public function buildPayload(array $d, $transactionRows, $mpmRows, int $docType, string $invoiceNo, ?string $posBillSavedAt = null): array
    {
        $branch = DB::connection(self::DB_CONN)
            ->table('branches')->where('branch_code', $d['Branch_Code'])->first();

        if (!$branch || empty($branch->Fin_Act_Code)) {
            throw new \Exception("Account user code not found for branch {$d['Branch_Code']}");
        }

        $partyUserCode = (int) ($branch->Fin_Act_Code ?? 0);

        $seriesPrefix = match ($docType) {
            1 => 'J', 2 => 'B', 3 => 'R', default => 'J',
        };

        // ── ProcessSaleBill::buildPayload() se exact mirror ────────────────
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
            $schemePercent = $schemeCode ? (float) preg_replace('/[^0-9.]/', '', $schemeCode) : 0.0;

            $cdP = 0.0; $tdP = 0.0; $schemeRs = 0.0;

            if ($schmType === 2 && $offerType === 1) {
                $cdP = $schemePercent;
            } elseif ($schmType === 2 && $offerType === 2) {
                $tdP = $schemePercent;
            } else {
                $schemeRs = $discount;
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

    private function buildTenderDetails($mpmRows): array
    {
        if ($mpmRows->isEmpty()) return [];

        $tenders = [];
        foreach ($mpmRows as $row) {
            $amount = (float) ($row->amount ?? 0);
            if ($amount <= 0) continue;

            $mode = strtoupper(trim($row->mode ?? ''));
            $isCardOrUpi = in_array($mode, ['CARD', 'UPI'], true);

            $tenders[] = [
                'TenderType' => $isCardOrUpi ? 'CARD' : 'CASH',
                'CardName' => $isCardOrUpi ? 'EDC MACHINES' : '',
                'CardNo' => $isCardOrUpi ? '1006' : '',
                'GiftVoucherNo' => '',
                'Amount' => $amount,
            ];
        }

        return $tenders;
    }
}