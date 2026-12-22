<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;

class StockWithOffersController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /* ── Validation ───────────────────────────── */
        $validated = $request->validate([
            'branch_code' => 'required|integer',
            'search'      => 'nullable|string|max:100',
            'schm_type'   => 'nullable|integer|between:1,6',
            'min_qty'     => 'nullable|numeric|min:0',

            // NEW FILTERS
            'department'  => 'nullable|string|max:100',
            'category'    => 'nullable|string|max:100',
            'subcategory' => 'nullable|string|max:100',

            'sort_by'     => 'nullable|string|in:item_code,saleable_qty,stock_qty,lot_mrp,sale_rate,schm_type,start_date,end_date,department,category,subcategory',
            'sort_dir'    => 'nullable|string|in:asc,desc',
            'per_page'    => 'nullable|integer|in:10,20,50,100',
            'page'        => 'nullable|integer|min:1',
        ]);

        $branchCode  = $validated['branch_code'];
        $search      = $validated['search']      ?? null;
        $schmType    = $validated['schm_type']   ?? null;
        $minQty      = $validated['min_qty']     ?? null;

        $department  = $validated['department']  ?? null;
        $category    = $validated['category']    ?? null;
        $subcategory = $validated['subcategory'] ?? null;

        $sortBy      = $validated['sort_by']     ?? 'item_code';
        $sortDir     = $validated['sort_dir']    ?? 'asc';
        $perPage     = $validated['per_page']    ?? 10;
        $page        = $validated['page']        ?? 1;

        /* ── Sort Mapping ─────────────────────────── */
        $sortColumnMap = [
            'item_code'    => 'b.item_code',
            'saleable_qty' => 'b.saleable_qty',
            'stock_qty'    => 'b.stock_qty',
            'lot_mrp'      => 'b.lot_mrp',
            'sale_rate'    => 'b.sale_rate',
            'schm_type'    => 'm.schm_type',
            'start_date'   => 'm.start_date',
            'end_date'     => 'm.end_date',
            'department'   => 'i.department',
            'category'     => 'i.category',
            'subcategory'  => 'i.subCategory',
        ];

        $orderColumn = $sortColumnMap[$sortBy] ?? 'b.item_code';
        $orderDir    = strtolower($sortDir) === 'desc' ? 'desc' : 'asc';

        /* ── Main Query ─────────────────────────── */
        $query = DB::table('branch_stock as b')
            ->join('m99_reg_offer as m', 'm.itm_code', '=', 'b.item_code')
            ->leftJoin('m99itemmaster as i', 'i.itemCode', '=', 'b.item_code')
            ->select([
                'b.item_code',
                'b.saleable_qty',
                'b.stock_qty',
                'b.lot_mrp',
                'b.sale_rate',
                'b.bin_name',

                'm.schm_type',
                'm.schm_camp_grp',
                'm.group_name',
                'm.start_date',
                'm.end_date',

                'i.department',
                'i.category',
                'i.subCategory',
                'i.itemName',
                'i.itemDesc',

                DB::raw('1 as scheme_count')
            ])
            ->where('b.branch_code', $branchCode)
            ->whereNotNull('m.schm_type');

        /* ── Filters ─────────────────────────────── */

        if ($search) {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('b.item_code',     'like', $like)
                  ->orWhere('m.schm_camp_grp', 'like', $like)
                  ->orWhere('m.group_name',   'like', $like)
                  ->orWhere('i.itemName',     'like', $like);
            });
        }

        if ($schmType !== null) {
            $query->where('m.schm_type', $schmType);
        }

        if ($minQty !== null) {
            $query->where('b.saleable_qty', '>=', $minQty);
        }

        // NEW FILTERS
        if ($department) {
            $query->where('i.department', $department);
        }

        if ($category) {
            $query->where('i.category', $category);
        }

        if ($subcategory) {
            $query->where('i.subCategory', $subcategory);
        }

        /* ── Total Count ─────────────────────────── */
        $total = (clone $query)->count();

        /* ── Pagination (MSSQL-safe: orderBy instead of orderByRaw) ── */
        $items = $query
            ->orderBy($orderColumn, $orderDir)
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        /* ── Response ───────────────────────────── */
        return response()->json([
            'success' => true,
            'data'    => $items,
            'meta'    => [
                'total'        => $total,
                'per_page'     => $perPage,
                'current_page' => $page,
                'last_page'    => (int) ceil($total / $perPage),
                'from'         => $total > 0 ? ($page - 1) * $perPage + 1 : 0,
                'to'           => min($page * $perPage, $total),
            ],
        ]);
    }
}