<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SaleReportSyncService
{
    protected const SOURCE_CONNECTION      = 'sqlsrv2';
    protected const DESTINATION_CONNECTION = 'sqlsrv';
    protected const DESTINATION_TABLE      = 'Central_Sale_Report_Sync';
    protected const CHUNK_SIZE             = 25;

    /**
     * Reads one branch's sale data for one day from sqlsrv2 and
     * inserts it into Central_Sale_Report_Sync on sqlsrv.
     * Safe to re-run — duplicates are silently skipped by the
     * destination table's IGNORE_DUP_KEY unique index.
     *
     * @return int Number of rows fetched from source (not
     *             necessarily all inserted, if some were duplicates)
     */
    public function sync(string $branchCode, string $date): int
    {
        $rows = $this->fetchRows($branchCode, $date);

        if (empty($rows)) {
            return 0;
        }

        $this->insertIntoDestination(array_map(fn ($row) => (array) $row, $rows));

        return count($rows);
    }

    /**
     * Runs the source query and returns raw stdClass rows
     * (Vouch_Code, Item_Det_Code, Lot_Code, Branch_Code, etc.)
     * without inserting anywhere — reusable by other services.
     *
     * $afterTime / $beforeTime (optional, 'HH:mm:ss') restrict to a
     * time-of-day window within $date — used for running the sync
     * twice a night (e.g. before 23:00, then 23:00-23:50).
     */
    public function fetchRows(string $branchCode, string $date, ?string $afterTime = null, ?string $beforeTime = null): array
    {
        return $this->fetchFromSource($branchCode, $date, $afterTime, $beforeTime);
    }

    protected function fetchFromSource(string $branchCode, string $date, ?string $afterTime = null, ?string $beforeTime = null): array
    {
        $sql = <<<SQL
;WITH 

SL_Head_All AS
(
    SELECT 
        HD.Vouch_Num, HD.Vouch_Date, HD.Vouch_Code, HD.pay_mode, HD.Act_Code,
        HD.cust_code, HD.agent_code, HD.Bill_Cust_Code, HD.Branch_Code, HD.Series_Code,
        HD.Number_, HD.Net_Amt, HD.Vouch_time, HD.Comm_Calc_Code, HD.Deleted,
        HD.Tax_Reg_Code, HD.Member_Code, HD.Form_Code, HD.Config_Code, HD.Skip_Stock,
        HD.Stock_Trans, HD.Delv_Vouch_Code, HD.Act_Code_For_Txn_X, HD.Currency_Code,
        HD.MPM_Code, HD.Store_Code, HD.Chq_No, HD.Chq_Date, HD.gross_amt, HD.sp_discount,
        HD.adjustment_b, HD.freight, HD.tot_commission_p, HD.tot_mfees_p, HD.tot_rdf_p,
        HD.Tot_sp_commission_p, HD.tot_labour_u, HD.tot_adjustment_u, HD.tot_excise_u,
        HD.tot_tax_1, HD.tot_tax_2, HD.tot_tax_3, HD.tot_sur_on_tax3, HD.tot_scheme_u,
        HD.tot_scheme_rs, HD.tot_adjust_rs, HD.tot_dn, HD.tot_cn, HD.tot_display,
        HD.tot_handling, HD.tot_postage, HD.round_amt, HD.PCount, HD.Bill_Type,
        HD.New_Vouch_Num,
        '20262027' AS FY, '20262027' AS Fin_Year, 1 AS Post_In_Accounts,
        'SALE' AS Doc_Type, '20262027' AS Doc_Fin_Year,
        HD.Cashier_Code, HD.Shift_Code, 1 AS Report_Display_Order
    FROM SL_Head20262027 AS HD
    WHERE HD.Vouch_Date >= :startDate1
      AND HD.Vouch_Date < DATEADD(day, 1, :endDate1)
      {{TIME_FILTER_1}}
),

SL_Txn_All AS
(
    SELECT 
        TXN.Code, TXN.Vouch_Code, TXN.Lot_Code, TXN.Item_Det_Code, TXN.Rate,
        TXN.Comm_Calc_Code, TXN.Godown_Code, TXN.Sale_or_SR, TXN.Deleted, TXN.Order_Code,
        TXN.PS_Txn_Code, TXN.Agent_Code, TXN.Comm_It_Desc_Code, TXN.Lot_Bin_Code,
        TXN.Item_PL_Code, TXN.Item_Type, TXN.CF_Qty, TXN.Sa_Subs_Lot, TXN.Excise_Amt_Rate,
        TXN.Challan_Code, '20262027' AS FY, TXN.Tot_Qty, TXN.calc_commission,
        TXN.calc_labour, TXN.calc_rdf, TXN.calc_mfees, TXN.calc_sp_commission,
        TXN.calc_tax_1, TXN.calc_tax_2, TXN.calc_tax_3, TXN.calc_sur_on_tax3,
        TXN.calc_adjustment_u, TXN.calc_freight, TXN.calc_spdisc, TXN.calc_adjust,
        TXN.Qty_Weight, TXN.Calc_Excise_U, TXN.Calc_Scheme_U, TXN.Calc_DN, TXN.Calc_CN,
        TXN.Calc_Display, TXN.Calc_Handling, TXN.Calc_Postage, TXN.Calc_Scheme_Rs,
        TXN.Calc_Adjust_Rs, TXN.Free_Qty, TXN.Repl_Qty, TXN.Calc_Gross_Amt,
        TXN.Calc_Net_Amt, TXN.Calc_Round, TXN.Sample_Qty, TXN.Calc_Sale_Amt, 0 AS Org_Qty
    FROM SL_Txn20262027 AS TXN
),

SL_MPM_All AS
(
    SELECT 
        HD.Code, HD.Vouch_Code, HD.Cash_Amount, HD.Credit_Amount, HD.CC_Amount,
        HD.Cheque_Amount, HD.Gift_Vouch_Amount, HD.MS_Card_Code, HD.SR_Amount,
        HD.Advance_Amount, HD.Adjusted_Amount, HD.Finance_Amount,
        HD.Finance_Expense_Amount, HD.Finance_Entry_Date, '20262027' AS FY
    FROM SL_MPM20262027 AS HD
)

SELECT 
    HD.Vouch_Code               AS Vouch_Code,
    HD.Vouch_Num                AS Vouch_Num,
    HD.Vouch_Time               AS Vouch_Time,
    HD.Vouch_Date               AS Vouch_Date,
    ACCTS.Act_name              AS Act_Name,
    ACCTS.Act_Code              AS ActCode,
    ACCTS.User_Code             AS ActUser_Code,
    HD.Pay_Mode                 AS Pay_Mode,
    BM.Branch_Code              AS Branch_Code,
    BM.Branch_Name              AS Branch_Name,
    CCI.Tax_1                   AS Tax_1_Per,
    CCI.Tax_2                   AS Tax_2_Per,
    (CCI.Tax_3 + CCI.Sur_On_Tax3) AS Tax_3_Per,
    CCI.TAX_1                   AS CGST_Per,
    IIF(CCI.Tax_1 <> 0, CCI.Tax_3, 0) AS SGST_Per,
    IIF(CCI.Tax_1 = 0, CCI.Tax_3, 0)  AS IGST_Per,
    TXN.Rate                    AS Rate1,
    TXN.Lot_Code                AS Lot_Code,
    LM.Lot_Number                AS Lot_Number,
    HD.Vouch_Date                AS Period,
    '20262027'                   AS Fin_Year,
    MAX(IMD.User_Code)           AS User_Code,
    IMD.Item_Det_Code            AS Item_Det_Code,
    HSN.HS_Code                  AS HS_Code,
    HD.New_Vouch_num             AS New_Vouch_Num,
    HD.round_amt                 AS Round_Amt,
    MAX(SLMPM.CC_Amount)         AS CC_Amount,
    MAX(
        CASE WHEN HD.Pay_Mode = 'CH' AND HD.MPM_Code = 0
             THEN HD.Net_Amt ELSE SLMPM.Cash_Amount END
    )                             AS Cash_Amount,
    MAX(SLMPM.Credit_Amount)      AS Credit_Amount,
    MAX(SLMPM.Gift_Vouch_Amount)  AS Gift_Vouch_Amount,
    MAX(SLMPM.SR_Amount)          AS SR_Amount,
    MAX(SLMPM.Adjusted_Amount)    AS Adjusted_Amount,
    TXN.Sale_Or_Sr                AS Sale_Or_Sr,
    CASE WHEN HD.FY = 'CHAL' THEN 'CH' ELSE 'SL' END AS QueryType,
    SUM(TXN.calc_tax_3 + TXN.calc_sur_on_tax3) AS Tot_Tax3_Amt,
    SUM(TXN.calc_tax_2)                        AS Tot_Tax2_Amt,
    0                             AS Sur_On_Tax3,
    SUM(TXN.calc_tax_1)           AS Tot_Tax1_Amt,
    SUM(
        CASE WHEN (CCI.Tax_1_ACT_GST_Type = 1 OR CCI.Tax_2_ACT_GST_Type = 1 OR CCI.Tax_3_ACT_GST_Type = 1)
             THEN CASE WHEN TXN.sale_or_sr = 'SL' THEN TXN.calc_tax_1 ELSE TXN.calc_tax_1 * -1 END
             ELSE 0 END
    )                             AS Tot_CGSTAmt,
    SUM(
        CASE WHEN (CCI.Tax_1_ACT_GST_Type = 2 OR CCI.Tax_2_ACT_GST_Type = 2 OR CCI.Tax_3_ACT_GST_Type = 2)
             THEN CASE WHEN TXN.sale_or_sr = 'SL' THEN TXN.calc_tax_1 ELSE TXN.calc_tax_1 * -1 END
             ELSE 0 END
    )                             AS Tot_SGSTAmt,
    SUM(
        CASE WHEN (CCI.Tax_1_ACT_GST_Type = 3 OR CCI.Tax_2_ACT_GST_Type = 3 OR CCI.Tax_3_ACT_GST_Type = 3)
             THEN CASE WHEN TXN.sale_or_sr = 'SL' THEN TXN.calc_tax_1 ELSE TXN.calc_tax_1 * -1 END
             ELSE 0 END
    )                             AS Tot_IGSTAmt,
    SUM(TXN.Tot_Qty / 1)          AS Tot_Qty,
    SUM(TXN.Calc_Gross_Amt)       AS Gross_Amt,
    SUM(TXN.Tot_Qty * LM.Basic_rate) AS UDAmt,
    SUM(TXN.Calc_Net_Amt)         AS Calc_Net_Amt,
    SUM(
        0
        + TXN.Calc_commission + TXN.calc_sp_commission + TXN.calc_rdf
        + TXN.calc_scheme_u + TXN.calc_scheme_rs + TXN.calc_mfees
        + TXN.calc_excise_u + TXN.Calc_adjustment_u + TXN.Calc_adjust_rs
        + TXN.Calc_freight + TXN.calc_adjust + TXN.Calc_Spdisc
        + TXN.Calc_DN + TXN.Calc_CN + TXN.Calc_Display
        + TXN.Calc_Handling + TXN.calc_Postage + TXN.calc_Round + TXN.calc_Labour
    )                             AS UdNet_Amt_2,
    SUM(TXN.Calc_commission)      AS Tot_Commission_Amt,
    SUM(TXN.calc_sp_commission)   AS Tot_SP_Commission_Amt,
    SUM(TXN.calc_rdf)             AS Tot_RDF_Amt,
    SUM(TXN.calc_scheme_u)        AS Tot_Scheme_U_Amt,
    SUM(TXN.calc_mfees)           AS Tot_MFees_Amt,
    SUM(TXN.calc_excise_u)        AS Tot_Excise_U_Amt,
    SUM(TXN.Calc_adjustment_u)    AS Tot_Adjustment_U_Amt,
    SUM(TXN.Calc_freight)         AS Tot_Freight_Amt,
    SUM(TXN.calc_adjust)          AS Tot_Adjust_Amt,
    SUM(TXN.Calc_Spdisc)          AS Tot_SpDisc_Amt,
    SUM(TXN.Calc_DN)              AS Tot_DN_Amt,
    SUM(TXN.Calc_CN)              AS Tot_CN_Amt,
    SUM(TXN.Calc_Display)         AS Tot_Display_Amt,
    SUM(TXN.Calc_Handling)        AS Tot_Handling_Amt,
    SUM(TXN.calc_Postage)         AS Tot_Postage_Amt,
    SUM(TXN.calc_Round)           AS Tot_Round_Amt,
    SUM(TXN.calc_Labour)          AS Tot_Labour_Amt,
    0                             AS Card_CC_Amount,
    SUM(TXN.Calc_Scheme_Rs)       AS Tot_Scheme_Rs,
    SUM(TXN.Calc_Adjust_Rs)       AS Tot_Adjust_Rs

FROM SL_Txn_All AS TXN

JOIN SL_Head_All AS HD
    ON TXN.Vouch_Code = HD.Vouch_Code
    AND HD.FY = TXN.FY
    AND HD.Vouch_Date >= :startDate2
    AND HD.Vouch_Date < DATEADD(day, 1, :endDate2)
    {{TIME_FILTER_2}}
    AND HD.Deleted = 0
    AND ((HD.FY = 'CHAL' AND HD.Post_In_Accounts = 1) OR HD.FY <> 'CHAL')
    AND HD.Branch_Code = :branchCode1

LEFT JOIN SL_MPM_All AS SLMPM ON HD.MPM_Code = SLMPM.Code
JOIN Comm_Calc_Info AS CCI ON TXN.Comm_Calc_Code = CCI.Code
JOIN Branch_Mst AS BM ON HD.Branch_Code = BM.Branch_Code
JOIN LOT_Mst AS LM ON TXN.Lot_code = LM.Lot_Code
    AND (TXN.Sa_Subs_Lot = 1 OR LM.Puv_Code <> 'SA')
JOIN It_Mst_Det AS IMD ON LM.Item_Det_Code = IMD.Item_Det_Code
JOIN It_Mst_O_Det AS IMOD ON IMD.Item_O_Det_Code = IMOD.Code
JOIN It_Mst_Hd AS IMH ON IMD.Item_Hd_Code = IMH.Item_Hd_Code
JOIN Comp_Mst AS CM ON IMH.Comp_Code = CM.Comp_Code
JOIN Item_Color_Mst AS ICM ON IMH.Color_Code = ICM.Color_Code
JOIN It_Mst_Names AS IMN ON IMH.Item_Name_Code = IMN.Item_Name_Code
JOIN Pack_Mst AS PM ON IMD.Pack_Code = PM.Pack_Code
JOIN Comm_It_Desc AS CID ON IMH.Comm_It_Desc_Code = CID.Code
JOIN HS_Mst AS HSN ON IMH.HS_Code = HSN.Code
LEFT JOIN Store_Mst AS SM ON HD.Store_Code = SM.Code
JOIN Accounts AS ACCTS ON HD.Cust_Code = ACCTS.Act_Code
JOIN Comm_Calc_Info AS CciBm ON HD.Comm_Calc_Code = CciBm.Code
JOIN Branch_Mst AS BM1 ON CciBm.ST_Branch_Code = BM1.Branch_Code
    AND (HD.Stock_Trans = 0 OR (HD.Stock_Trans = 1 AND BM1.Show_ST_As_Sale = 1))
JOIN Bill_ser AS BS ON HD.Series_code = BS.Series_Code

GROUP BY 
    HD.Vouch_Code, HD.Vouch_Num, HD.Vouch_Time, HD.Vouch_Date,
    ACCTS.Act_name, ACCTS.Act_Code, ACCTS.User_Code,
    HD.Pay_Mode, BM.Branch_Code, BM.Branch_Name,
    CCI.Tax_1, CCI.Tax_2, CCI.Tax_3, CCI.Sur_On_Tax3,
    TXN.Rate, TXN.Lot_Code, LM.Lot_Number, IMD.Item_Det_Code, HSN.HS_Code,
    HD.New_Vouch_num, HD.round_amt, HD.FY, TXN.Sale_Or_Sr

OPTION(RECOMPILE);
SQL;

        // Build the optional time-window filter and substitute it
        // into both placeholder spots in the query — separate named
        // params per spot (MSSQL doesn't reliably support reusing
        // the same named parameter twice in one query).
        $timeBindings = [];

        $filter1Parts = [];
        $filter2Parts = [];

        if ($afterTime) {
            $filter1Parts[] = 'AND HD.Vouch_Time >= :afterTime1';
            $filter2Parts[] = 'AND HD.Vouch_Time >= :afterTime2';
            $timeBindings['afterTime1'] = $date . ' ' . $afterTime;
            $timeBindings['afterTime2'] = $date . ' ' . $afterTime;
        }

        if ($beforeTime) {
            $filter1Parts[] = 'AND HD.Vouch_Time < :beforeTime1';
            $filter2Parts[] = 'AND HD.Vouch_Time < :beforeTime2';
            $timeBindings['beforeTime1'] = $date . ' ' . $beforeTime;
            $timeBindings['beforeTime2'] = $date . ' ' . $beforeTime;
        }

        $sql = str_replace('{{TIME_FILTER_1}}', implode(' ', $filter1Parts), $sql);
        $sql = str_replace('{{TIME_FILTER_2}}', implode(' ', $filter2Parts), $sql);

        $results = DB::connection(self::SOURCE_CONNECTION)->select($sql, array_merge([
            'startDate1'  => $date,
            'endDate1'    => $date,
            'startDate2'  => $date,
            'endDate2'    => $date,
            'branchCode1' => $branchCode,
        ], $timeBindings));

        return $results;
    }

    protected function insertIntoDestination(array $rows): void
    {
        $chunks = array_chunk($rows, self::CHUNK_SIZE);

        foreach ($chunks as $chunk) {
            // IGNORE_DUP_KEY on the destination's unique index means
            // SQL Server silently skips duplicate rows within the
            // batch instead of throwing — safe to just insert.
            DB::connection(self::DESTINATION_CONNECTION)
                ->table(self::DESTINATION_TABLE)
                ->insert($chunk);
        }
    }
}