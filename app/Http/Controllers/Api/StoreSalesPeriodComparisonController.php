<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ResolvesStoreReportContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StoreSalesPeriodComparisonController extends Controller
{
    use ResolvesStoreReportContext;

    /**
     * GET /api/store-sales-period-comparison?period=today_vs_yesterday|week_vs_week|month_vs_month|fy_vs_fy&branch_code=
     */
    public function compare(Request $request)
    {
        try {
            [$ctx, $error] = $this->resolveReportContext($request);
            if ($error) return $error;
            extract($ctx);

            $request->validate([
                'period'      => ['required', 'in:today_vs_yesterday,week_vs_week,month_vs_month,fy_vs_fy'],
                'branch_code' => ['nullable', 'string', 'max:255'],
            ]);

            $period = $request->input('period');
            $branchCodes = $this->parseBranchCodes($request);
            $now = Carbon::now();

            switch ($period) {
                case 'today_vs_yesterday':
                    $currentFrom = $now->copy()->startOfDay();
                    $currentTo   = $now->copy()->endOfDay();
                    $prevFrom    = $now->copy()->subDay()->startOfDay();
                    $prevTo      = $now->copy()->subDay()->endOfDay();
                    $currentHead = $head;
                    $prevHead    = $head;
                    break;

                case 'week_vs_week':
                    $currentFrom = $now->copy()->startOfWeek();
                    $currentTo   = $now->copy()->endOfDay();
                    $prevFrom    = $now->copy()->subWeek()->startOfWeek();
                    $prevTo      = $now->copy()->subWeek()->endOfWeek();
                    $currentHead = $head;
                    $prevHead    = $head;
                    break;

                case 'month_vs_month':
                    $currentFrom = $now->copy()->startOfMonth();
                    $currentTo   = $now->copy()->endOfDay();
                    $prevFrom    = $now->copy()->subMonthNoOverflow()->startOfMonth();
                    $prevTo      = $now->copy()->subMonthNoOverflow()->endOfMonth();
                    $currentHead = $head;
                    $prevHead    = $head;
                    break;

                case 'fy_vs_fy':
                default:
                    $currentFrom = $this->fyStartDate($fy);
                    $currentTo   = $now->copy()->endOfDay();
                    $prevFyCode  = $this->previousFyCode($fy);
                    $prevFrom    = $this->fyStartDate($prevFyCode);
                    $prevTo      = $this->fyStartDate($fy)->copy()->subSecond();
                    $currentHead = $head;
                    $prevHead    = "sl_head{$prevFyCode}";
                    break;
            }

            $current  = $this->netSalesByBranch($currentHead, $currentFrom, $currentTo, $branchCodes);
            $previous = $this->netSalesByBranch($prevHead, $prevFrom, $prevTo, $branchCodes);

            $allBranchCodes = $current->keys()->merge($previous->keys())->unique()->values();

            $result = $allBranchCodes->map(function ($code) use ($current, $previous) {
                $cur  = $current->get($code);
                $prev = $previous->get($code);
                $curNet  = (float) ($cur->net_sales ?? 0);
                $prevNet = (float) ($prev->net_sales ?? 0);

                $growth = $prevNet != 0
                    ? round((($curNet - $prevNet) / abs($prevNet)) * 100, 2)
                    : null;

                return [
                    'branch_code'        => $code,
                    'branch_name'        => $cur->branch_name ?? $prev->branch_name ?? "Branch {$code}",
                    'current_net_sales'  => round($curNet, 2),
                    'previous_net_sales' => round($prevNet, 2),
                    'growth_pct'         => $growth,
                ];
            })->sortByDesc('current_net_sales')->values();

            return response()->json([
                'status'  => true,
                'message' => 'Store-wise sales period comparison fetched successfully',
                'data'    => $result,
                'meta'    => [
                    'period'         => $period,
                    'current_range'  => [$currentFrom->toDateString(), $currentTo->toDateString()],
                    'previous_range' => [$prevFrom->toDateString(), $prevTo->toDateString()],
                    'financial_year' => $fy,
                    'branch_code'    => $branchCodes,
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

    private function netSalesByBranch(string $headTable, Carbon $from, Carbon $to, array $branchCodes)
    {
        $fromDateTime = $from->copy()->format('Y-m-d H:i:s');
        $toDateTime   = $to->copy()->format('Y-m-d H:i:s');

        $salesQuery = DB::table("$headTable as h")
            ->leftJoin('branches as b', 'b.branch_code', '=', 'h.branch_code')
            ->whereBetween('h.created_at', [$fromDateTime, $toDateTime])
            ->whereIn('h.doc_type', [1, 2]);
        $this->applyBranchFilter($salesQuery, $branchCodes);

        $sales = $salesQuery->selectRaw("
                h.branch_code, MAX(b.branch_name) as branch_name,
                COALESCE(SUM(h.total_amount), 0) as sales_amount
            ")
            ->groupBy('h.branch_code')
            ->get()
            ->keyBy('branch_code');

        $returnsQuery = DB::table("$headTable as h")
            ->whereBetween('h.created_at', [$fromDateTime, $toDateTime])
            ->where('h.doc_type', 3);
        $this->applyBranchFilter($returnsQuery, $branchCodes);

        $returns = $returnsQuery->selectRaw("
                h.branch_code, COALESCE(SUM(h.total_amount), 0) as return_amount
            ")
            ->groupBy('h.branch_code')
            ->get()
            ->keyBy('branch_code');

        return $sales->map(function ($row) use ($returns) {
            $returnAmount = (float) ($returns->get($row->branch_code)->return_amount ?? 0);
            $row->net_sales = (float) $row->sales_amount - $returnAmount;
            return $row;
        });
    }

    private function fyStartDate(string $fyCode): Carbon
    {
        return Carbon::create((int) substr($fyCode, 0, 4), 4, 1)->startOfDay();
    }

    private function previousFyCode(string $fyCode): string
    {
        $start = (int) substr($fyCode, 0, 4);
        $end   = (int) substr($fyCode, 4, 4);
        return ($start - 1) . ($end - 1);
    }
}