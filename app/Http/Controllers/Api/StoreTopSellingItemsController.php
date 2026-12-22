<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ResolvesStoreReportContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StoreTopSellingItemsController extends Controller
{
    use ResolvesStoreReportContext;

    /**
     * GET /api/store-top-selling-items?from_date=&to_date=&branch_code=&limit=10&order_by=qty|amount
     * Uses ROW_NUMBER() window function to rank items per branch (MSSQL).
     */
    public function topItems(Request $request)
    {
        try {
            [$ctx, $error] = $this->resolveReportContext($request);
            if ($error) return $error;
            extract($ctx);

            $request->validate([
                'from_date'   => ['nullable', 'date'],
                'to_date'     => ['nullable', 'date', 'after_or_equal:from_date'],
                'branch_code' => ['nullable', 'string', 'max:255'],
                'limit'       => ['nullable', 'integer', 'min:1', 'max:100'],
                'order_by'    => ['nullable', 'in:qty,amount'],
            ]);

            $fromDate = $request->input('from_date', Carbon::now()->toDateString());
            $toDate   = $request->input('to_date', Carbon::now()->toDateString());
            $limit    = (int) $request->input('limit', 10);
            $orderBy  = $request->input('order_by', 'amount');
            $rankCol  = $orderBy === 'qty' ? 't.qty' : 't.subtotal'; // whitelisted, not user-raw

            $fromDateTime = Carbon::parse($fromDate)->startOfDay()->format('Y-m-d H:i:s');
            $toDateTime   = Carbon::parse($toDate)->endOfDay()->format('Y-m-d H:i:s');
            $branchCodes  = $this->parseBranchCodes($request);

            $branchFilterSql = '';
            $bindings = [$fromDateTime, $toDateTime];

            if (!empty($branchCodes)) {
                $placeholders = implode(',', array_fill(0, count($branchCodes), '?'));
                $branchFilterSql = "AND t.branch_code IN ($placeholders)";
                $bindings = array_merge($bindings, $branchCodes);
            }

            $bindings[] = $limit;

            $sql = "
                SELECT * FROM (
                    SELECT
                        t.branch_code,
                        MAX(b.branch_name) as branch_name,
                        t.item_code,
                        MAX(t.item_name) as item_name,
                        SUM(t.qty) as total_qty,
                        SUM(t.subtotal) as sales_amount,
                        ROW_NUMBER() OVER (
                            PARTITION BY t.branch_code
                            ORDER BY SUM($rankCol) DESC
                        ) as rnk
                    FROM $txn as t
                    JOIN $head as h ON h.invoice_no = t.invoice_no
                    LEFT JOIN branches as b ON b.branch_code = t.branch_code
                    WHERE h.created_at BETWEEN ? AND ?
                        AND h.doc_type IN (1, 2)
                        $branchFilterSql
                    GROUP BY t.branch_code, t.item_code
                ) ranked
                WHERE ranked.rnk <= ?
                ORDER BY ranked.branch_code, ranked.rnk
            ";

            $rows = DB::select($sql, $bindings);

            $result = collect($rows)->map(fn ($row) => [
                'branch_code'  => $row->branch_code,
                'branch_name'  => $row->branch_name ?? "Branch {$row->branch_code}",
                'rank'         => (int) $row->rnk,
                'item_code'    => $row->item_code,
                'item_name'    => $row->item_name,
                'total_qty'    => round((float) $row->total_qty, 2),
                'sales_amount' => round((float) $row->sales_amount, 2),
            ]);

            return response()->json([
                'status'  => true,
                'message' => 'Store-wise top selling items fetched successfully',
                'data'    => $result,
                'meta'    => [
                    'from_date' => $fromDate, 'to_date' => $toDate,
                    'financial_year' => $fy, 'branch_code' => $branchCodes,
                    'limit' => $limit, 'order_by' => $orderBy,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false, 'message' => 'Something went wrong',
                'error' => $e->getMessage(), 'line' => $e->getLine(), 'file' => $e->getFile(),
            ], 500);
        }
    }
}