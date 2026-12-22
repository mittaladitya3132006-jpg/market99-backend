<?php
// app/Http/Controllers/Api/ItemLookupController.php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ItemLookupController extends Controller
{
    public function lookupByBarcode(Request $request, string $code)
    {
        $code = trim($code);
        $branchCode = trim($request->query('branch_code', $request->user()->branch->branch_code ?? ''));

        if (!$branchCode) {
            return response()->json([
                'error' => 'BRANCH_REQUIRED',
                'message' => 'Branch code is required',
            ], 422);
        }

        /* ===============================
           1️⃣ STOCK (MULTI LOT SUPPORT)
        =============================== */
        $stockRows = DB::connection('sqlsrv')
            ->table('branch_stock')
            ->select('item_code', 'saleable_qty', 'lot_mrp', 'sale_rate', 'branch_code')
            ->where('item_code', $code)
            ->where('branch_code', $branchCode)
            ->where('saleable_qty', '>', 0)
            ->get();

        $hasStock = $stockRows->isNotEmpty();

        /* ===============================
           2️⃣ ITEM MASTER
        =============================== */
        $item = DB::connection('sqlsrv')
            ->table('m99itemmaster')
            ->select('itemCode', 'itemName', 'taxRate', 'hsn_code', 'printDesc')
            ->where('itemCode', $code)
            ->first();

        $itemExists = !is_null($item);

        /* ===============================
           🚨 SCENARIO HANDLING
        =============================== */

        // ❌ Case 3: Item not in both
        if (!$itemExists && !$hasStock) {
            return response()->json([
                'error' => 'INVALID_CODE',
                'message' => 'Invalid item code',
            ], 404);
        }

        // ⚠️ Case 2: No stock
        if (!$hasStock) {
            return response()->json([
                'error' => 'NO_STOCK',
                'message' => 'Stock not available',
            ], 404);
        }

        // ⚠️ Case 1: Stock present but item master missing
        if ($hasStock && !$itemExists) {
            $stock = $stockRows->first();

            return response()->json([
                'error' => 'ITEM_MASTER_MISSING',
                'message' => 'Item details missing',

                'item_code' => $stock->item_code,
                'branch_code' => $stock->branch_code,
                'item_name' => $stock->item_code,
                'printDesc' => '',

                'saleable_qty' => (float) $stock->saleable_qty,
                'lot_mrp' => (float) $stock->lot_mrp,
                'sale_rate' => (float) ($stock->sale_rate ?: $stock->lot_mrp),

                'taxRate' => 0,
                'hsn_code' => '',

                'schm_type' => 0,
                'scheme_group' => '',
                'scheme_value' => 0,
                'offerType' => 1,

                'pp_thresholds' => [],
                'schemes' => [],
            ]);
        }

        /* ===============================
           NORMAL FLOW (ITEM EXISTS)
        =============================== */

        /* ===============================
           3️⃣ SCHEMES
        =============================== */
        $schemes = DB::connection('sqlsrv')
            ->table('m99_reg_offer')
            ->select('schm_type', 'schm_camp_grp', 'group_name', 'offerType', 'branch_code')
            ->where('itm_code', $code)
            ->whereRaw('LOWER(regStatus) = ?', ['active'])
            ->get();

        $ppSchemes = $schemes->filter(fn($s) => (int) $s->schm_type === 3)->values();
        $otherSchemes = $schemes->filter(fn($s) => (int) $s->schm_type !== 3)->values();

        $displayScheme = '';
        $activeScheme = null;

        if ($otherSchemes->isNotEmpty()) {
            $activeScheme = $otherSchemes->first();
            $displayScheme = $activeScheme->schm_camp_grp;
        } elseif ($ppSchemes->isNotEmpty()) {
            $activeScheme = $ppSchemes->first();

            $thresholds = $ppSchemes->map(function ($s) {
                preg_match('/[\d.]+/', (string) $s->schm_camp_grp, $m);
                return isset($m[0]) ? (float) $m[0] : 0;
            })->filter()->values();

            $minPP = $thresholds->isNotEmpty() ? $thresholds->min() : 0;
            $displayScheme = $minPP ? "PP {$minPP}" : '';
        }

        $parseDigits = function ($str) {
            if (!$str) return 0;
            preg_match('/[\d.]+/', (string) $str, $m);
            return isset($m[0]) ? (float) $m[0] : 0;
        };

        $ppThresholds = $ppSchemes->pluck('schm_camp_grp')->values()->all();
        $schemesArr = $schemes->map(fn($s) => (array) $s)->values()->all();

        /* ===============================
           🔥 MULTI LOT CHECK
        =============================== */
        if ($stockRows->count() > 1) {
            $first = $stockRows->first();

            return response()->json([
                '_multiLot' => true,

                'item_code' => $first->item_code,
                'branch_code' => $activeScheme->branch_code ?? $first->branch_code,

                'item_name' => $item->itemName ?: $first->item_code,
                'printDesc' => $item->printDesc ?: '',

                'taxRate' => (float) ($item->taxRate ?: 0),
                'hsn_code' => $item->hsn_code ?: '',

                'schm_type' => $schemes->isNotEmpty() ? (int) $schemes->first()->schm_type : 0,
                'scheme_group' => $displayScheme,
                'scheme_value' => $parseDigits($displayScheme),
                'group_name' => $schemes->isNotEmpty() ? ($schemes->first()->group_name ?: '') : '',
                'pp_thresholds' => $ppThresholds,
                'offerType' => (int) ($activeScheme->offerType ?? 1),

                'schemes' => $schemesArr,

                'lots' => $stockRows->map(fn($r) => [
                    'saleable_qty' => (float) $r->saleable_qty,
                    'lot_mrp' => (float) $r->lot_mrp,
                    'sale_rate' => (float) ($r->sale_rate ?: $r->lot_mrp),
                ])->values()->all(),
            ]);
        }

        /* ===============================
           SINGLE LOT
        =============================== */
        $stock = $stockRows->first();

        return response()->json([
            'item_code' => $stock->item_code,
            'branch_code' => $activeScheme->branch_code ?? $stock->branch_code,

            'item_name' => $item->itemName ?: $stock->item_code,
            'printDesc' => $item->printDesc ?: '',

            'saleable_qty' => (float) $stock->saleable_qty,
            'lot_mrp' => (float) $stock->lot_mrp,
            'sale_rate' => (float) ($stock->sale_rate ?: $stock->lot_mrp),

            'taxRate' => (float) ($item->taxRate ?: 0),
            'hsn_code' => $item->hsn_code ?: '',

            'schm_type' => $schemes->isNotEmpty() ? (int) $schemes->first()->schm_type : 0,
            'scheme_group' => $displayScheme,
            'scheme_value' => $parseDigits($displayScheme),
            'group_name' => $schemes->isNotEmpty() ? ($schemes->first()->group_name ?: '') : '',
            'pp_thresholds' => $ppThresholds,
            'offerType' => (int) ($activeScheme->offerType ?? 1),
            'schemes' => $schemesArr,
        ]);
    }
}