<?php

namespace App\Http\Controllers\Api;


use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StoreSalesRankingController extends Controller
{
    /**
     * Store-wise Sales Ranking
     *
     * Sales:
     *   doc_type = 1  -> Sale
     *   doc_type = 2  -> B2B
     *
     * Return:
     *   doc_type = 3  -> Sale Return
     *
     * Ranking:
     *   Net Sales DESC
     *
     * Example:
     * GET /api/store-sales-ranking
     * GET /api/store-sales-ranking?from_date=2026-09-01&to_date=2026-09-16
     * GET /api/store-sales-ranking?from_date=2026-09-01&to_date=2026-09-16&branch_code=5080
     * GET /api/store-sales-ranking?from_date=2026-09-01&to_date=2026-09-16&branch_code=5080,5081,5090
     */
    public function ranking(Request $request)
    {
        try {

            /*
            |--------------------------------------------------------------------------
            | 1. Authentication
            |--------------------------------------------------------------------------
            */

            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthorized access'
                ], 401);
            }

            /*
            |--------------------------------------------------------------------------
            | 2. Role Check (Admin bypasses POS session requirement)
            |--------------------------------------------------------------------------
            */

            $isAdmin = DB::table('roles')
                ->where('id', $user->role_id)
                ->where('name', 'Super Admin')
                ->exists();

            /*
            |--------------------------------------------------------------------------
            | 3. Resolve Financial Year (POS session OR Admin fallback)
            |--------------------------------------------------------------------------
            */

            $session = DB::table('pos_user_sessions')
                ->where('user_id', $user->id)
                ->where('active', 1)
                ->first();

            if ($session) {
                $fy = $session->fy_code;
            } elseif ($isAdmin) {
                $fy = $this->currentFyCode();
            } else {
                return response()->json([
                    'status'  => false,
                    'message' => 'Session expired. Please login again.'
                ], 401);
            }

            $headTable = "sl_head{$fy}";
            $mpmTable  = "sl_mpm{$fy}";

            /*
            |--------------------------------------------------------------------------
            | 4. Date Filters
            |--------------------------------------------------------------------------
            */

            $fromDate = $request->input(
                'from_date',
                Carbon::now()->toDateString()
            );

            $toDate = $request->input(
                'to_date',
                Carbon::now()->toDateString()
            );

            /*
            |--------------------------------------------------------------------------
            | 5. Validate Dates
            |--------------------------------------------------------------------------
            */

            $request->validate([
                'from_date' => ['nullable', 'date'],
                'to_date'   => ['nullable', 'date', 'after_or_equal:from_date'],
                'branch_code' => ['nullable', 'string', 'max:255'],
            ]);

            $fromDateTime = Carbon::parse($fromDate)
                ->startOfDay()
                ->format('Y-m-d H:i:s');

            $toDateTime = Carbon::parse($toDate)
                ->endOfDay()
                ->format('Y-m-d H:i:s');

            /*
            |--------------------------------------------------------------------------
            | 6. Branch Filter (supports single or multiple, comma-separated)
            |--------------------------------------------------------------------------
            |
            | If branch_code is supplied:
            |   ?branch_code=5080            -> single store
            |   ?branch_code=5080,5081,5090  -> multiple stores
            |
            | If branch_code is not supplied:
            |   All stores will be returned.
            |
            */

            $branchCodeParam = $request->input('branch_code');

            $branchCodes = ($branchCodeParam !== null && $branchCodeParam !== '')
                ? array_values(array_filter(array_map('trim', explode(',', $branchCodeParam))))
                : [];

            /*
            |--------------------------------------------------------------------------
            | 7. Sales Query
            |--------------------------------------------------------------------------
            |
            | doc_type:
            |   1 = Sale
            |   2 = B2B
            |
            */

            $salesQuery = DB::table("$headTable as h")
                ->leftJoin('branches as b', 'b.branch_code', '=', 'h.branch_code')
                ->whereBetween('h.created_at', [
                    $fromDateTime,
                    $toDateTime
                ])
                ->whereIn('h.doc_type', [1, 2]);

            if (!empty($branchCodes)) {
                $salesQuery->whereIn('h.branch_code', $branchCodes);
            }

            $sales = $salesQuery
                ->selectRaw("
                    h.branch_code,

                    MAX(b.branch_name) as branch_name,

                    COUNT(DISTINCT h.invoice_no) as bill_count,

                    COALESCE(SUM(h.total_qty), 0) as total_qty,

                    COALESCE(SUM(h.total_amount), 0) as total_amount,

                    COALESCE(SUM(h.total_discount), 0) as total_discount,

                    COALESCE(SUM(h.total_tax), 0) as total_tax,

                    COALESCE(SUM(h.taxable_amount), 0) as taxable_amount,

                    COALESCE(SUM(h.tax_amount), 0) as tax_amount,

                    COALESCE(SUM(h.total_sgst), 0) as total_sgst,

                    COALESCE(SUM(h.total_cgst), 0) as total_cgst,

                    COALESCE(SUM(h.total_igst), 0) as total_igst
                ")
                ->groupBy('h.branch_code')
                ->get();

            /*
            |--------------------------------------------------------------------------
            | 8. Return Query
            |--------------------------------------------------------------------------
            |
            | doc_type:
            |   3 = Sale Return
            |
            */

            $returnsQuery = DB::table("$headTable as h")
                ->whereBetween('h.created_at', [
                    $fromDateTime,
                    $toDateTime
                ])
                ->where('h.doc_type', 3);

            if (!empty($branchCodes)) {
                $returnsQuery->whereIn('h.branch_code', $branchCodes);
            }

            $returns = $returnsQuery
                ->selectRaw("
                    h.branch_code,

                    COUNT(DISTINCT h.invoice_no) as return_bill_count,

                    COALESCE(SUM(h.total_qty), 0) as return_qty,

                    COALESCE(SUM(h.total_amount), 0) as return_amount,

                    COALESCE(SUM(h.total_discount), 0) as return_discount,

                    COALESCE(SUM(h.total_tax), 0) as return_tax
                ")
                ->groupBy('h.branch_code')
                ->get()
                ->keyBy('branch_code');

            /*
            |--------------------------------------------------------------------------
            | 9. Format Store-wise Ranking
            |--------------------------------------------------------------------------
            */

            $result = $sales->map(function ($row) use ($returns) {

                $return = $returns->get($row->branch_code);

                $saleAmount = (float) ($row->total_amount ?? 0);
                $returnAmount = (float) ($return->return_amount ?? 0);

                $netSales = $saleAmount - $returnAmount;

                $billCount = (int) ($row->bill_count ?? 0);

                $avgBillValue = $billCount > 0
                    ? $netSales / $billCount
                    : 0;

                return [
                    'branch_code' => $row->branch_code,

                    'branch_name' => $row->branch_name
                        ?? "Branch {$row->branch_code}",

                    'bill_count' => $billCount,

                    'total_qty' => (float) ($row->total_qty ?? 0),

                    'sales_amount' => round($saleAmount, 2),

                    'discount' => round(
                        (float) ($row->total_discount ?? 0),
                        2
                    ),

                    'tax' => round(
                        (float) ($row->total_tax ?? 0),
                        2
                    ),

                    'taxable_amount' => round(
                        (float) ($row->taxable_amount ?? 0),
                        2
                    ),

                    'tax_amount' => round(
                        (float) ($row->tax_amount ?? 0),
                        2
                    ),

                    'sgst' => round(
                        (float) ($row->total_sgst ?? 0),
                        2
                    ),

                    'cgst' => round(
                        (float) ($row->total_cgst ?? 0),
                        2
                    ),

                    'igst' => round(
                        (float) ($row->total_igst ?? 0),
                        2
                    ),

                    'return_bill_count' => (int) (
                        $return->return_bill_count ?? 0
                    ),

                    'return_qty' => (float) (
                        $return->return_qty ?? 0
                    ),

                    'return_amount' => round(
                        $returnAmount,
                        2
                    ),

                    'return_discount' => round(
                        (float) ($return->return_discount ?? 0),
                        2
                    ),

                    'return_tax' => round(
                        (float) ($return->return_tax ?? 0),
                        2
                    ),

                    'net_sales' => round(
                        $netSales,
                        2
                    ),

                    'avg_bill_value' => round(
                        $avgBillValue,
                        2
                    ),
                ];
            });

            /*
            |--------------------------------------------------------------------------
            | 10. Sort By Net Sales
            |--------------------------------------------------------------------------
            */

            $result = $result
                ->sortByDesc('net_sales')
                ->values();

            /*
            |--------------------------------------------------------------------------
            | 11. Add Rank
            |--------------------------------------------------------------------------
            */

            $result = $result->map(function ($row, $index) {

                $row['rank'] = $index + 1;

                return $row;
            });

            /*
            |--------------------------------------------------------------------------
            | 12. Overall Totals
            |--------------------------------------------------------------------------
            */

            $totals = [
                'total_stores' => $result->count(),

                'total_bills' => (int) $result->sum('bill_count'),

                'total_qty' => round(
                    (float) $result->sum('total_qty'),
                    2
                ),

                'sales_amount' => round(
                    (float) $result->sum('sales_amount'),
                    2
                ),

                'total_discount' => round(
                    (float) $result->sum('discount'),
                    2
                ),

                'total_tax' => round(
                    (float) $result->sum('tax'),
                    2
                ),

                'taxable_amount' => round(
                    (float) $result->sum('taxable_amount'),
                    2
                ),

                'return_bills' => (int) $result->sum(
                    'return_bill_count'
                ),

                'return_qty' => round(
                    (float) $result->sum('return_qty'),
                    2
                ),

                'return_amount' => round(
                    (float) $result->sum('return_amount'),
                    2
                ),

                'net_sales' => round(
                    (float) $result->sum('net_sales'),
                    2
                ),
            ];

            /*
            |--------------------------------------------------------------------------
            | 13. Response
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'status'  => true,
                'message' => 'Store-wise sales ranking fetched successfully',

                'data' => $result,

                'totals' => $totals,

                'meta' => [
                    'from_date' => $fromDate,
                    'to_date' => $toDate,
                    'financial_year' => $fy,
                    'branch_code' => $branchCodes,
                    'ranking_by' => 'net_sales',
                ],
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            throw $e;

        } catch (\Throwable $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile(),
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Current Financial Year (April–March)
    |--------------------------------------------------------------------------
    */
    private function currentFyCode(): string
    {
        $now = Carbon::now();

        if ($now->month >= 4) {
            $start = $now->year;
            $end   = $now->year + 1;
        } else {
            $start = $now->year - 1;
            $end   = $now->year;
        }

        return "{$start}{$end}";
    }
}