<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ResolvesStoreReportContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StoreSubCategorySalesController extends Controller
{
    use ResolvesStoreReportContext;

    /**
     * GET /api/store-sub-category-sales?from_date=&to_date=&branch_code=
     * Category data comes from m99itemmaster (joined via item_code), not sl_transaction.group_name.
     */
    public function subCategory(Request $request)
    {
        try {
            [$ctx, $error] = $this->resolveReportContext($request);
            if ($error) return $error;
            extract($ctx);

            $request->validate([
                'from_date'   => ['nullable', 'date'],
                'to_date'     => ['nullable', 'date', 'after_or_equal:from_date'],
                'branch_code' => ['nullable', 'string', 'max:255'],
            ]);

            $fromDate = $request->input('from_date', Carbon::now()->toDateString());
            $toDate   = $request->input('to_date', Carbon::now()->toDateString());
            $fromDateTime = Carbon::parse($fromDate)->startOfDay()->format('Y-m-d H:i:s');
            $toDateTime   = Carbon::parse($toDate)->endOfDay()->format('Y-m-d H:i:s');
            $branchCodes  = $this->parseBranchCodes($request);

            $query = DB::table("$txn as t")
                ->join("$head as h", 'h.invoice_no', '=', 't.invoice_no')
                ->leftJoin('branches as b', 'b.branch_code', '=', 't.branch_code')
                ->leftJoin('m99itemmaster as im', 'im.itemCode', '=', 't.item_code')
                ->whereBetween('h.created_at', [$fromDateTime, $toDateTime])
                ->whereIn('h.doc_type', [1, 2]);
            $this->applyBranchFilter($query, $branchCodes, 't.branch_code');

            $result = $query->selectRaw("
                    t.branch_code, MAX(b.branch_name) as branch_name,
                    COALESCE(im.department, 'Uncategorized') as department,
                    COALESCE(im.category, 'Uncategorized') as category,
                    COALESCE(im.subCategory, 'Uncategorized') as sub_category,
                    COALESCE(SUM(t.qty), 0) as total_qty,
                    COALESCE(SUM(t.subtotal), 0) as sales_amount,
                    COALESCE(SUM(t.discount), 0) as discount
                ")
                ->groupBy('t.branch_code', 'im.department', 'im.category', 'im.subCategory')
                ->orderByRaw('t.branch_code, SUM(t.subtotal) DESC')
                ->get()
                ->map(fn ($row) => [
                    'branch_code'  => $row->branch_code,
                    'branch_name'  => $row->branch_name ?? "Branch {$row->branch_code}",
                    'department'   => $row->department,
                    'category'     => $row->category,
                    'sub_category' => $row->sub_category,
                    'total_qty'    => round((float) $row->total_qty, 2),
                    'sales_amount' => round((float) $row->sales_amount, 2),
                    'discount'     => round((float) $row->discount, 2),
                ]);

            return response()->json([
                'status'  => true,
                'message' => 'Store-wise sub category sales fetched successfully',
                'data'    => $result,
                'meta'    => [
                    'from_date' => $fromDate, 'to_date' => $toDate,
                    'financial_year' => $fy, 'branch_code' => $branchCodes,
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