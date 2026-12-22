<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class BranchSalesController extends Controller
{
    /**
     * Returns the FY-suffixed sl_head table names that cover a date range.
     * Indian FY: 1 Apr (year) to 31 Mar (year+1).
     * e.g. 2026-07-27 -> sl_head20262027
     *      range 2026-03-25 to 2026-04-05 -> [sl_head20252026, sl_head20262027]
     */
    private function slHeadTablesForRange(Carbon $from, Carbon $to): array
    {
        $tables = [];
        $cursor = $from->copy()->startOfMonth();

        while ($cursor->lte($to)) {
            $fyStart = $cursor->month >= 4 ? $cursor->year : $cursor->year - 1;
            $suffix = $fyStart . ($fyStart + 1);
            $tables[$suffix] = "sl_head{$suffix}";
            $cursor->addMonth();
        }

        return array_values($tables);
    }

    /**
     * Builds a UNION ALL query across the relevant FY tables, scoped by
     * date range and optional branch codes. Table names come only from
     * slHeadTablesForRange() (never from request input), so this is safe
     * from SQL injection despite the raw table interpolation.
     */
    private function unionQuery(array $tables, Carbon $from, Carbon $to, array $branchCodes = [])
    {
        $queries = [];

        foreach ($tables as $table) {
            $q = DB::table($table)
                ->select([
                    'branch_code',
                    'hour_range',
                    DB::raw('CAST(created_at AS DATE) as bill_date'),
                    'total_amount',
                ])
                ->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()]);
            // doc_type filter intentionally omitted for now - see note below

            if (!empty($branchCodes)) {
                $q->whereIn('branch_code', $branchCodes);
            }
            // doc_type is bigint-coded (default 1). Filter re-added once
            // the code mapping (sale vs SR vs CN etc) is confirmed.
            // ->where('doc_type', 1)

            $queries[] = $q;
        }

        $first = array_shift($queries);
        foreach ($queries as $q) {
            $first->unionAll($q);
        }

        return $first;
    }

    /**
     * GET /api/branch-sales/summary?from=2026-07-21&to=2026-07-27&branch_codes[]=BOM01&branch_codes[]=BOM02
     * Returns total sales + bill count per branch for the date range.
     */
    public function summary(Request $request)
    {
        $from = Carbon::parse($request->input('from'));
        $to = Carbon::parse($request->input('to'));
        $branchCodes = (array) $request->input('branch_codes', []);

        $tables = $this->slHeadTablesForRange($from, $to);
        $union = $this->unionQuery($tables, $from, $to, $branchCodes);

        $rows = DB::query()
            ->fromSub($union, 'x')
            ->select('branch_code')
            ->selectRaw('SUM(total_amount) as total_sales')
            ->selectRaw('COUNT(*) as bill_count')
            ->groupBy('branch_code')
            ->orderByDesc('total_sales')
            ->get();

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'branches' => $rows,
        ]);
    }

    /**
     * GET /api/branch-sales/hourly?branch_code=BOM01&from=2026-07-27&to=2026-07-27
     * Returns hour_range-wise totals for one branch, only for hour_range
     * values that actually occur in the data (no fixed 9-9 assumption).
     * If from != to (multi-day), totals are summed per hour_range across
     * the days.
     */
    public function hourly(Request $request)
    {
        $request->validate([
            'branch_code' => 'required|string',
        ]);

        $branchCode = $request->input('branch_code');
        $from = Carbon::parse($request->input('from'));
        $to = Carbon::parse($request->input('to', $request->input('from')));

        $tables = $this->slHeadTablesForRange($from, $to);
        $union = $this->unionQuery($tables, $from, $to, [$branchCode]);

        $rows = DB::query()
            ->fromSub($union, 'x')
            ->select('hour_range')
            ->selectRaw('SUM(total_amount) as total_sales')
            ->selectRaw('COUNT(*) as bill_count')
            ->groupBy('hour_range')
            // hour_range is like "16-17" - sort numerically on the part before the hyphen
            ->orderByRaw("CAST(LEFT(hour_range, CHARINDEX('-', hour_range) - 1) AS INT)")
            ->get();

        return response()->json([
            'branch_code' => $branchCode,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'hours' => $rows,
        ]);
    }
}