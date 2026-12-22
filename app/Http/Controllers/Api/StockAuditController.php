<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ApiConfigService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Exception;
use Throwable;

class StockAuditController extends Controller
{
    public function __construct(
        protected ApiConfigService $apiConfigService
    ) {}

    /**
     * Register a new stock audit + save its stock snapshot.
     *
     * Stock qty comes LIVE from the external stock API (same POS_STOCK_SYNC
     * call PosStockSyncService::syncBranch() uses) — NOT from the cached
     * branch_stock table, so the audit starts against current system stock.
     *
     * The API has no concept of "department", so:
     *   1. Item codes for the requested department are pulled from
     *      m99itemmaster (itemCode column only).
     *   2. The full branch stock API response is filtered down to only
     *      those item codes.
     *   3. An item can appear as multiple lines (different lots/MRP, same
     *      as PosStockSyncService::storeToMysql()) — these are summed per
     *      item_code.
     *   4. A stock_audit_head row is created, and one stock_audit_stock
     *      row per item is saved against it — this becomes the permanent
     *      "system qty at registration time" record for the audit.
     *
     * item_name / barcode are read from the API response itself — NOTE:
     * confirm the exact field names the stock API returns for these and
     * adjust the Arr::get() fallbacks below if needed.
     */
    public function register(Request $request): JsonResponse
    {
        $branchCode = $request->input('branch_code');
        $branchName = $request->input('branch_name');
        $department = $request->input('department');
        $auditDate  = $request->input('audit_date', now()->toDateString());
        $terminalCode = $request->input('terminal_code');
        $userId     = $request->input('user_id') ?? optional($request->user())->id;
        $auditUuid  = $request->input('audit_uuid') ?? (string) Str::uuid(); // accept the IndexedDB-generated id if sent

        if (!$branchCode || !$department) {
            return response()->json([
                'success' => false,
                'message' => 'branch_code and department are required',
            ], 422);
        }

        try {
            // 1. Item codes belonging to this department — used only to
            //    filter the API response below.
            $itemCodes = DB::table('m99itemmaster')
                ->where('department', $department)
                ->pluck('itemCode')
                ->map(fn ($code) => (string) $code)
                ->flip(); // ['CODE123' => 0, ...] — O(1) lookup via ->has()

            if ($itemCodes->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Is department mein koi item nahi mila.',
                ], 422);
            }

            // 2. Live stock call — same API + params PosStockSyncService uses.
            $apiResult = $this->apiConfigService->call('POS_STOCK_SYNC', [
                'Branch_Codes' => (int) $branchCode,
                'Godown_Name'  => 'MAIN',
                'RequestDate'  => '',
            ]);

            if (!($apiResult['success'] ?? false)) {
                throw new Exception($apiResult['message'] ?? 'Stock API failed');
            }

            $apiRows = $apiResult['response']['GetData'] ?? [];

            // 3. Filter to this department's items + sum multi-lot lines per item_code.
            $agg = [];

            foreach ($apiRows as $r) {
                $itemCode = Arr::get($r, 'LogicUserCode') ?? Arr::get($r, 'Item_Code');
                if (!$itemCode) continue;

                $itemCode = substr($itemCode, 0, 50);

                if (!$itemCodes->has($itemCode)) continue;

                $qty = (float) ($r['Stock_Qty'] ?? 0);

                if (!isset($agg[$itemCode])) {
                    $agg[$itemCode] = [
                        'item_code'  => $itemCode,
                        'item_name'  => Arr::get($r, 'Item_Name') ?? Arr::get($r, 'ItemName'),
                        'barcode'    => Arr::get($r, 'Barcode') ?? Arr::get($r, 'Bar_Code'),
                        'system_qty' => 0,
                    ];
                }

                $agg[$itemCode]['system_qty'] += $qty;
            }

            if (empty($agg)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Is department ke items ka is branch pe koi live stock nahi mila.',
                ], 422);
            }

            // 4. Persist head + stock rows together — if the stock insert
            //    fails, the head row shouldn't be left dangling.
            $headId = DB::transaction(function () use (
                $auditUuid, $branchCode, $branchName, $department,
                $auditDate, $terminalCode, $userId, $agg
            ) {
                $headId = DB::table('stock_audit_head')->insertGetId([
                    'audit_uuid'    => $auditUuid,
                    'branch_code'   => $branchCode,
                    'branch_name'   => $branchName,
                    'department'    => $department,
                    'audit_date'    => $auditDate,
                    'status'        => 'in_progress',
                    'terminal_code' => $terminalCode,
                    'user_id'       => $userId,
                    'created_at'    => now(),
                ]);

                $stockRows = array_map(fn ($item) => [
                    'stock_audit_head_id' => $headId,
                    'item_code'           => $item['item_code'],
                    'item_name'           => $item['item_name'],
                    'barcode'             => $item['barcode'],
                    'system_qty'          => $item['system_qty'],
                    'created_at'          => now(),
                ], array_values($agg));

                // MSSQL 2100-parameter limit — 6 columns/row, chunk of 300 stays well under it.
                foreach (array_chunk($stockRows, 300) as $chunk) {
                    DB::table('stock_audit_stock')->insert($chunk);
                }

                return $headId;
            });

            return response()->json([
                'success' => true,
                'head_id' => $headId,
                'audit_uuid' => $auditUuid,
                'branch_code' => $branchCode,
                'department' => $department,
                'rows' => array_values($agg),
            ]);
        } catch (Throwable $e) {
            \Log::error('StockAuditController@register failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Audit registration failed',
            ], 500);
        }
    }
}