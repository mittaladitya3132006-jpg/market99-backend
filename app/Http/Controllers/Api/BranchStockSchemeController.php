<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * GET /api/branch-stock-with-scheme
 *
 * Params:
 *   branch_code   (required)
 *   item_code     (optional, partial match)
 *   lot_code      (optional, exact match)
 *   lot_mrp       (optional, exact match)
 *   godown_name   (optional, partial match)
 *   only_scheme   (optional, "1" = sirf un items ka data do jinpe abhi
 *                  koi active scheme hai)
 *   department    (optional, exact match, m99itemmaster se)
 *   category      (optional, exact match, m99itemmaster se)
 *   sub_category  (optional, exact match, m99itemmaster se)
 *   exp_imp_sur   (optional, exact match, m99itemmaster se)
 *
 * Data cpdb.dbo.branch_stock (MSSQL) ko cpdb.dbo.m99itemmaster ke saath
 * item_code = itemCode par LEFT JOIN karke department/category/
 * subCategory/expImpSur/hsn_code laata hai (hsn_code sirf display ke
 * liye hai, filter nahi hai). Har item pe abhi kaunsi scheme active hai
 * (m99_reg_offer table se) — dono ko item_code ke basis pe merge karke
 * return karta hai.
 *
 * Sirf branch_code se pura branch ka stock aa jaata hai. Baaki
 * filters optional hain, use karke result narrow kiya ja sakta hai.
 */
class BranchStockSchemeController extends Controller
{
    private const DB_CONN = 'sqlsrv'; // cpdb — same jo ErpPosComparisonController me use hota hai

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'branch_code'   => 'required|string',
            'item_code'     => 'nullable|string',
            'lot_code'      => 'nullable|string',
            'lot_mrp'       => 'nullable|numeric',
            'godown_name'   => 'nullable|string',
            'only_scheme'   => 'nullable|boolean',
            'department'    => 'nullable|string',
            'category'      => 'nullable|string',
            'sub_category'  => 'nullable|string',
            'exp_imp_sur'   => 'nullable|string',
        ]);

        $branchCode  = $request->input('branch_code');
        $itemCode    = $request->input('item_code');
        $lotCode     = $request->input('lot_code');
        $lotMrp      = $request->input('lot_mrp');
        $godownName  = $request->input('godown_name');
        $onlyScheme  = $request->boolean('only_scheme');
        $department  = $request->input('department');
        $category    = $request->input('category');
        $subCategory = $request->input('sub_category');
        $expImpSur   = $request->input('exp_imp_sur');

        $query = DB::connection(self::DB_CONN)
            ->table('branch_stock as bs')
            ->leftJoin('m99itemmaster as im', 'im.itemCode', '=', 'bs.item_code')
            ->where('bs.branch_code', $branchCode)
            ->select([
                'bs.item_code',
                'bs.lot_code',
                'bs.lot_number',
                'bs.godown_name',
                'bs.stock_qty',
                'bs.saleable_qty',
                'bs.lot_mrp',
                'bs.sale_rate',
                'bs.bin_code',
                'bs.bin_name',
                'im.department',
                'im.category',
                'im.subCategory',
                'im.expImpSur',
                'im.hsn_code',
            ]);

        if ($itemCode) {
            $query->where('bs.item_code', 'like', "%{$itemCode}%");
        }
        if ($lotCode) {
            $query->where('bs.lot_code', $lotCode);
        }
        if ($lotMrp) {
            $query->where('bs.lot_mrp', $lotMrp);
        }
        if ($godownName) {
            $query->where('bs.godown_name', 'like', "%{$godownName}%");
        }
        if ($department) {
            $query->where('im.department', $department);
        }
        if ($category) {
            $query->where('im.category', $category);
        }
        if ($subCategory) {
            $query->where('im.subCategory', $subCategory);
        }
        if ($expImpSur) {
            $query->where('im.expImpSur', $expImpSur);
        }

        $stockRows = $query->get();

        if ($stockRows->isEmpty()) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $itemCodes = $stockRows->pluck('item_code')->unique()->values()->all();
        $schemesByItem = $this->fetchActiveSchemes($branchCode, $itemCodes);

        $data = [];
        foreach ($stockRows as $row) {
            $schemes = $schemesByItem[$row->item_code] ?? [];

            if ($onlyScheme && empty($schemes)) {
                continue; // sirf scheme-wale items chahiye, ye skip karo
            }

            $data[] = [
                'item_code'    => $row->item_code,
                'lot_code'     => $row->lot_code,
                'lot_number'   => $row->lot_number,
                'godown_name'  => $row->godown_name,
                'stock_qty'    => (float) $row->stock_qty,
                'saleable_qty' => (float) $row->saleable_qty,
                'lot_mrp'      => (float) $row->lot_mrp,
                'sale_rate'    => (float) $row->sale_rate,
                'bin_code'     => $row->bin_code,
                'bin_name'     => $row->bin_name,
                'department'   => $row->department,
                'category'     => $row->category,
                'sub_category' => $row->subCategory,
                'exp_imp_sur'  => $row->expImpSur,
                'hsn_code'     => $row->hsn_code,
                'schemes'      => $schemes, // empty array = no active scheme
            ];
        }

        return response()->json([
            'success'     => true,
            'branch_code' => $branchCode,
            'count'       => count($data),
            'data'        => $data,
        ]);
    }

    // =========================================================================
    //  SCHEMES (m99_reg_offer table) — active schemes for this branch
    //  (branch-specific OR global branch_code = 0), sirf un items ke liye
    //  jo stock query me mile
    // =========================================================================
    private function fetchActiveSchemes(string $branchCode, array $itemCodes): array
    {
        if (empty($itemCodes)) {
            return [];
        }

        $today = Carbon::now()->format('Y-m-d');
        $grouped = [];

        // SQL Server allows max 2100 bound parameters per query. whereIn()
        // binds one parameter per item, so a branch with 2000+ items blows
        // past that limit in a single query. Chunking keeps each query's
        // param count safely under the limit (2000 items + a few extra
        // params for branch_code/regStatus/dates).
        foreach (array_chunk($itemCodes, 2000) as $chunk) {
            $rows = DB::connection(self::DB_CONN)
                ->table('m99_reg_offer')
                ->whereIn('itm_code', $chunk)
                ->where(function ($q) use ($branchCode) {
                    $q->where('branch_code', $branchCode)
                      ->orWhere('branch_code', 0); // 0 = all branches
                })
                ->where('regStatus', 'active')
                ->get();

            foreach ($rows as $row) {
                $grouped[$row->itm_code][] = [
                    'schm_type'     => $row->schm_type,
                    'schm_camp_nm'  => $row->schm_camp_nm,
                    'schm_camp_grp' => $row->schm_camp_grp, // e.g. "50% OFF"
                    'offer_type'    => $row->offerType,
                    'start_date'    => $row->start_date,
                    'end_date'      => $row->end_date,
                    'branch_code'   => $row->branch_code, // 0 = global scheme
                ];
            }
        }

        return $grouped;
    }
}