<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DiscountCouponController extends Controller
{
    public function store(Request $request)
    {
        $request->validate([
            'couponGroup'  => 'required',
            'prefix'       => 'required',
            'couponFrom'   => 'required|integer',
            'couponCount'  => 'required|integer|min:1',
            'startDate'    => 'required',
            'expiryDate'   => 'required',
        ]);

        DB::beginTransaction();

        try {
            $userId   = $request->user()->id;
            $masterId = DB::table('coupon_master')->insertGetId([
                'branch_code'              => $request->branchCode,
                'redeemable_on_all_stores' => $request->redeemableOnAllStores ? 1 : 0,
                'coupon_group'             => $request->couponGroup,
                'prefix'                   => $request->prefix,
                'coupon_from'              => $request->couponFrom,
                'coupon_count'             => $request->couponCount,
                'min_amount'               => $request->minAmount ?? 0,
                'scheme_amount'            => $request->schemeAmount ?? 0,
                'start_date'               => $request->startDate,
                'expiry_date'              => $request->expiryDate,
                'created_by'               => $userId,
                'created_at'               => now(),
                'updated_at'               => now(),
            ]);

            $coupons = [];
            for ($i = 0; $i < $request->couponCount; $i++) {
                $serial    = $request->couponFrom + $i;
                $coupons[] = [
                    'coupon_master_id' => $masterId,
                    'coupon_serial'    => $serial,
                    'coupon_no'        => $request->prefix . $serial,
                    'status'           => 'unused',
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ];
            }

            DB::table('coupon_details')->insert($coupons);
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => count($coupons) . ' coupons generated successfully'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function checkRange(Request $request)
    {
        $start = (int) $request->couponFrom;
        $end   = $start + ((int) $request->couponCount - 1);

        $conflicts = DB::table('coupon_details as cd')
            ->join('coupon_master as cm', 'cm.id', '=', 'cd.coupon_master_id')
            ->leftJoin('branches as b', 'b.branch_code', '=', 'cm.branch_code')
            ->where('cm.prefix', $request->prefix)
            ->whereBetween('cd.coupon_serial', [$start, $end])
            ->select(
                'cd.coupon_serial', 'cd.coupon_no',
                'cm.id as batch_id', 'cm.branch_code',
                'b.branch_name', 'cm.coupon_group',
                'cm.start_date', 'cm.expiry_date'
            )
            ->orderBy('cd.coupon_serial')
            ->get();

        if ($conflicts->count() > 0) {
            return response()->json([
                'exists'         => true,
                'requested_from' => $start,
                'requested_to'   => $end,
                'conflict_from'  => $conflicts->min('coupon_serial'),
                'conflict_to'    => $conflicts->max('coupon_serial'),
                'batch_id'       => $conflicts->first()->batch_id,
                'branch_code'    => $conflicts->first()->branch_code,
                'branch_name'    => $conflicts->first()->branch_name,
                'coupon_group'   => $conflicts->first()->coupon_group,
                'expiry_date'    => $conflicts->first()->expiry_date,
                'conflicts'      => $conflicts
            ]);
        }

        return response()->json(['exists' => false]);
    }

    public function validate(Request $request)
    {
        $request->validate([
            'coupon_no'  => 'required|string',
            'cart_total' => 'required|numeric|min:0',
        ]);

        $couponNo   = strtoupper(trim($request->coupon_no));
        $cartTotal  = (float) $request->cart_total;
        $branchCode = $request->branch_code;

        $row = DB::table('coupon_details as cd')
            ->join('coupon_master as cm', 'cm.id', '=', 'cd.coupon_master_id')
            ->leftJoin('branches as b', 'b.branch_code', '=', 'cm.branch_code')
            ->where('cd.coupon_no', $couponNo)
            ->select(
                'cd.id as detail_id', 'cd.coupon_no', 'cd.status',
                'cd.used_bill_no', 'cd.used_at',
                'cm.id as master_id', 'cm.branch_code', 'b.branch_name',
                'cm.redeemable_on_all_stores', 'cm.coupon_group',
                'cm.min_amount', 'cm.scheme_amount',
                'cm.start_date', 'cm.expiry_date'
            )
            ->first();

        if (!$row) {
            return response()->json(['valid' => false, 'message' => 'Coupon not found'], 404);
        }

        if ($row->status === 'used') {
            return response()->json(['valid' => false, 'message' => "Coupon already used on bill #{$row->used_bill_no}"]);
        }

        $today = now()->startOfDay();

        if ($today->lt(Carbon::parse($row->start_date)->startOfDay())) {
            return response()->json(['valid' => false, 'message' => 'Coupon is not yet active. Valid from ' . Carbon::parse($row->start_date)->format('d M Y')]);
        }

        if ($today->gt(Carbon::parse($row->expiry_date)->startOfDay())) {
            return response()->json(['valid' => false, 'message' => 'Coupon expired on ' . Carbon::parse($row->expiry_date)->format('d M Y')]);
        }

        if (!$row->redeemable_on_all_stores && $branchCode) {
            if ((string) $row->branch_code !== (string) $branchCode) {
                return response()->json(['valid' => false, 'message' => "Coupon is valid only at branch: {$row->branch_name} ({$row->branch_code})"]);
            }
        }

        if ($cartTotal < (float) $row->min_amount) {
            return response()->json(['valid' => false, 'message' => 'Minimum cart amount ₹' . number_format($row->min_amount, 2) . ' required. Current: ₹' . number_format($cartTotal, 2)]);
        }

        return response()->json([
            'valid'  => true,
            'coupon' => [
                'detail_id'                => $row->detail_id,
                'coupon_no'                => $row->coupon_no,
                'master_id'                => $row->master_id,
                'branch_code'              => $row->branch_code,
                'branch_name'              => $row->branch_name,
                'redeemable_on_all_stores' => (bool) $row->redeemable_on_all_stores,
                'coupon_group'             => $row->coupon_group,
                'min_amount'               => (float) $row->min_amount,
                'scheme_amount'            => (float) $row->scheme_amount,
                'start_date'               => $row->start_date,
                'expiry_date'              => $row->expiry_date,
            ]
        ]);
    }

    public function redeem(Request $request)
    {
        $request->validate([
            'coupon_no' => 'required|string',
            'bill_no'   => 'required|string',
        ]);

        $couponNo = strtoupper(trim($request->coupon_no));
        $billNo   = trim($request->bill_no);

        $detail = DB::table('coupon_details')->where('coupon_no', $couponNo)->first();

        if (!$detail) {
            return response()->json(['success' => false, 'message' => 'Coupon not found'], 404);
        }

        if ($detail->status === 'used') {
            return response()->json(['success' => false, 'message' => "Coupon already redeemed on bill #{$detail->used_bill_no}"]);
        }

        DB::table('coupon_details')->where('id', $detail->id)->update([
            'status'       => 'used',
            'used_bill_no' => $billNo,
            'used_at'      => now(),
            'updated_at'   => now(),
        ]);

        return response()->json(['success' => true,'message' => 'Coupon redeemed successfully']);
    }

    public function getNextNumber(Request $request)
    {
        $request->validate(['prefix' => 'required|string']);

        $maxSerial  = DB::table('coupon_details as cd')
            ->join('coupon_master as cm', 'cm.id', '=', 'cd.coupon_master_id')
            ->where('cm.prefix', $request->prefix)
            ->max('cd.coupon_serial');

        return response()->json([
            'success'     => true,
            'next_number' => $maxSerial ? $maxSerial + 1 : 1
        ]);
    }

    /**
     * GET /discount-coupon/report/filter-options
     */
    public function filterOptions()
    {
        try {
            $groups   = DB::table('coupon_master')->distinct()->orderBy('coupon_group')->pluck('coupon_group')->filter()->values();
            $prefixes = DB::table('coupon_master')->distinct()->orderBy('prefix')->pluck('prefix')->filter()->values();
            $branches = DB::table('branches')->select('branch_code', 'branch_name')->orderBy('branch_name')->get();

            return response()->json([
                'success' => true,
                'filters' => compact('groups', 'prefixes', 'branches')
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /discount-coupon/report
     */
    public function report(Request $request)
    {
        try {
            $query = DB::table('coupon_details as cd')
                ->join('coupon_master as cm', 'cm.id', '=', 'cd.coupon_master_id')
                ->leftJoin('branches as b', 'b.branch_code', '=', 'cm.branch_code')
                ->leftJoin('users as u', 'u.id', '=', 'cm.created_by')
                ->select(
                    'cd.id', 'cd.coupon_serial', 'cd.coupon_no', 'cd.status',
                    'cd.used_bill_no', 'cd.used_at', 'cd.created_at as coupon_created_at',
                    'cm.id as master_id', 'cm.branch_code', 'cm.redeemable_on_all_stores',
                    'cm.coupon_group', 'cm.prefix', 'cm.coupon_from', 'cm.coupon_count',
                    'cm.min_amount', 'cm.scheme_amount', 'cm.start_date', 'cm.expiry_date',
                    'cm.created_at as batch_created_at',
                    'u.name as created_by_name',
                    'b.branch_name'
                );

            if ($request->filled('branch_codes')) {
                $query->whereIn('cm.branch_code', explode(',', $request->branch_codes));
            }

            if ($request->filled('coupon_groups')) {
                $query->whereIn('cm.coupon_group', explode(',', $request->coupon_groups));
            }

            if ($request->filled('prefixes')) {
                $query->whereIn('cm.prefix', explode(',', $request->prefixes));
            }

            if ($request->filled('status')) {
                $query->where('cd.status', $request->status);
            }

            if ($request->filled('used_from')) {
                $query->whereDate('cd.used_at', '>=', $request->used_from);
            }

            if ($request->filled('used_to')) {
                $query->whereDate('cd.used_at', '<=', $request->used_to);
            }
            if ($request->filled('coupon_from')) {
                $query->where('cd.coupon_serial', '>=', $request->coupon_from);
            }

            if ($request->filled('coupon_to')) {
                $query->where('cd.coupon_serial', '<=', $request->coupon_to);
            }
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('cd.coupon_no', 'like', "%{$search}%")
                      ->orWhere('cd.used_bill_no', 'like', "%{$search}%");
                });
            }

            $perPage = $request->get('per_page', 10);
            $reports = $query->orderBy('cd.id', 'desc')->paginate($perPage);

            $summary = [
                'total_coupons'        => DB::table('coupon_details')->count(),
                'total_used'           => DB::table('coupon_details')->where('status', 'used')->count(),
                'total_unused'         => DB::table('coupon_details')->where('status', 'unused')->count(),
                'total_batches'        => DB::table('coupon_master')->count(),
                'total_discount_given' => DB::table('coupon_details')
                    ->join('coupon_master', 'coupon_master.id', '=', 'coupon_details.coupon_master_id')
                    ->where('coupon_details.status', 'used')
                    ->sum('coupon_master.scheme_amount') ?? 0,
            ];

            return response()->json([
                'success' => true,
                'data'    => $reports,
                'summary' => $summary,
            ]);

        } catch (\Exception $e) {
            \Log::error('Coupon Report Error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to fetch report: ' . $e->getMessage()], 500);
        }
    }

    /**
     * GET /discount-coupon/export
     */
    public function exportReport(Request $request)
    {
        try {
            $query = DB::table('coupon_details as cd')
                ->join('coupon_master as cm', 'cm.id', '=', 'cd.coupon_master_id')
                ->leftJoin('branches as b', 'b.branch_code', '=', 'cm.branch_code')
                ->select(
                    'cd.coupon_no', 'cd.coupon_serial', 'cd.status',
                    'cd.used_bill_no', 'cd.used_at',
                    'cm.branch_code', 'b.branch_name', 'cm.redeemable_on_all_stores',
                    'cm.coupon_group', 'cm.prefix', 'cm.min_amount', 'cm.scheme_amount',
                    'cm.start_date', 'cm.expiry_date', 'cm.created_at as batch_created_at'
                );

            if ($request->filled('branch_codes')) {
                $query->whereIn('cm.branch_code', explode(',', $request->branch_codes));
            }
            if ($request->filled('coupon_groups')) {
                $query->whereIn('cm.coupon_group', explode(',', $request->coupon_groups));
            }
            if ($request->filled('prefixes')) {
                $query->whereIn('cm.prefix', explode(',', $request->prefixes));
            }
            if ($request->filled('status')) {
                $query->where('cd.status', $request->status);
            }
            if ($request->filled('used_from')) {
                $query->whereDate('cd.used_at', '>=', $request->used_from);
            }
            if ($request->filled('used_to')) {
                $query->whereDate('cd.used_at', '<=', $request->used_to);
            }
            if ($request->filled('coupon_from')) {
                $query->where('cd.coupon_serial', '>=', $request->coupon_from);
            }

            if ($request->filled('coupon_to')) {
                $query->where('cd.coupon_serial', '<=', $request->coupon_to);
            }
            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('cd.coupon_no', 'like', "%{$search}%")
                      ->orWhere('cd.used_bill_no', 'like', "%{$search}%");
                });
            }

            $reports = $query->orderBy('cd.id', 'desc')->get();

            $csvData   = [];
            $csvData[] = [
                'Coupon No', 'Serial No', 'Status', 'Used Bill No', 'Used Date',
                'Branch Code', 'Branch Name', 'Redeemable All Stores', 'Coupon Group',
                'Prefix', 'Min Amount', 'Scheme Amount', 'Start Date', 'Expiry Date', 'Batch Created Date'
            ];

            foreach ($reports as $report) {
                $csvData[] = [
                    $report->coupon_no,
                    $report->coupon_serial,
                    ucfirst($report->status),
                    $report->used_bill_no ?? '-',
                    $report->used_at ? date('d-m-Y H:i:s', strtotime($report->used_at)) : '-',
                    $report->branch_code ?? 'ALL',
                    $report->branch_name ?? 'All Branches',
                    $report->redeemable_on_all_stores ? 'Yes' : 'No',
                    $report->coupon_group,
                    $report->prefix,
                    number_format($report->min_amount, 2),
                    number_format($report->scheme_amount, 2),
                    date('d-m-Y', strtotime($report->start_date)),
                    date('d-m-Y', strtotime($report->expiry_date)),
                    date('d-m-Y H:i:s', strtotime($report->batch_created_at))
                ];
            }

            $filename = 'coupon_report_' . date('Y-m-d_His') . '.csv';
            $handle   = fopen('php://temp', 'w');
            foreach ($csvData as $row) {
                fputcsv($handle, $row);
            }
            rewind($handle);
            $csvContent = stream_get_contents($handle);
            fclose($handle);

            return response($csvContent, 200)
                ->header('Content-Type', 'text/csv')
                ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');

        } catch (\Exception $e) {
            \Log::error('Coupon Export Error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to export: ' . $e->getMessage()], 500);
        }
    }

    public function analytics(Request $request)
    {
        try {
            $totalCoupons = DB::table('coupon_details')->count();
            $totalUsed    = DB::table('coupon_details')->where('status', 'used')->count();

            $usageByGroup = DB::select("
                SELECT cm.coupon_group,
                    COUNT(*) as total_issued,
                    SUM(CASE WHEN cd.status = 'used' THEN 1 ELSE 0 END) as total_used,
                    SUM(CASE WHEN cd.status = 'unused' THEN 1 ELSE 0 END) as total_unused,
                    ISNULL(SUM(CASE WHEN cd.status = 'used' THEN cm.scheme_amount ELSE 0 END), 0) as total_discount
                FROM coupon_details cd
                INNER JOIN coupon_master cm ON cm.id = cd.coupon_master_id
                GROUP BY cm.coupon_group
            ");

            $dailyTrend = DB::select("
                SELECT CAST(used_at AS DATE) as date,
                    COUNT(*) as count,
                    COUNT(DISTINCT used_bill_no) as unique_bills
                FROM coupon_details
                WHERE status = 'used'
                    AND used_at IS NOT NULL
                    AND used_at >= DATEADD(day, -30, GETDATE())
                GROUP BY CAST(used_at AS DATE)
                ORDER BY date DESC
            ");

            $usageByBranch = DB::select("
                SELECT cm.branch_code, b.branch_name,
                    COUNT(*) as total_issued,
                    SUM(CASE WHEN cd.status = 'used' THEN 1 ELSE 0 END) as total_used,
                    ISNULL(SUM(CASE WHEN cd.status = 'used' THEN cm.scheme_amount ELSE 0 END), 0) as total_discount
                FROM coupon_details cd
                INNER JOIN coupon_master cm ON cm.id = cd.coupon_master_id
                LEFT JOIN branches b ON b.branch_code = cm.branch_code
                GROUP BY cm.branch_code, b.branch_name
            ");

            $expiringSoon  = DB::select("
                SELECT COUNT(*) as count FROM coupon_details cd
                INNER JOIN coupon_master cm ON cm.id = cd.coupon_master_id
                WHERE cd.status = 'unused'
                    AND cm.expiry_date >= CAST(GETDATE() AS DATE)
                    AND cm.expiry_date <= DATEADD(day, 7, GETDATE())
            ")[0]->count ?? 0;

            $expiredUnused = DB::select("
                SELECT COUNT(*) as count FROM coupon_details cd
                INNER JOIN coupon_master cm ON cm.id = cd.coupon_master_id
                WHERE cd.status = 'unused'
                    AND cm.expiry_date < CAST(GETDATE() AS DATE)
            ")[0]->count ?? 0;

            return response()->json([
                'success' => true,
                'data'    => [
                    'usage_by_group'   => $usageByGroup,
                    'daily_trend'      => $dailyTrend,
                    'usage_by_branch'  => $usageByBranch,
                    'expiring_soon'    => $expiringSoon,
                    'expired_unused'   => $expiredUnused,
                    'utilization_rate' => [
                        'total_issued' => $totalCoupons,
                        'total_used'   => $totalUsed,
                        'rate'         => $totalCoupons > 0 ? round(($totalUsed / $totalCoupons) * 100, 2) : 0
                    ]
                ]
            ]);

        } catch (\Exception $e) {
            \Log::error('Coupon Analytics Error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to fetch analytics: ' . $e->getMessage()], 500);
        }
    }
}