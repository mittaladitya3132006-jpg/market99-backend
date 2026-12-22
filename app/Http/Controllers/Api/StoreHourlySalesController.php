<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ResolvesStoreReportContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StoreHourlySalesController extends Controller
{
    use ResolvesStoreReportContext;

    /**
     * GET /api/store-hourly-sales?from_date=&to_date=&branch_code=  (defaults to today)
     */
    public function hourly(Request $request)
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
            $toDate   = $request->input('to_date', $fromDate);
            $fromDateTime = Carbon::parse($fromDate)->startOfDay()->format('Y-m-d H:i:s');
            $toDateTime   = Carbon::parse($toDate)->endOfDay()->format('Y-m-d H:i:s');
            $branchCodes  = $this->parseBranchCodes($request);

            $salesQuery = DB::table("$head as h")
                ->leftJoin('branches as b', 'b.branch_code', '=', 'h.branch_code')
                ->whereBetween('h.created_at', [$fromDateTime, $toDateTime])
                ->whereIn('h.doc_type', [1, 2]);
            $this->applyBranchFilter($salesQuery, $branchCodes);

            $sales = $salesQuery->selectRaw("
                    h.branch_code, MAX(b.branch_name) as branch_name,
                    DATEPART(HOUR, h.created_at) as sale_hour,
                    COUNT(DISTINCT h.invoice_no) as bill_count,
                    COALESCE(SUM(h.total_amount), 0) as sales_amount
                ")
                ->groupBy('h.branch_code', DB::raw('DATEPART(HOUR, h.created_at)'))
                ->get();

            $returnsQuery = DB::table("$head as h")
                ->whereBetween('h.created_at', [$fromDateTime, $toDateTime])
                ->where('h.doc_type', 3);
            $this->applyBranchFilter($returnsQuery, $branchCodes);

            $returns = $returnsQuery->selectRaw("
                    h.branch_code, DATEPART(HOUR, h.created_at) as sale_hour,
                    COALESCE(SUM(h.total_amount), 0) as return_amount
                ")
                ->groupBy('h.branch_code', DB::raw('DATEPART(HOUR, h.created_at)'))
                ->get()
                ->keyBy(fn ($r) => $r->branch_code . '|' . $r->sale_hour);

            $result = $sales->map(function ($row) use ($returns) {
                $return = $returns->get($row->branch_code . '|' . $row->sale_hour);
                $returnAmount = (float) ($return->return_amount ?? 0);
                $salesAmount = (float) $row->sales_amount;

                return [
                    'branch_code'   => $row->branch_code,
                    'branch_name'   => $row->branch_name ?? "Branch {$row->branch_code}",
                    'hour'          => (int) $row->sale_hour,
                    'hour_label'    => sprintf('%02d:00-%02d:00', $row->sale_hour, ($row->sale_hour + 1) % 24),
                    'bill_count'    => (int) $row->bill_count,
                    'sales_amount'  => round($salesAmount, 2),
                    'return_amount' => round($returnAmount, 2),
                    'net_sales'     => round($salesAmount - $returnAmount, 2),
                ];
            })->sortBy([['branch_code', 'asc'], ['hour', 'asc']])->values();

            return response()->json([
                'status'  => true,
                'message' => 'Store-wise hourly sales fetched successfully',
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