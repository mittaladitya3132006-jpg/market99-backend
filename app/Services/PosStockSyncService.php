<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Arr;
use Carbon\Carbon;
use Exception;
use Throwable;

class PosStockSyncService
{
    // ── Cache Config ──────────────────────────────────────────────────────
    const CACHE_TTL     = 1800;
    const CACHE_TAG     = 'pos_stock';
    const LAST_SYNC_TTL = 86400;

    // MSSQL has a hard limit of 2100 parameters per query.
    // branch_stock insert uses ~12 columns → 150 rows × 12 = 1800 params (safe).
    const INSERT_CHUNK = 150;

    public function __construct(
        protected ApiConfigService $apiConfigService
    ) {}

    /**
     * MSSQL-safe current datetime string.
     */
    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    // ── Cache Key Helpers ─────────────────────────────────────────────────

    private function stockCacheKey(string $branchCode): string
    {
        return "pos_stock:branch:{$branchCode}";
    }

    private function lastSyncCacheKey(string $branchCode): string
    {
        return "pos_stock:last_sync:{$branchCode}";
    }

    /*
    ============================================
    GET STOCK — Cache first, DB fallback
    ============================================
    */

    public function getStock(string $branchCode): array
    {
        $key = $this->stockCacheKey($branchCode);

        return Cache::remember($key, self::CACHE_TTL, function () use ($branchCode) {
            return DB::table('branch_stock')
                ->where('branch_code', $branchCode)
                ->get()
                ->toArray();
        });
    }

    /*
    ============================================
    SYNC ONE BRANCH
    ============================================
    */

    public function syncBranch(string $branchCode): array
    {
        $apiCode = 'POS_STOCK_SYNC';
        $logId   = null;

        try {

            $logId = DB::table('sync_logs')->insertGetId([
                'sync_type'   => $apiCode,
                'branch_code' => $branchCode,
                'started_at'  => $this->nowStr(),
                'created_at'  => $this->nowStr(),
            ]);

            $runtimeBody = [
                'Branch_Codes' => (int) $branchCode,
                'Godown_Name'  => 'MAIN',
                'RequestDate'  => '',
            ];

            $apiResult = $this->apiConfigService->call($apiCode, $runtimeBody);

            if (!($apiResult['success'] ?? false)) {
                throw new Exception($apiResult['message'] ?? 'Stock API failed');
            }

            $result = $this->storeToMysql($branchCode, $apiResult['response']);

            DB::table('sync_logs')
                ->where('id', $logId)
                ->update([
                    'branch_code' => $branchCode,
                    'total_rows'  => $result['rows'],
                    'success'     => 1,
                    'message'     => 'Stock synced successfully',
                    'finished_at' => $this->nowStr(),
                    'updated_at'  => $this->nowStr(),
                ]);

            // ── Cache invalidate + last sync time update ───────────────────
            Cache::forget($this->stockCacheKey($branchCode));
            Cache::put($this->lastSyncCacheKey($branchCode), Carbon::now()->toISOString(), self::LAST_SYNC_TTL);

            return $result;

        } catch (Throwable $e) {

            if ($logId) {
                DB::table('sync_logs')
                    ->where('id', $logId)
                    ->update([
                        'success'     => 0,
                        'message'     => $e->getMessage(),
                        'finished_at' => $this->nowStr(),
                        'updated_at'  => $this->nowStr(),
                    ]);
            }

            throw $e;
        }
    }

    /*
    ============================================
    SAVE STOCK TO DB
    ============================================
    */

    private function storeToMysql(string $branchCode, array $apiResponse): array
    {
        if (empty($apiResponse['Status'])) {
            return ['ok' => false, 'rows' => 0];
        }

        $rows   = $apiResponse['GetData'] ?? [];
        $nowStr = $this->nowStr(); // MSSQL-safe datetime string
        $agg    = [];

        foreach ($rows as $r) {

            $itemCode = Arr::get($r, 'LogicUserCode') ?? Arr::get($r, 'Item_Code');

            if (!$itemCode) continue;

            $itemCode = substr($itemCode, 0, 50);

            $mrp = (float) ($r['Lot_MRP'] ?? 0);
            $qty = (float) ($r['Stock_Qty'] ?? 0);
            $key = $itemCode . '|' . $mrp;

            if (!isset($agg[$key])) {
                $agg[$key] = [
                    'branch_code'  => $branchCode,
                    'item_code'    => $itemCode,
                    'stock_qty'    => 0,
                    'saleable_qty' => 0,
                    'lot_mrp'      => $mrp,
                    'lot_number'   => $r['Lot_Number'] ?? null,
                    'lot_code'     => $r['Lot_Code']   ?? null,
                    'sale_rate'    => (float) ($r['Lot_SPRate1'] ?? 0),
                    'bin_code'     => Arr::get($r, 'Bin_Code'),
                    'bin_name'     => Arr::get($r, 'Bin_Name'),
                    'synced_at'    => $nowStr, // MSSQL-safe string instead of Carbon
                ];
            }

            $agg[$key]['stock_qty']    += $qty;
            $agg[$key]['saleable_qty'] += $qty;
        }

        $finalRows = array_values($agg);

        DB::transaction(function () use ($branchCode, $finalRows) {
            DB::table('branch_stock')->where('branch_code', $branchCode)->delete();

            // MSSQL parameter limit: chunk size kept small (see INSERT_CHUNK)
            foreach (array_chunk($finalRows, self::INSERT_CHUNK) as $chunk) {
                DB::table('branch_stock')->insert($chunk);
            }
        });

        return [
            'ok'          => true,
            'branch_code' => $branchCode,
            'rows'        => count($finalRows),
        ];
    }

    /*
    ============================================
    SYNC ALL BRANCHES (SEQUENTIAL)
    ============================================
    */

    public function syncAllBranches(array $excludeBranches = []): array
    {
        $branches = DB::table('branches')
            ->where('is_active', 1)
            ->when(!empty($excludeBranches), function ($q) use ($excludeBranches) {
                $q->whereNotIn('branch_code', $excludeBranches);
            })
            ->pluck('branch_code');

        $results = [];

        foreach ($branches as $branchCode) {
            try {
                $results[] = $this->syncBranch((string) $branchCode);
            } catch (Exception $e) {
                $results[] = [
                    'ok'          => false,
                    'branch_code' => $branchCode,
                    'error'       => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /*
    ============================================
    GET LAST SYNC TIME (from Redis/Cache)
    ============================================
    */

    public function getLastSyncTime(string $branchCode): ?string
    {
        return Cache::get($this->lastSyncCacheKey($branchCode));
    }

    /*
    ============================================
    MANUAL CACHE CLEAR (for admin)
    ============================================
    */

    public function clearStockCache(string $branchCode): void
    {
        Cache::forget($this->stockCacheKey($branchCode));
        Cache::forget($this->lastSyncCacheKey($branchCode));
    }

    public function clearAllStockCache(): void
    {
        $branches = DB::table('branches')
            ->where('is_active', 1)
            ->pluck('branch_code');

        foreach ($branches as $branchCode) {
            $this->clearStockCache((string) $branchCode);
        }
    }
}