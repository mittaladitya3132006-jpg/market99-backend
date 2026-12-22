<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Diagnostic export — dumps EVERY column from SL_Head20262027 and
 * SL_Txn20262027 (no aggregation) for a branch+date, so you can
 * visually inspect (in Excel) which column links a Sale Return
 * (SR) back to its original Sale (SL) voucher.
 */
class SaleReturnLinkDebugController extends Controller
{
    /**
     * All columns we know about on the Header table.
     */
    protected const HEAD_COLUMNS = [
        'Vouch_Num', 'Vouch_Date', 'Vouch_Code', 'pay_mode', 'Act_Code',
        'cust_code', 'agent_code', 'Bill_Cust_Code', 'Branch_Code', 'Series_Code',
        'Number_', 'Net_Amt', 'Vouch_time', 'Comm_Calc_Code', 'Deleted',
        'Tax_Reg_Code', 'Member_Code', 'Form_Code', 'Config_Code', 'Skip_Stock',
        'Stock_Trans', 'Delv_Vouch_Code', 'Act_Code_For_Txn_X', 'Currency_Code',
        'MPM_Code', 'Store_Code', 'Chq_No', 'Chq_Date', 'gross_amt', 'sp_discount',
        'adjustment_b', 'freight', 'tot_commission_p', 'tot_mfees_p', 'tot_rdf_p',
        'Tot_sp_commission_p', 'tot_labour_u', 'tot_adjustment_u', 'tot_excise_u',
        'tot_tax_1', 'tot_tax_2', 'tot_tax_3', 'tot_sur_on_tax3', 'tot_scheme_u',
        'tot_scheme_rs', 'tot_adjust_rs', 'tot_dn', 'tot_cn', 'tot_display',
        'tot_handling', 'tot_postage', 'round_amt', 'PCount', 'Bill_Type',
        'New_Vouch_Num', 'Cashier_Code', 'Shift_Code',
    ];

    /**
     * All columns we know about on the Transaction table.
     */
    protected const TXN_COLUMNS = [
        'Code', 'Vouch_Code', 'Lot_Code', 'Item_Det_Code', 'Rate',
        'Comm_Calc_Code', 'Godown_Code', 'Sale_or_SR', 'Deleted', 'Order_Code',
        'PS_Txn_Code', 'Agent_Code', 'Comm_It_Desc_Code', 'Lot_Bin_Code',
        'Item_PL_Code', 'Item_Type', 'CF_Qty', 'Sa_Subs_Lot', 'Excise_Amt_Rate',
        'Challan_Code', 'Tot_Qty', 'calc_commission', 'calc_labour', 'calc_rdf',
        'calc_mfees', 'calc_sp_commission', 'calc_tax_1', 'calc_tax_2', 'calc_tax_3',
        'calc_sur_on_tax3', 'calc_adjustment_u', 'calc_freight', 'calc_spdisc',
        'calc_adjust', 'Qty_Weight', 'Calc_Excise_U', 'Calc_Scheme_U', 'Calc_DN',
        'Calc_CN', 'Calc_Display', 'Calc_Handling', 'Calc_Postage', 'Calc_Scheme_Rs',
        'Calc_Adjust_Rs', 'Free_Qty', 'Repl_Qty', 'Calc_Gross_Amt', 'Calc_Net_Amt',
        'Calc_Round', 'Sample_Qty', 'Calc_Sale_Amt',
    ];

    /**
     * GET /api/debug/sale-return-link-export?branch_code=5003&date=2026-09-06
     */
    public function export(Request $request)
    {
        set_time_limit(180);
        ini_set('memory_limit', '512M');

        $request->validate([
            'branch_code' => 'required|string',
            'date'        => 'required|date_format:Y-m-d',
        ]);

        $branchCode = $request->query('branch_code');
        $date       = $request->query('date');
        $nextDay    = date('Y-m-d', strtotime($date . ' +1 day'));

        // Build aliased SELECT list — HD_<col> / TXN_<col> — so
        // same-named columns on both tables (Vouch_Code, Deleted,
        // Comm_Calc_Code, Agent_Code) don't collide.
        $selectParts = [];
        $outputColumns = [];

        foreach (self::HEAD_COLUMNS as $col) {
            $alias = "HD_{$col}";
            $selectParts[]   = "HD.{$col} AS {$alias}";
            $outputColumns[] = $alias;
        }

        foreach (self::TXN_COLUMNS as $col) {
            $alias = "TXN_{$col}";
            $selectParts[]   = "TXN.{$col} AS {$alias}";
            $outputColumns[] = $alias;
        }

        // SR_Amount lives on the payment (MPM) table, not Header/Txn.
        $selectParts[]   = 'SLMPM.SR_Amount AS SR_Amount';
        $outputColumns[] = 'SR_Amount';

        $selectSql = implode(",\n    ", $selectParts);

        $sql = <<<SQL
SELECT
    {$selectSql}
FROM SL_Head20262027 AS HD
JOIN SL_Txn20262027 AS TXN ON TXN.Vouch_Code = HD.Vouch_Code
LEFT JOIN SL_MPM20262027 AS SLMPM ON HD.MPM_Code = SLMPM.Code
WHERE HD.Vouch_Date >= :startDate
  AND HD.Vouch_Date < :nextDay
  AND HD.Branch_Code = :branchCode
  AND HD.Deleted = 0
ORDER BY HD.Vouch_Code, TXN.Code
SQL;

        $rows = DB::connection('sqlsrv2')->select($sql, [
            'startDate'  => $date,
            'nextDay'    => $nextDay,
            'branchCode' => $branchCode,
        ]);

        // ── Build the XLSX ──────────────────────────────────────
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sale-Return-Link-Debug');

        foreach ($outputColumns as $i => $colName) {
            $sheet->setCellValueByColumnAndRow($i + 1, 1, $colName);
        }

        $rowNum = 2;
        foreach ($rows as $row) {
            $rowArray = (array) $row;
            foreach ($outputColumns as $i => $colName) {
                $value = $rowArray[$colName] ?? null;
                $sheet->setCellValueByColumnAndRow($i + 1, $rowNum, is_object($value) || is_array($value) ? (string) json_encode($value) : (string) $value);
            }
            $rowNum++;
        }

        $fileName = "sale_return_link_debug_{$branchCode}_{$date}.xlsx";
        $tempPath = storage_path('app/' . $fileName);

        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return response()->download($tempPath, $fileName)->deleteFileAfterSend(true);
    }
}