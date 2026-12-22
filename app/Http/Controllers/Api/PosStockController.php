<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\PosStockSyncService;
use App\Jobs\SyncBranchStockJob;

class PosStockController extends Controller
{

    /*
    ============================================
    CHECK: BRANCH KE SAARE SHIFTS CLOSED HAIN?
    ============================================
    */
    private function hasOpenShifts(string $branchCode): bool
    {
        return DB::table('shifts')
            ->where('branch_code', $branchCode)
            ->where('status', 'open')
            ->exists();
    }

    /*
    ============================================
    GET FULL STOCK FOR POS
    ============================================
    */
    public function sync(Request $request)
    {
        $user = $request->user();
        $mapping = $user->activeBranchRole;

        if (!$mapping) {
            return response()->json(['ok' => false, 'msg' => 'No branch mapping'], 400);
        }

        $branchCode = $mapping->branch->branch_code;

        $last = DB::table('branch_stock')
            ->where('branch_code', $branchCode)
            ->max('synced_at');

        $rows = DB::table('branch_stock')
            ->where('branch_code', $branchCode)
            ->select([
                'branch_code',
                'item_code',
                'stock_qty',
                'saleable_qty',
                'lot_mrp',
                'sale_rate',
                'bin_name',
                'synced_at'
            ])
            ->get();

        return response()->json([
            'ok' => true,
            'branch_code' => $branchCode,
            'last_sync_at' => $last,
            'total' => $rows->count(),
            'rows' => $rows
        ]);
    }

    /*
    ============================================
    LAST SYNC TIME
    ============================================
    */
    public function lastSync(Request $request)
    {
        $user = $request->user();
        $mapping = $user->activeBranchRole;

        if (!$mapping) {
            return response()->json(['ok' => false], 400);
        }

        $branchCode = $mapping->branch->branch_code;

        $last = DB::table('branch_stock')
            ->where('branch_code', $branchCode)
            ->max('synced_at');

        return response()->json([
            'ok' => true,
            'branch_code' => $branchCode,
            'last_sync_at' => $last
        ]);
    }

    /*
    ============================================
    MANUAL SYNC FOR POS USER
    ============================================
    */
    public function manualSync(Request $request, PosStockSyncService $service)
    {
        $user = $request->user();
        $branchCode = $user->activeBranchRole->branch->branch_code;

        $result = $service->syncBranch((string)$branchCode);

        return response()->json([
            'ok' => true,
            'rows' => $result['rows'] ?? 0
        ]);
    }

    /*
    ============================================
    DELTA STOCK (POS SYNC)
    ============================================
    */
    public function delta(Request $request)
    {
        $user = $request->user();
        $mapping = $user->activeBranchRole;

        if (!$mapping) {
            return response()->json(['ok' => false, 'msg' => 'No branch mapping'], 400);
        }

        $branchCode = $mapping->branch->branch_code;

        $since = $request->query('since');

        $q = DB::table('branch_stock')
            ->where('branch_code', $branchCode);

        if ($since) {
            $q->where('synced_at', '>', $since);
        }

        $rows = $q->select([
            'branch_code',
            'item_code',
            'stock_qty',
            'saleable_qty',
            'lot_code',
            'lot_number',
            'lot_mrp',
            'sale_rate',
            'bin_name',
            'synced_at'
        ])->get();

        $last = DB::table('branch_stock')
            ->where('branch_code', $branchCode)
            ->max('synced_at');

        return response()->json([
            'ok' => true,
            'branch_code' => $branchCode,
            'since' => $since,
            'last_sync_at' => $last,
            'rows' => $rows
        ]);
    }

    /*
    ============================================
    SYNC ALL BRANCHES
    ============================================
    */
    public function syncAllBranches(PosStockSyncService $service)
    {
        try {
            set_time_limit(0);

            // ── Open shifts wali branches filter out karo ──
            $openShiftBranches = DB::table('shifts')
                ->where('status', 'open')
                ->pluck('branch_code')
                ->map(fn($b) => (string)$b)
                ->toArray();

            $results = $service->syncAllBranches(
                excludeBranches: $openShiftBranches
            );

            return response()->json([
                'success' => true,
                'skipped_branches' => $openShiftBranches,
                'skipped_count' => count($openShiftBranches),
                'data' => $results
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /*
    ============================================
    RUN STOCK SYNC FROM ADMIN PANEL
    ============================================
    */
    public function run(Request $request)
    {
        set_time_limit(0);

        $mode = $request->input('mode');
        $branches = $request->input('branches', []);

        if ($mode === 'ALL') {
            $branches = DB::table('branches')
                ->where('is_active', 1)
                ->pluck('branch_code')
                ->toArray();
        }

        $dispatched = [];
        $skipped    = [];

        foreach ($branches as $branchCode) {

            // ── Koi bhi shift open hai to branch skip ──
            if ($this->hasOpenShifts((string)$branchCode)) {
                $skipped[] = $branchCode;
                continue;
            }

            SyncBranchStockJob::dispatch($branchCode);
            $dispatched[] = $branchCode;
        }

        return response()->json([
            'success'          => true,
            'message'          => 'Stock sync jobs dispatched',
            'dispatched'       => count($dispatched),
            'dispatched_branches' => $dispatched,
            'skipped'          => count($skipped),
            'skipped_branches' => $skipped,
        ]);
    }

    public function forceSync(Request $request)
    {
        set_time_limit(0);
 
        $request->validate([
            'branches'   => 'required|array|min:1',
            'branches.*' => 'required',
        ]);
 
        $branches = $request->input('branches', []);
 
        $dispatched = [];
 
        foreach ($branches as $branchCode) {
            
            SyncBranchStockJob::dispatch((string)$branchCode);
            $dispatched[] = $branchCode;
        }
 
        return response()->json([
            'success'             => true,
            'message'             => 'Force stock sync jobs dispatched (shift check bypassed)',
            'dispatched'          => count($dispatched),
            'dispatched_branches' => $dispatched,
        ]);
    }

}