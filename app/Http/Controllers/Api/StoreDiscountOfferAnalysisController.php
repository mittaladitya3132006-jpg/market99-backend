<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ResolvesStoreReportContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StoreDiscountOfferAnalysisController extends Controller
{
    use ResolvesStoreReportContext;

    /**
     * GET /api/store-discount-offer-analysis?from_date=&to_date=&branch_code=
     */
    public function discountAnalysis(Request $request)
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
                ->whereBetween('h.created_at', [$fromDateTime, $toDateTime])
                ->whereIn('h.doc_type', [1, 2]);
            $this->applyBranchFilter($query, $branchCodes, 't.branch_code');

            $result = $query->selectRaw("
                    t.branch_code, MAX(b.branch_name) as branch_name,
                    COUNT(DISTINCT t.invoice_no) as bill_count,
                    COALESCE(SUM(t.subtotal), 0) as sales_amount,
                    COALESCE(SUM(t.discount), 0) as line_discount,
                    COALESCE(SUM(t.coupon_discount_amt), 0) as coupon_discount,
                    COALESCE(SUM(t.scheme_value), 0) as scheme_value,
                    COALESCE(SUM(CASE WHEN t.offer_type IS NOT NULL AND t.offer_type > 0 THEN t.qty ELSE 0 END), 0) as offer_qty
                ")
                ->groupBy('t.branch_code')
                ->orderBy('t.branch_code')
                ->get()
                ->map(function ($row) {
                    $totalDiscount = (float) $row->line_discount + (float) $row->coupon_discount + (float) $row->scheme_value;

                    return [
                        'branch_code'     => $row->branch_code,
                        'branch_name'     => $row->branch_name ?? "Branch {$row->branch_code}",
                        'bill_count'      => (int) $row->bill_count,
                        'sales_amount'    => round((float) $row->sales_amount, 2),
                        'line_discount'   => round((float) $row->line_discount, 2),
                        'coupon_discount' => round((float) $row->coupon_discount, 2),
                        'scheme_value'    => round((float) $row->scheme_value, 2),
                        'total_discount'  => round($totalDiscount, 2),
                        'offer_qty'       => round((float) $row->offer_qty, 2),
                        'discount_pct_of_sales' => $row->sales_amount > 0
                            ? round(($totalDiscount / (float) $row->sales_amount) * 100, 2)
                            : 0,
                    ];
                });

            return response()->json([
                'status'  => true,
                'message' => 'Store-wise discount / offer analysis fetched successfully',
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