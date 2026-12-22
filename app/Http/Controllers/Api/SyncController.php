<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SyncController extends Controller
{
    const CACHE_TTL  = 3600;
    const CHUNK_SIZE = 1000;

    public function itemMaster(Request $request)
    {
        $lastSync = $request->query('last_sync_at');
        $page     = max((int) $request->query('page', 1), 1);
        $perPage  = self::CHUNK_SIZE;
        $syncHash = md5($lastSync ?? 'all');

        $cacheKey = "item_master:v3:page:{$page}:last_sync:{$syncHash}";

        if ($request->has('refresh')) {
            Cache::forget($cacheKey);
        }

        $cached = Cache::get($cacheKey);
        if ($cached) {
            return response()->json($cached);
        }

        try {
            $query = DB::table('m99itemmaster')
                ->select([
                    'itemCode', 'itemName', 'itemDesc', 'printDesc',
                    'department', 'category', 'subCategory', 'material',
                    'brand', 'priceRange', 'gstCategory', 'taxRate',
                    'activeInactive', 'basicRate', 'purchaseRate',
                    'saleRate', 'mrp', 'hsn_code', 'updatedOn',
                ])
                ->where('status', 'Active');

            if (!empty($lastSync)) {
                $query->where('updatedOn', '>', $lastSync);
            }

            $total = (clone $query)->count();
            
            $items = (clone $query)
                ->orderBy('itemCode')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            $result = [
                'server_time' => now()->toDateTimeString(),
                'total'       => $total,
                'per_page'    => $perPage,
                'page'        => $page,
                'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 1,
                'has_more'    => ($page * $perPage) < $total,
                'count'       => $items->count(),
                'data'        => $items->values(),
            ];

            if ($items->isNotEmpty()) {
                Cache::put($cacheKey, $result, self::CACHE_TTL);
            }

            // Log::info('ItemMaster Sync', [
            //     'page'     => $page,
            //     'total'    => $total,
            //     'fetched'  => $result['count'],
            //     'lastSync' => $lastSync,
            // ]);

            return response()->json($result);

        } catch (\Exception $e) {
            Log::error('ItemMaster Sync Failed', [
                'error' => $e->getMessage(),
                'page'  => $page,
            ]);

            return response()->json([
                'error'   => true,
                'message' => 'Item master sync failed',
                'details' => $e->getMessage(),
            ], 500);
        }
    }
}