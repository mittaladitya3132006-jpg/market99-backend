<?php
// app/Http/Controllers/Api/ErpPosComparisonController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ErpPosComparisonController extends Controller
{
    private const POS_DB_CONN = 'sqlsrv';   // cpdb — POS local bills
    private const ERP_DB_CONN = 'sqlsrv2';  // ERP database

    /**
     * GET /api/erp-pos-comparison
     * Params: from_date (required), to_date (required), branch_code (required, comma separated)
     *
     * Besides matched / mismatched / missing_in_erp / missing_in_pos the answer has "duplicate_in_erp":
     * POS bills that exist in the ERP on MORE THAN ONE live voucher (same Remarks2 = POS invoice no.).
     */
    public function compare(Request $request)
    {
        $request->validate([
            'from_date'   => 'required|date',
            'to_date'     => 'required|date',
            'branch_code' => 'required|string',
        ]);

        $fromDate = $request->from_date;
        $toDate   = $request->to_date;
        $nextDay  = date('Y-m-d', strtotime($toDate . ' +1 day'));
        $finYear  = $this->currentFy();
        $branchList = $this->intList($request->branch_code);

        $posRows = $this->fetchPosRecords($finYear, $fromDate, $nextDay, $branchList);
        $erpRaw  = $this->fetchErpRows($finYear, $fromDate, $nextDay, $branchList);   // one entry per ERP voucher line
        $erpRows = $this->keyErpRows($erpRaw);
        $branchNames = $this->fetchBranchNames($branchList);

        $result = $this->buildComparison($posRows, $erpRows, $branchNames);
        $result = $this->addErpDuplicates($result, $erpRaw, $posRows, $branchNames);

        return response()->json($result);
    }

    // =========================================================================
    //  POS SIDE (cpdb.sl_head{FY}) — keyed by branch_code + invoice_no
    // =========================================================================

    private function fetchPosRecords(string $finYear, string $fromDate, string $nextDay, string $branchList): array
    {
        $sql = "
            SELECT
                branch_code,
                invoice_no,
                vouch_code,
                total_qty,
                erp_invoice_no,
                total_amount,
                taxable_amount,
                tax_amount,
                erp_bill_status,
                sync_status
            FROM sl_head{$finYear}
            WHERE pos_bill_saved_at >= ? AND pos_bill_saved_at < ?
              AND branch_code IN ({$branchList})
        ";

        $rows = DB::connection(self::POS_DB_CONN)->select($sql, [$fromDate, $nextDay]);

        $keyed = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $key = $this->matchKey($r['branch_code'], $r['erp_invoice_no']);
            $keyed[$key] = [
                'branch_code'   => $r['branch_code'],
                'invoice_no'    => $r['invoice_no'],
                'vouch_code'    => $r['vouch_code'],
                'qty'           => (float) $r['total_qty'],
                'amount'        => (float) $r['total_amount'],
                'taxable_amount'=> (float) $r['taxable_amount'],
                'tax_amount'    => (float) $r['tax_amount'],
                'erp_bill_status' => $r['erp_bill_status'],
                'sync_status'   => $r['sync_status'],
            ];
        }

        return $keyed;
    }

    // =========================================================================
    //  ERP SIDE (SL_Head{FY} / SL_Txn{FY}) — keyed by branch_code + Remarks2
    // =========================================================================

    private function fetchErpRows(string $finYear, string $fromDate, string $nextDay, string $branchList): array
    {
        $sql = "
            ;WITH
            SL_Head_All As (
                Select HD.Vouch_Num, HD.Vouch_Date, HD.Vouch_Code, HD.Branch_Code, HD.Series_Code, HD.Number_,
                       HD.Vouch_time, HD.Comm_Calc_Code, HD.Deleted, HD.Stock_Trans, HD.New_Vouch_Num,
                       '{$finYear}' as FY
                FROM SL_Head{$finYear} as HD
                WHERE HD.Vouch_Date>=? AND HD.Vouch_Date<?
            )
            ,SL_Txn_All As (
                Select TXN.Vouch_Code, TXN.Comm_Calc_Code, TXN.Sale_or_SR,
                       '{$finYear}' as FY, TXN.Tot_Qty, TXN.Rate,
                       TXN.calc_commission, TXN.calc_sp_commission, TXN.calc_rdf, TXN.Calc_Scheme_U, TXN.Calc_Scheme_Rs,
                       TXN.calc_spdisc, TXN.calc_tax_1, TXN.calc_tax_3, TXN.calc_sur_on_tax3,
                       TXN.Calc_Gross_Amt, TXN.Calc_Net_Amt
                FROM SL_Txn{$finYear} as TXN
            )
            ,SL_Head_1_All As (
                Select HD.Vouch_Code, HD.Remarks2, '{$finYear}' as FY
                FROM SL_Head1{$finYear} as HD
            )
            SELECT
                BM.Branch_Code
               ,HD.Vouch_Code
               ,HD.New_Vouch_num
               ,MAX(SLHead1.Remarks2) as Remarks2
               ,SUM(Txn.Calc_Gross_Amt) As Gross_Amt
               ,SUM(TXN.Calc_Net_Amt) AS Net_Amt
               ,sum(0 + TXN.calc_commission + TXN.calc_sp_commission + TXN.calc_rdf + TXN.Calc_Scheme_U + TXN.Calc_Scheme_Rs + TXN.calc_spdisc) As Calc_Net_Amt
               ,SUM(Txn.calc_tax_1) As Tot_Tax1_Amt
               ,SUM(Txn.calc_tax_3 + Txn.calc_sur_on_tax3) As Tot_Tax3_Amt
               ,SUM(TXN.Tot_Qty) As Tot_Qty
               ,TXN.Sale_Or_Sr
            FROM SL_Txn_All as TXN
               JOIN SL_Head_All as HD
                    on TXN.Vouch_Code=HD.Vouch_Code and HD.FY=TXN.FY
                    AND HD.Deleted = 0
                    AND HD.Branch_Code IN ({$branchList})
               JOIN Comm_Calc_Info as CCI on TXN.Comm_Calc_Code=CCI.Code
               JOIN Branch_Mst as BM on HD.Branch_Code=BM.Branch_Code
               JOIN Comm_Calc_Info As CciBm on HD.Comm_Calc_Code = CciBm.Code
               JOIN Branch_Mst As BM1 on CciBm.ST_Branch_Code=BM1.Branch_Code
                    AND (HD.Stock_Trans = 0 OR (HD.Stock_Trans = 1 AND BM1.Show_ST_As_Sale = 1))
               JOIN Bill_ser AS BS on HD.Series_code=BS.Series_Code
                    AND BS.series = 'J' + RIGHT('000' + CAST(HD.Branch_Code AS VARCHAR(10)), 3)
               LEFT JOIN SL_Head_1_All as SLHead1 on HD.Vouch_Code=SLHead1.Vouch_Code and HD.FY=SLHead1.FY
            GROUP BY
                BM.Branch_Code
               ,HD.Vouch_Code
               ,HD.New_Vouch_num
               ,TXN.Sale_Or_Sr
            Option(RECOMPILE)
        ";

        $rows = DB::connection(self::ERP_DB_CONN)->select($sql, [$fromDate, $nextDay]);

        return array_map(fn ($row) => (array) $row, $rows);
    }

    /** ERP rows keyed by branch_code + New_Vouch_Num (same logic as before, only moved out of the query method). */
    private function keyErpRows(array $rows): array
    {
        $keyed = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $grossAmt   = (float) ($r['Gross_Amt'] ?? 0);
            $calcNetAmt = (float) ($r['Calc_Net_Amt'] ?? 0);
            $netAmt   = (float) ($r['Net_Amt'] ?? 0); // Calc_Net_Amt already negative
            $key = $this->matchKey($r['Branch_Code'], $r['New_Vouch_num']);
            $keyed[$key] = [
                'branch_code'  => $r['Branch_Code'],
                'invoice_no'   => $r['Remarks2'],
                'vouch_code'   => $r['Vouch_Code'],
                'new_vouch_num'=> $r['New_Vouch_num'],
                'qty'          => (float) $r['Tot_Qty'],
                'amount'       => $netAmt,
                'gross_amount' => $grossAmt,
                'tax_amount'   => (float) $r['Tot_Tax1_Amt'] + (float) $r['Tot_Tax3_Amt'],
                'sale_or_sr'   => $r['Sale_Or_Sr'],
            ];
        }

        return $keyed;
    }

    // =========================================================================
    //  BRANCH NAMES (cpdb.branches)
    // =========================================================================

    private function fetchBranchNames(string $branchList): array
    {
        $sql = "SELECT branch_code, branch_name FROM branches WHERE branch_code IN ({$branchList})";

        $rows = DB::connection(self::POS_DB_CONN)->select($sql);

        $names = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $names[(string) $r['branch_code']] = $r['branch_name'];
        }

        return $names;
    }

    // =========================================================================
    //  COMPARE — build matched / mismatched / missing buckets
    // =========================================================================

    private function buildComparison(array $posRows, array $erpRows, array $branchNames): array
    {
        $matched    = [];
        $mismatched = [];
        $missingInErp = []; // present in POS, not pushed to ERP
        $missingInPos = []; // present in ERP, not found in POS (edge case)

        foreach ($posRows as $key => $pos) {
            if (! isset($erpRows[$key])) {
                $pos['branch_name'] = $branchNames[(string) $pos['branch_code']] ?? '';
                $missingInErp[] = $pos;
                continue;
            }

            $erp = $erpRows[$key];

            $qtyDiff    = round($pos['qty'] - $erp['qty'], 2);
            $amountDiff = round($pos['amount'] - $erp['amount'], 2);

            $row = [
                'branch_code'    => $pos['branch_code'],
                'branch_name'    => $branchNames[(string) $pos['branch_code']] ?? '',
                'invoice_no'     => $pos['invoice_no'],
                'erp_invoice_no' => $erp['new_vouch_num'],
                'pos_qty'        => $pos['qty'],
                'erp_qty'        => $erp['qty'],
                'qty_diff'       => $qtyDiff,
                'pos_amount'     => $pos['amount'],
                'erp_amount'     => $erp['amount'],
                'amount_diff'    => $amountDiff,
            ];

            if ($qtyDiff == 0.0 && $amountDiff == 0.0) {
                $matched[] = $row;
            } else {
                $row['status'] = $qtyDiff != 0.0 && $amountDiff != 0.0
                    ? 'QTY_AND_AMOUNT_MISMATCH'
                    : ($qtyDiff != 0.0 ? 'QTY_MISMATCH' : 'AMOUNT_MISMATCH');
                $mismatched[] = $row;
            }

            unset($erpRows[$key]); // remaining erpRows = missing in POS
        }

        foreach ($erpRows as $erp) {
            $erp['branch_name'] = $branchNames[(string) $erp['branch_code']] ?? '';
            $missingInPos[] = $erp;
        }

        return [
            'summary' => [
                'matched'        => count($matched),
                'mismatched'     => count($mismatched),
                'missing_in_erp' => count($missingInErp),
                'missing_in_pos' => count($missingInPos),
            ],
            'matched'         => $matched,
            'mismatched'      => $mismatched,
            'missing_in_erp'  => $missingInErp,
            'missing_in_pos'  => $missingInPos,
        ];
    }

    // =========================================================================
    //  DUPLICATES IN ERP — one POS bill (Remarks2) that has more than one live ERP voucher
    //  Looked for among the ERP vouchers dated inside the selected dates. Deleted vouchers are already
    //  excluded by the ERP query (HD.Deleted = 0), so only live duplicates are counted.
    // =========================================================================

    private function addErpDuplicates(array $result, array $erpRaw, array $posRows, array $branchNames): array
    {
        $dup = $this->findErpDuplicates($erpRaw, $posRows, $branchNames);

        $result['summary']['duplicate_in_erp']        = $dup['bills'];           // POS bills that exist more than once in the ERP
        $result['summary']['duplicate_in_erp_extra']  = $dup['extra_vouchers'];  // the surplus ERP vouchers
        $result['summary']['duplicate_in_erp_amount'] = $dup['extra_amount'];    // value of those surplus vouchers
        $result['duplicate_in_erp']                   = $dup['rows'];

        return $result;
    }

    private function findErpDuplicates(array $erpRaw, array $posRows, array $branchNames): array
    {
        // 1) one entry per ERP voucher (a voucher can carry a Sale line and an SR line)
        $vouchers = [];
        foreach ($erpRaw as $r) {
            $ref = trim((string) ($r['Remarks2'] ?? ''));
            if ($ref === '') {
                continue;   // no POS invoice number written in the ERP: not a POS bill
            }

            $vKey = trim((string) $r['Branch_Code']) . '|' . trim((string) $r['Vouch_Code']);
            if (! isset($vouchers[$vKey])) {
                $vouchers[$vKey] = [
                    'branch_code'   => $r['Branch_Code'],
                    'invoice_no'    => $ref,
                    'vouch_code'    => $r['Vouch_Code'],
                    'new_vouch_num' => $r['New_Vouch_num'] ?? null,
                    'qty'           => 0.0,
                    'amount'        => 0.0,
                    'sale_or_sr'    => [],
                ];
            }
            $vouchers[$vKey]['qty']    += (float) ($r['Tot_Qty'] ?? 0);
            $vouchers[$vKey]['amount'] += (float) ($r['Net_Amt'] ?? 0);
            $vouchers[$vKey]['sale_or_sr'][(string) ($r['Sale_Or_Sr'] ?? '')] = true;
        }

        // 2) group the vouchers by POS bill: same branch + same POS invoice number (case and spaces ignored)
        $groups = [];
        foreach ($vouchers as $v) {
            $groups[trim((string) $v['branch_code']) . '|' . strtoupper($v['invoice_no'])][] = $v;
        }

        $rows = [];
        $bills = 0;
        $extraVouchers = 0;
        $extraAmount = 0.0;

        foreach ($groups as $list) {
            if (count($list) < 2) {
                continue;
            }

            usort($list, fn ($a, $b) => strnatcmp((string) $a['vouch_code'], (string) $b['vouch_code']));

            // the voucher the POS bill points to (sl_head.erp_invoice_no) is the right one, the others are surplus
            $linked = [];
            foreach ($list as $i => $v) {
                if (isset($posRows[$this->matchKey($v['branch_code'], $v['new_vouch_num'])])) {
                    $linked[] = $i;
                }
            }
            $keep = $linked ?: [0];   // nothing is linked to the POS: the earliest voucher is the original

            $bills++;
            foreach ($list as $i => $v) {
                $isKept = in_array($i, $keep, true);
                if (! $isKept) {
                    $extraVouchers++;
                    $extraAmount += $v['amount'];
                }

                $rows[] = [
                    'branch_code'   => $v['branch_code'],
                    'branch_name'   => $branchNames[(string) $v['branch_code']] ?? '',
                    'invoice_no'    => $v['invoice_no'],       // POS invoice no. (ERP Remarks2)
                    'new_vouch_num' => $v['new_vouch_num'],    // ERP invoice no.
                    'vouch_code'    => $v['vouch_code'],
                    'times'         => count($list),           // how many ERP vouchers this POS bill has
                    'qty'           => round($v['qty'], 2),
                    'amount'        => round($v['amount'], 2),
                    'sale_or_sr'    => implode('/', array_keys($v['sale_or_sr'])),
                    'entry'         => $linked ? ($isKept ? 'Linked to POS' : 'Extra') : ($isKept ? 'Original' : 'Extra'),
                ];
            }
        }

        usort($rows, function ($a, $b) {
            return [(string) $a['branch_code'], strtoupper($a['invoice_no'])] <=> [(string) $b['branch_code'], strtoupper($b['invoice_no'])]
                ?: strnatcmp((string) $a['vouch_code'], (string) $b['vouch_code']);
        });

        return [
            'bills'          => $bills,
            'extra_vouchers' => $extraVouchers,
            'extra_amount'   => round($extraAmount, 2),
            'rows'           => $rows,
        ];
    }

    // =========================================================================
    //  HELPERS
    // =========================================================================

    private function matchKey($branchCode, $invoiceNo): string
    {
        return trim((string) $branchCode) . '|' . trim((string) $invoiceNo);
    }

    private function intList(string $value): string
    {
        $parts = array_filter(array_map('trim', explode(',', $value)), 'is_numeric');

        return $parts ? implode(',', $parts) : '0';
    }

    private function currentFy(): string
    {
        $now = now();
        $year = $now->month >= 4 ? $now->year : $now->year - 1;
        return "{$year}" . ($year + 1);
    }
}