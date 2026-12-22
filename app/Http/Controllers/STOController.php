<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class STOController extends Controller
{
    // ─────────────────────────────────────────────────────────────────────────
    // Generate next doc_no in series: INV-1000, INV-1001, INV-1002 ...
    // ─────────────────────────────────────────────────────────────────────────
    private function generateDocNo(): string
    {
        $last = DB::table('m99_inventory_user')
            ->where('doc_no', 'like', 'INV-%')
            ->orderByDesc('id')
            ->value('doc_no');

        if ($last && preg_match('/INV-(\d+)/', $last, $m)) {
            $next = (int)$m[1] + 1;
        } else {
            $next = 1000; 
        }

        return 'INV-' . $next;
    }

    // ─────────────────────────────────────────────────────────────────────────
    public function getStoNumbers(Request $request)
    {
        $branchCode = $request->input('branch_code');
        if (!$branchCode) return response()->json(['error' => 'branch_code required'], 422);
        return response()->json([]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    public function getRegisteredStos(Request $request)
    {
        $branchCode = $request->input('branch_code');
        if (!$branchCode) return response()->json(['error' => 'branch_code required'], 422);

        $registered = DB::table('m99_inventory_user')
            ->where('branchCode', $branchCode)
            ->pluck('sto_no')
            ->map(fn($v) => (string) $v)
            ->values()
            ->toArray();

        return response()->json($registered);
    }

    // ─────────────────────────────────────────────────────────────────────────
    public function confirmSto(Request $request)
    {
        $validated = $request->validate([
            'branch_code'     => 'required|string',
            'stos'            => 'required|array|min:1',
            'stos.*.sto_no'   => 'required|string',
            'stos.*.sto_date' => 'required|string',
            'auditor'         => 'required|string',
            'emp_id'          => 'required|string',
            'user_id'         => 'required',
        ]);

        $docNo    = $this->generateDocNo();
        $inserted = [];
        $skipped  = [];

        foreach ($validated['stos'] as $sto) {
            $exists = DB::table('m99_inventory_user')
                ->where('branchCode', $validated['branch_code'])
                ->where('sto_no', $sto['sto_no'])
                ->exists();

            if ($exists) {
                $skipped[] = $sto['sto_no'];
                continue;
            }

            $id = DB::table('m99_inventory_user')->insertGetId([
                'branchCode'       => $validated['branch_code'],
                'doc_no'           => $docNo,
                'sto_no'           => $sto['sto_no'],
                'sto_date'         => $sto['sto_date'],
                'auditor'          => $validated['auditor'],
                'empId'            => $validated['emp_id'],
                'userid'           => $validated['user_id'],
                'status'           => 0,
                'inventory_status' => 0,
                'createdOn'        => now(),
                'submission_on'    => null,
                'sentData'         => null,
            ]);

            $inserted[] = ['id' => $id, 'sto_no' => $sto['sto_no']];
        }

        if (empty($inserted)) {
            return response()->json([
                'message' => null,
                'error'   => 'All selected STOs already registered.',
                'skipped' => $skipped,
            ], 409);
        }

        // ── Fetch external stock_inward data and insert into local table ──────
        $externalData = $this->fetchStockInwardFromExternal(
            $validated['branch_code'],
            $validated['stos']
        );

        $externalInserted = 0;
        if (!empty($externalData)) {
            foreach ($externalData as $row) {
                $alreadyExists = DB::table('stock_inward')
                ->where('stoNo', $row['stoNo'])
                ->where('item_code', $row['item_code'])
                ->first();

            if ($alreadyExists) {

                DB::table('stock_inward')
                    ->where('id', $alreadyExists->id)
                    ->update([
                        'doc_no' => $docNo
                    ]);

                continue;
            }

                DB::table('stock_inward')->insert([
                    'doc_no'             => $docNo,
                    'user_id'            => $row['user_id']            ?? null,
                    'sr'                 => $row['sr']                 ?? null,
                    'fromBranchCode'     => $row['fromBranchCode']     ?? null,
                    'fromBranchName'     => $row['fromBranchName']     ?? null,
                    'branchCode'         => $row['branchCode']         ?? null,
                    'branchName'         => $row['branchName']         ?? null,
                    'stoNo'              => $row['stoNo']              ?? null,
                    'stoDate'            => $row['stoDate']            ?? null,
                    'department'         => $row['department']         ?? null,
                    'category'           => $row['category']           ?? null,
                    'subCategory'        => $row['subCategory']        ?? null,
                    'itemDesc'           => $row['itemDesc']           ?? null,
                    'item_code'          => $row['item_code']          ?? null,
                    'stoQty'             => $row['stoQty']             ?? 0,
                    'saleRate'           => $row['saleRate']           ?? null,
                    'mrp'                => $row['mrp']                ?? null,
                    'stiNo'              => $row['stiNo']              ?? null,
                    'stiDate'            => $row['stiDate']            ?? null,
                    'stiFinYear'         => $row['stiFinYear']         ?? null,
                    'itemName'           => $row['itemName']           ?? null,
                    'code_Item_Salerate' => $row['code_Item_Salerate'] ?? null,
                    'code_Item'          => $row['code_Item']          ?? null,
                    'uploadedOn'         => $row['uploadedOn']         ?? null,
                    'fileName'           => $row['fileName']           ?? null,
                    'stoStatus'          => $row['stoStatus']          ?? 'pending',
                    'sentData'           => $row['sentData']           ?? null,
                ]);
                $externalInserted++;
            }
        }

        Log::info("confirmSto: doc_no={$docNo}, inserted=" . count($inserted) . ", stock_inward_rows={$externalInserted}");

        return response()->json([
            'message'           => 'STO Confirmed Successfully',
            'doc_no'            => $docNo,
            'inserted'          => $inserted,
            'skipped'           => $skipped,
            'id'                => $inserted[0]['id'],
            'stock_inward_rows' => $externalInserted,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function fetchStockInwardFromExternal(string $branchCode, array $stos): array
    {
        try {
            $response = Http::timeout(30)->post(
                'https://market99.tech/POS_API/fetch-stock-inward.php',
                [
                    'access_key'  => 'a3f9c2e1-7b4d-4e8a-9f6c-1d2e3b4a5c6d',
                    'branch_code' => $branchCode,
                    'stos'        => $stos,
                ]
            );

            $json = $response->json();

            if (!($json['success'] ?? false)) {
                Log::warning('fetchStockInwardFromExternal: api returned success=false', $json);
                return [];
            }

            return $json['data'] ?? [];

        } catch (\Exception $e) {
            Log::error('fetchStockInwardFromExternal error: ' . $e->getMessage());
            return [];
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // List STOs — grouped by doc_no for the scanning page
    // ─────────────────────────────────────────────────────────────────────────
    public function listSto(Request $request)
    {
        $branchCode = $request->input('branch_code');

        // Get all pending rows
        $rows = DB::table('m99_inventory_user as mu')
            ->leftJoin('branches as b', 'b.branch_code', '=', 'mu.branchCode')
            ->select(
                'mu.id',
                'mu.branchCode',
                'mu.doc_no',
                'mu.sto_no',
                'mu.sto_date',
                'mu.auditor',
                'mu.empId',
                'mu.status',
                'mu.inventory_status',
                'mu.createdOn',
                DB::raw("COALESCE(b.branch_name, mu.branchCode) as branch_name")
            )
            ->where('mu.branchCode', $branchCode)
            ->where('mu.status', 0)
            ->orderBy('mu.doc_no', 'desc')
            ->orderBy('mu.id', 'desc')
            ->get();

        // Group by doc_no
        $grouped = [];
        foreach ($rows as $row) {
            $doc = $row->doc_no ?? 'LEGACY';
            if (!isset($grouped[$doc])) {
                $grouped[$doc] = [
                    'doc_no'      => $doc,
                    'branchCode'  => $row->branchCode,
                    'branch_name' => $row->branch_name,
                    'auditor'     => $row->auditor,
                    'empId'       => $row->empId,
                    'createdOn'   => $row->createdOn,
                    'stos'        => [],
                ];
            }
            $grouped[$doc]['stos'][] = [
                'id'       => $row->id,
                'sto_no'   => $row->sto_no,
                'sto_date' => $row->sto_date,
            ];
        }

        return response()->json(array_values($grouped));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Scan Insert — uses local stock_inward (already populated at confirmSto)
    // ─────────────────────────────────────────────────────────────────────────
    public function scanInsert(Request $request)
{
    $v = $request->validate([
        'item_code'    => 'required|string',
        'branch_code'  => 'required',
        'doc_no'       => 'required|string',
        'user_id'      => 'required',
        'user_group'   => 'required',
        'branch_name'  => 'required|string',
        'box_no'       => 'nullable|string',
    ]);

    $itemCode = strtoupper($v['item_code']);

    // 🔹 STOCK_INWARD se SUM(stoQty) lo
    $stock = DB::table('stock_inward')
        ->where('doc_no', $v['doc_no'])
        ->where('branchCode', $v['branch_code'])
        ->where('item_code', $itemCode)
        ->selectRaw('
            SUM(stoQty) as sto_qty,
            MAX(stoNo) as sto_no,
            MAX(stoDate) as sto_date,
            MAX(department) as department,
            MAX(category) as category,
            MAX(subCategory) as sub_category,
            MAX(itemDesc) as description,
            MAX(itemName) as item_name,
            MAX(saleRate) as sale_rate
        ')
        ->first();

    if (!$stock || !$stock->sto_qty) {
        return response()->json([
            'status'  => 'error',
            'message' => 'Item not found in stock inward'
        ], 404);
    }

    $sumQty = (int)$stock->sto_qty;

    // 🔹 check existing item
    $existingItem = DB::table('m99_inventory')
        ->where('doc_no', $v['doc_no'])
        ->where('itemCode', $itemCode)
        ->where('i_BranchCode', $v['branch_code'])
        ->where('inv_status', '0')
        ->where('itemStatus','!=','cancelled')
        ->first();

    if ($existingItem) {
        return response()->json([
            'status'  => 'duplicate',
            'message' => 'Item already scanned',
            'data'    => [
                'item_code'  => $existingItem->itemCode,  
                'itemCode'   => $existingItem->itemCode,
                'sto_no'     => $existingItem->i_StoNo,
                'phyQty'     => $existingItem->phyQty,
                'sysQty'     => $existingItem->sysQty,
            ]
        ]);
    }

    // 🔹 INSERT with SUM
    $id = DB::table('m99_inventory')->insertGetId([
        'doc_no'         => $v['doc_no'],
        'boxNo'          => $v['box_no'] ?? '0',
        'itemCode'       => $itemCode,
        'saleRate'       => $stock->sale_rate,
        'phyQty'         => $sumQty,
        'sysQty'         => $sumQty,
        'diff'           => 0,
        'date'           => now()->format('Y-m-d H:i:s'),
        'i_branchName'   => $v['branch_name'],
        'i_BranchCode'   => $v['branch_code'],
        'i_StoNo'        => $stock->sto_no,
        'i_StoDate'      => $stock->sto_date,
        'i_department'   => $stock->department ?? '',
        'i_category'     => $stock->category ?? '',
        'i_subCategory'  => $stock->sub_category ?? '',
        'i_description'  => $stock->description ?? '',
        'i_itemname'     => $stock->item_name ?? '',
        'userId'         => $v['user_id'],
        'userGroup'      => $v['user_group'],
        'itemStatus'     => 'scanned',
        'form_type'      => '1',
        'session_id'     => session_id() ?: uniqid(),
        'ip_address'     => request()->ip(),
        'inv_status'     => '0',
    ]);

    return response()->json([
        'status'      => 'success',
        'message'     => 'Item scanned successfully.',
        'inserted_id' => $id,
    ]);
}

    // ─────────────────────────────────────────────────────────────────────────
    // Fetch item for scanning — from LOCAL stock_inward by doc_no
    // ─────────────────────────────────────────────────────────────────────────
    public function fetchItemForScan(Request $request)
{
    $v = $request->validate([
        'item_code'   => 'required|string',
        'branch_code' => 'required|string',
        'doc_no'      => 'required|string',
    ]);

    $itemCode = strtoupper(trim($v['item_code']));

    $row = DB::table('stock_inward')
        ->where('doc_no', $v['doc_no'])
        ->where('branchCode', $v['branch_code'])
        ->where('item_code', $itemCode)
        ->selectRaw('
            item_code,
            MAX(itemName) as item_name,
            MAX(itemDesc) as description,
            MAX(saleRate) as sale_rate,
            SUM(stoQty) as sto_qty,
            MAX(department) as department,
            MAX(category) as category,
            MAX(subCategory) as sub_category,
            MAX(stoNo) as sto_no,
            MAX(stoDate) as sto_date
        ')
        ->groupBy('item_code')
        ->first();

    if (!$row) {
        return response()->json([
            'status'  => 'error',
            'message' => "Item {$itemCode} not found in this document"
        ], 404);
    }

    return response()->json([
        'status' => 'success',
        'item'   => [
            'item_code'    => $row->item_code,
            'item_name'    => $row->item_name,
            'description'  => $row->description,
            'sale_rate'    => $row->sale_rate,
            'sto_qty'      => (int)$row->sto_qty,
            'department'   => $row->department,
            'category'     => $row->category,
            'sub_category' => $row->sub_category,
            'branch_code'  => $v['branch_code'],
            'sto_no'       => $row->sto_no,
            'sto_date'     => $row->sto_date,
        ]
    ]);
}

    // ─────────────────────────────────────────────────────────────────────────
    // Stats — by doc_no (sum across all STOs in that doc)
    // ─────────────────────────────────────────────────────────────────────────
    public function getStoStats(Request $request)
    {
        $branchCode = $request->input('branch_code');
        $docNo      = $request->input('doc_no');
        $stoNo      = $request->input('sto_no'); 

        if ($docNo) {
            // Get all sto_nos for this doc_no
            $stoNos = DB::table('m99_inventory_user')
                ->where('doc_no', $docNo)
                ->where('branchCode', $branchCode)
                ->pluck('sto_no')
                ->toArray();

            if (empty($stoNos)) {
                return response()->json(['scanned_qty' => 0, 'scanned_skus' => 0,
                    'sto_qty' => 0, 'sto_skus' => 0]);
            }

            $scannedQty = DB::table('m99_inventory')
                ->where('i_BranchCode', $branchCode)
                ->whereIn('i_StoNo',    $stoNos)
                ->where('inv_status',   '0')
                ->where('itemStatus',   '!=', 'cancelled')
                ->sum('phyQty');

            $scannedSkus = DB::table('m99_inventory')
                ->where('i_BranchCode', $branchCode)
                ->whereIn('i_StoNo',    $stoNos)
                ->where('inv_status',   '0')
                ->where('itemStatus',   '!=', 'cancelled')
                ->distinct()
                ->count('itemCode');

            $stoQty = DB::table('stock_inward')
                ->where('doc_no',     $docNo)
                ->where('branchCode', $branchCode)
                ->sum('stoQty');

            $stoSkus = DB::table('stock_inward')
                ->where('doc_no',     $docNo)
                ->where('branchCode', $branchCode)
                ->distinct()
                ->count('item_code');

            return response()->json([
                'scanned_qty'  => (int)$scannedQty,
                'scanned_skus' => (int)$scannedSkus,
                'sto_qty'      => (int)$stoQty,
                'sto_skus'     => (int)$stoSkus,
            ]);
        }

        // ── Legacy: single sto_no ─────────────────────────────────────────────
        if (!$branchCode || !$stoNo) {
            return response()->json(['scanned_qty' => 0, 'scanned_skus' => 0]);
        }

        $scannedQty = DB::table('m99_inventory')
            ->where('i_BranchCode', $branchCode)
            ->where('i_StoNo',      $stoNo)
            ->where('inv_status',   '0')
            ->where('itemStatus',   '!=', 'cancelled')
            ->sum('phyQty');

        $scannedSkus = DB::table('m99_inventory')
            ->where('i_BranchCode', $branchCode)
            ->where('i_StoNo',      $stoNo)
            ->where('inv_status',   '0')
            ->where('itemStatus',   '!=', 'cancelled')
            ->distinct()
            ->count('itemCode');

        return response()->json([
            'scanned_qty'  => (int)$scannedQty,
            'scanned_skus' => (int)$scannedSkus,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Scanned items — by doc_no (fetches across all STOs in doc)
    // ─────────────────────────────────────────────────────────────────────────
    public function getScannedItems(Request $request)
    {
        $branchCode = $request->input('branch_code');
        $docNo      = $request->input('doc_no');
        $stoNo      = $request->input('sto_no');

        if ($docNo) {
            $stoNos = DB::table('m99_inventory_user')
                ->where('doc_no',     $docNo)
                ->where('branchCode', $branchCode)
                ->pluck('sto_no')
                ->toArray();

            if (empty($stoNos)) {
                return response()->json(['status' => 'success', 'data' => []]);
            }

            $items = DB::table('m99_inventory')
                ->where('i_BranchCode', $branchCode)
                ->whereIn('i_StoNo',    $stoNos)
                ->where('inv_status',   '0')
                ->orderBy('id', 'desc')
                ->get();

            return response()->json(['status' => 'success', 'data' => $items]);
        }

        // Legacy
        if (!$branchCode || !$stoNo) {
            return response()->json(['status' => 'error', 'message' => 'branch_code and doc_no (or sto_no) required'], 422);
        }

        $items = DB::table('m99_inventory')
            ->where('i_BranchCode', $branchCode)
            ->where('i_StoNo',      $stoNo)
            ->where('inv_status',   '0')
            ->orderBy('id', 'desc')
            ->limit(5)
            ->get();

        return response()->json(['status' => 'success', 'data' => $items]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    public function cancelItem(Request $request)
    {
        $v = $request->validate([
            'id'      => 'required|integer',
            'remarks' => 'required|string',
        ]);

        $item = DB::table('m99_inventory')
            ->where('id', $v['id'])
            ->where('inv_status', '0')
            ->first();

        if (!$item) return response()->json(['status' => 'error', 'message' => 'Item not found.'], 404);
        if ($item->itemStatus === 'cancelled') return response()->json(['status' => 'error', 'message' => 'Already cancelled.'], 422);

        DB::table('m99_inventory')->where('id', $v['id'])->update([
            'itemStatus' => 'cancelled',
            'remarks'    => $v['remarks'],
        ]);

        return response()->json(['status' => 'success', 'message' => 'Item cancelled.']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    public function updatePhyQty(Request $request)
    {
        $v = $request->validate([
            'id'      => 'required|integer',
            'phy_qty' => 'required|integer|min:1',
        ]);

        $item = DB::table('m99_inventory')->where('id', $v['id'])->first();
        if (!$item)                          return response()->json(['status' => 'error', 'message' => 'Item not found.'], 404);
        if ($item->itemStatus === 'cancelled') return response()->json(['status' => 'error', 'message' => 'Cannot update cancelled item.'], 422);

        DB::table('m99_inventory')->where('id', $v['id'])->update([
            'phyQty' => $v['phy_qty'],
            'diff'   => $v['phy_qty'] - $item->sysQty,
            'date'   => now(),
        ]);

        return response()->json(['status' => 'success', 'message' => 'Quantity updated.', 'new_qty' => $v['phy_qty']]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    public function insertDuplicateItem(Request $request)
{
    $v = $request->validate([
        'item_code'    => 'required|string',
        'branch_code'  => 'required',
        'sto_no'       => 'nullable|string',
        'sto_date'     => 'nullable|string',
        'sale_rate'    => 'required|numeric',
        'phy_qty'      => 'required|integer|min:1',
        'department'   => 'nullable|string',
        'category'     => 'nullable|string',
        'sub_category' => 'nullable|string',
        'description'  => 'nullable|string',
        'item_name'    => 'nullable|string',
        'user_id'      => 'required',
        'user_group'   => 'required',
        'branch_name'  => 'required|string',
        'box_no'       => 'nullable|string',
        'doc_no'       => 'required|string',
    ]);

    \Log::info('insertDuplicateItem called', $v);

    $itemCode = strtoupper($v['item_code']);

    // Get sto_qty from stock_inward
    $stock = DB::table('stock_inward')
        ->where('doc_no', $v['doc_no'])
        ->where('branchCode', $v['branch_code'])
        ->where('item_code', $itemCode)
        ->selectRaw('SUM(stoQty) as sto_qty, MAX(stoNo) as sto_no, MAX(stoDate) as sto_date')
        ->first();

    $sysQty = $stock ? (int)$stock->sto_qty : 0;
    $stoNo = $stock->sto_no ?? $v['sto_no'];
    $stoDate = $stock->sto_date ?? $v['sto_date'];

    $id = DB::table('m99_inventory')->insertGetId([
        'doc_no'        => $v['doc_no'],
        'boxNo'         => $v['box_no'] ?? '0',
        'itemCode'      => $itemCode,
        'saleRate'      => $v['sale_rate'],
        'phyQty'        => $v['phy_qty'],
        'sysQty'        => $sysQty,
        'diff'          => $v['phy_qty'] - $sysQty,
        'date'          => now(),
        'i_branchName'  => $v['branch_name'],
        'i_BranchCode'  => $v['branch_code'],
        'i_StoNo'       => $stoNo,
        'i_StoDate'     => $stoDate,
        'i_department'  => $v['department'] ?? '',
        'i_category'    => $v['category'] ?? '',
        'i_subCategory' => $v['sub_category'] ?? '',
        'i_description' => $v['description'] ?? '',
        'i_itemname'    => $v['item_name'] ?? '',
        'userId'        => $v['user_id'],
        'userGroup'     => $v['user_group'],
        'itemStatus'    => 'scanned',
        'form_type'     => '1',
        'session_id'    => session_id() ?: uniqid(),
        'ip_address'    => request()->ip(),
        'inv_status'    => '0',
    ]);

    return response()->json([
        'status' => 'success',
        'message' => 'Duplicate item inserted successfully',
        'inserted_id' => $id
    ]);
}
public function getItemHistory(Request $request)
{
    $v = $request->validate([
        'branch_code' => 'required|string',
        'doc_no'      => 'required|string',
        'item_code'   => 'required|string',
    ]);

    $branchCode = $v['branch_code'];
    $docNo      = $v['doc_no'];
    $itemCode   = strtoupper($v['item_code']);

    $stoNos = DB::table('m99_inventory_user')
        ->where('doc_no', $docNo)
        ->where('branchCode', $branchCode)
        ->pluck('sto_no')
        ->toArray();

    if (empty($stoNos)) {
        return response()->json(['status' => 'success', 'data' => []]);
    }

    $items = DB::table('m99_inventory')
        ->where('i_BranchCode', $branchCode)
        ->whereIn('i_StoNo', $stoNos)
        ->where('itemCode', $itemCode)
        ->where('inv_status', '0')
        ->orderBy('id', 'desc')
        ->get();

    return response()->json([
        'status' => 'success',
        'data'   => $items,
        'count'  => count($items)
    ]);
}
public function getDocSummary(Request $request)
{
    $v = $request->validate([
        'branch_code' => 'required|string',
        'doc_no'      => 'required|string',
    ]);

    $branchCode = $v['branch_code'];
    $docNo = $v['doc_no'];

    // Get all STOs for this doc
    $stoNos = DB::table('m99_inventory_user')
        ->where('doc_no', $docNo)
        ->where('branchCode', $branchCode)
        ->get(['sto_no', 'sto_date']);

    $stoSummary = [];
    $allStoItems = [];
    $scannedItemCodes = [];

    foreach ($stoNos as $sto) {
        // Get items from stock_inward for this STO
        $items = DB::table('stock_inward')
            ->where('doc_no', $docNo)
            ->where('branchCode', $branchCode)
            ->where('stoNo', $sto->sto_no)
            ->select('item_code', 'itemName as item_name', 'itemDesc as description', 
                    'saleRate as sale_rate', 'stoQty as sto_qty', 'department', 'category')
            ->get();

        foreach ($items as $item) {
            $allStoItems[$item->item_code] = [
                'item_code' => $item->item_code,
                'item_name' => $item->item_name,
                'description' => $item->description,
                'sale_rate' => $item->sale_rate,
                'sto_qty' => $item->sto_qty,
                'sto_no' => $sto->sto_no,
                'sto_date' => $sto->sto_date,
                'department' => $item->department,
                'category' => $item->category,
            ];
        }

        // Get scanned items for this STO (sirf scanned status, cancelled ignore)
        $scannedQty = DB::table('m99_inventory')
            ->where('doc_no', $docNo)
            ->where('i_BranchCode', $branchCode)
            ->where('i_StoNo', $sto->sto_no)
            ->where('inv_status', '0')
            ->where('itemStatus', 'scanned')
            ->sum('phyQty');

        // Get scanned item codes for this STO
        $scannedCodes = DB::table('m99_inventory')
            ->where('doc_no', $docNo)
            ->where('i_BranchCode', $branchCode)
            ->where('i_StoNo', $sto->sto_no)
            ->where('inv_status', '0')
            ->where('itemStatus', 'scanned')
            ->distinct()
            ->pluck('itemCode')
            ->map(fn($code) => strtoupper($code))
            ->toArray();
        
        $scannedItemCodes = array_merge($scannedItemCodes, $scannedCodes);

        $stoSummary[] = [
            'sto_no' => $sto->sto_no,
            'sto_date' => $sto->sto_date,
            'sto_qty' => DB::table('stock_inward')
                ->where('doc_no', $docNo)
                ->where('branchCode', $branchCode)
                ->where('stoNo', $sto->sto_no)
                ->sum('stoQty'),
            'scanned_qty' => $scannedQty,
            'variance' => DB::table('stock_inward')
                ->where('doc_no', $docNo)
                ->where('branchCode', $branchCode)
                ->where('stoNo', $sto->sto_no)
                ->sum('stoQty') - $scannedQty,
        ];
    }

    // ✅ Sirf wo items jo scanned nahi hue (pending)
    $notScanned = [];
    foreach ($allStoItems as $item) {
        // Check if item code is NOT in scanned list
        if (!in_array(strtoupper($item['item_code']), array_map('strtoupper', $scannedItemCodes))) {
            $notScanned[] = [
                'item_code' => $item['item_code'],
                'item_name' => $item['item_name'],
                'description' => $item['description'],
                'sale_rate' => $item['sale_rate'],
                'sto_qty' => $item['sto_qty'],
                'pending_qty' => $item['sto_qty'],
                'department' => $item['department'] ?? '',
                'category' => $item['category'] ?? '',
            ];
        }
    }

    \Log::info('Doc Summary', [
        'doc_no' => $docNo,
        'total_sto_items' => count($allStoItems),
        'scanned_items' => count($scannedItemCodes),
        'not_scanned' => count($notScanned)
    ]);

    return response()->json([
        'status' => 'success',
        'sto_summary' => $stoSummary,
        'not_scanned' => $notScanned
    ]);
}
public function insertZeroItems(Request $request)
{
    $v = $request->validate([
        'branch_code' => 'required|string',
        'doc_no'      => 'required|string',
        'item_codes'  => 'required|array|min:1',
    ]);

    $user   = auth()->user();
    $branch = \DB::table('branches')->where('branch_code', $v['branch_code'])->first();

    $inserted = 0;
    foreach ($v['item_codes'] as $itemCode) {
        $itemCode = strtoupper(trim($itemCode));

        $exists = DB::table('m99_inventory')
            ->where('doc_no',      $v['doc_no'])
            ->where('itemCode',    $itemCode)
            ->where('i_BranchCode',$v['branch_code'])
            ->where('inv_status',  '0')
            ->where('itemStatus',  '!=', 'cancelled')
            ->exists();

        if ($exists) continue;

        $stock = DB::table('stock_inward')
            ->where('doc_no',     $v['doc_no'])
            ->where('branchCode', $v['branch_code'])
            ->where('item_code',  $itemCode)
            ->selectRaw('MAX(itemName) as item_name, MAX(itemDesc) as description,
                         MAX(saleRate) as sale_rate, SUM(stoQty) as sto_qty,
                         MAX(department) as department, MAX(category) as category,
                         MAX(subCategory) as sub_category, MAX(stoNo) as sto_no,
                         MAX(stoDate) as sto_date')
            ->first();

        if (!$stock) continue;

        DB::table('m99_inventory')->insert([
            'doc_no'        => $v['doc_no'],
            'boxNo'         => '0',
            'itemCode'      => $itemCode,
            'saleRate'      => $stock->sale_rate,
            'phyQty'        => 0,             
            'sysQty'        => (int)$stock->sto_qty,
            'diff'          => -(int)$stock->sto_qty,
            'date'          => now()->format('Y-m-d H:i:s'),
            'i_branchName'  => $branch->branch_name ?? $v['branch_code'],
            'i_BranchCode'  => $v['branch_code'],
            'i_StoNo'       => $stock->sto_no,
            'i_StoDate'     => $stock->sto_date,
            'i_department'  => $stock->department ?? '',
            'i_category'    => $stock->category ?? '',
            'i_subCategory' => $stock->sub_category ?? '',
            'i_description' => $stock->description ?? '',
            'i_itemname'    => $stock->item_name ?? '',
            'userId'        => $user?->id ?? 0,
            'userGroup'     => $v['branch_code'],
            'itemStatus'    => 'scanned',
            'form_type'     => '1',
            'session_id'    => uniqid(),
            'ip_address'    => request()->ip(),
            'inv_status'    => '0',
        ]);
        $inserted++;
    }

    return response()->json([
        'status'   => 'success',
        'message'  => "{$inserted} item(s) marked as zero",
        'inserted' => $inserted,
    ]);
}
public function submitSto(Request $request)
{
    \Log::info('submitSto called', $request->all());
    
    $v = $request->validate([
        'branch_code' => 'required|string',
        'doc_no'      => 'required|string',
        'user_id'     => 'required',
    ]);

    $branchCode = $v['branch_code'];
    $docNo = $v['doc_no'];

    $stoNos = DB::table('m99_inventory_user')
        ->where('doc_no', $docNo)
        ->where('branchCode', $branchCode)
        ->pluck('sto_no')
        ->toArray();

    if (empty($stoNos)) {
        return response()->json([
            'status' => 'error',
            'message' => 'No STOs found for this document'
        ], 404);
    }

    $allItems = DB::table('stock_inward')
        ->where('doc_no', $docNo)
        ->where('branchCode', $branchCode)
        ->pluck('item_code')
        ->toArray();

    $scannedItems = DB::table('m99_inventory')
        ->where('doc_no', $docNo)
        ->where('i_BranchCode', $branchCode)
        ->where('inv_status', '0')
        ->where('itemStatus', 'scanned')
        ->pluck('itemCode')
        ->toArray();

    $pendingItems = array_diff($allItems, $scannedItems);

    if (!empty($pendingItems)) {
        return response()->json([
            'status' => 'error',
            'message' => 'Cannot submit STO. ' . count($pendingItems) . ' item(s) pending.',
            'pending_count' => count($pendingItems)
        ], 422);
    }

    DB::table('m99_inventory_user')
        ->where('doc_no', $docNo)
        ->where('branchCode', $branchCode)
        ->update([
            'status' => 1,
            'inventory_status' => 1,
            'submission_on' => now(),
        ]);

    DB::table('m99_inventory')
        ->where('doc_no', $docNo)
        ->where('i_BranchCode', $branchCode)
        ->where('inv_status', '0')
        ->update([
            'inv_status' => '1',
        ]);

    return response()->json([
        'status' => 'success',
        'message' => 'STO submitted successfully!',
        'doc_no' => $docNo
    ]);
}
public function validateDocAccess(Request $request)
{
    $v = $request->validate([
        'branch_code' => 'required|string',
        'doc_no'      => 'required|string',
        'user_id'     => 'required',
    ]);

    $branchCode = $v['branch_code'];
    $docNo = $v['doc_no'];
    $userId = $v['user_id'];

    $stoEntry = DB::table('m99_inventory_user')
        ->where('doc_no', $docNo)
        ->where('branchCode', $branchCode)
        ->where('status', 0)
        ->where('inventory_status', 0)
        ->first();

    if (!$stoEntry) {
        return response()->json([
            'status' => 'error',
            'message' => 'Document not found'
        ], 404);
    }

    if ($stoEntry->userid != $userId) {
        return response()->json([
            'status' => 'error',
            'message' => 'You are not authorized to access this document. This STO was created by another user.'
        ], 403);
    }

    return response()->json([
        'status' => 'success',
        'message' => 'Access granted',
        'data' => [
            'doc_no' => $docNo,
            'branch_code' => $branchCode,
            'user_id' => $stoEntry->userid
        ]
    ]);
}
public function getSubmittedStos(Request $request)
{
    $v = $request->validate([
        'branch_code' => 'required|string',
        'user_id'     => 'required',
    ]);

    $stos = DB::table('m99_inventory_user')
        ->where('branchCode', $v['branch_code'])
        ->where('userid', $v['user_id'])
        ->where('status', 1)
        ->where('inventory_status', 1)
        ->select('doc_no', 'submission_on')
        ->selectRaw('COUNT(DISTINCT sto_no) as sto_count')
        ->selectRaw('GROUP_CONCAT(DISTINCT sto_no ORDER BY sto_no SEPARATOR ", ") as sto_numbers')
        ->groupBy('doc_no', 'submission_on')
        ->orderBy('submission_on', 'desc')
        ->get();

    return response()->json([
        'status' => 'success',
        'data' => $stos
    ]);
}

public function getScannedReport(Request $request)
{
    $v = $request->validate([
        'branch_code' => 'required|string',
        'doc_no'      => 'required|string',
    ]);

    $items = DB::table('m99_inventory')
        ->where('doc_no', $v['doc_no'])
        ->where('i_BranchCode', $v['branch_code'])
        ->where('inv_status', '1')
        ->select(
            'id',
            'boxNo as box_no',
            'itemCode as item_code',
            'saleRate as sale_rate',
            'phyQty as phy_qty',
            'sysQty as sto_qty',
            'diff as variance',
            'i_branchName as branch_name',
            'i_description as item_desc',
            'i_itemname as item_name',
            'i_department as department',
            'i_category as category'
        )
        ->orderBy('id', 'desc')
        ->get();

    foreach ($items as $item) {
        $item->variance_type = $item->variance > 0 ? 'SHORT' : ($item->variance < 0 ? 'EXCESS' : 'NO VARIANCE');
    }

    return response()->json([
        'status' => 'success',
        'data' => $items,
        'count' => count($items)
    ]);
}
public function getVarianceCancelledReport(Request $request)
{
    $v = $request->validate([
        'branch_code' => 'required|string',
        'doc_no'      => 'required|string',
    ]);

    $branchCode = $v['branch_code'];
    $docNo = $v['doc_no'];

    $stoNos = DB::table('m99_inventory_user')
        ->where('doc_no', $docNo)
        ->where('branchCode', $branchCode)
        ->pluck('sto_no')
        ->toArray();

    if (empty($stoNos)) {
        return response()->json([
            'status' => 'success',
            'variance_data' => [],
            'cancelled_data' => []
        ]);
    }

    $varianceData = DB::table('m99_inventory')
        ->where('doc_no', $docNo)
        ->where('i_BranchCode', $branchCode)
        ->whereIn('i_StoNo', $stoNos)
        ->where('inv_status', '1')
        ->where('itemStatus', 'scanned')
        ->where('diff', '!=', 0)
        ->select(
            'id',
            'i_branchName as branch_name',
            'itemCode as item_code',
            'saleRate as sale_rate',
            'phyQty as phy_qty',
            'sysQty as sto_qty',
            'diff as variance',
            'boxNo as box_no',
            'i_description as item_desc',
            'i_itemname as item_name',
            'i_department as department',
            'i_category as category',
            'i_subCategory as sub_category',
            'date as date_time'
        )
        ->orderBy('id', 'desc')
        ->get();

    $srNo = 1;
    foreach ($varianceData as $item) {
        $item->sr_no = $srNo++;
        $item->variance_type = $item->variance > 0 ? "SHORT" : "EXCESS";
    }

    $cancelledData = DB::table('m99_inventory')
        ->where('doc_no', $docNo)
        ->where('i_BranchCode', $branchCode)
        ->whereIn('i_StoNo', $stoNos)
        ->where('inv_status', '1')
        ->where('itemStatus', 'cancelled')
        ->select(
            'id',
            'i_branchName as branch_name',
            'itemCode as item_code',
            'saleRate as sale_rate',
            'phyQty as phy_qty',
            'boxNo as box_no',
            'i_description as item_desc',
            'i_itemname as item_name',
            'i_department as department',
            'i_category as category',
            'i_subCategory as sub_category',
            'date as date_time',
            'i_StoNo as sto_no',
            'i_StoDate as sto_date'
        )
        ->orderBy('id', 'desc')
        ->get();

    $srNo2 = 1;
    foreach ($cancelledData as $item) {
        $item->sr_no = $srNo2++;
    }

    return response()->json([
        'status' => 'success',
        'variance_data' => $varianceData,
        'cancelled_data' => $cancelledData
    ]);
}
public function submitBox(Request $request)
{
    \Log::info('submitBox called', $request->all());
    
    try {
        $v = $request->validate([
            'branch_code' => 'required|string',
            'doc_no'      => 'required|string',
            'box_no'      => 'required|string',
            'user_id'     => 'required|string',  
        ]);

        $branchCode = $v['branch_code'];
        $docNo = $v['doc_no'];
        $boxNo = $v['box_no'];
        $userId = $v['user_id'];

        $alreadyExists = DB::table('sto_boxes')
            ->where('doc_no', $docNo)
            ->where('branch_code', $branchCode)
            ->where('box_no', $boxNo)
            ->where('status', 'submitted')
            ->exists();

        if ($alreadyExists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Box ' . $boxNo . ' is already submitted'
            ], 422);
        }

        DB::table('sto_boxes')->updateOrInsert(
            [
                'doc_no' => $docNo,
                'branch_code' => $branchCode,
                'box_no' => $boxNo
            ],
            [
                'status' => 'submitted',
                'userid' => $userId,  
                'submitted_at' => now(),
                'updated_at' => now(),
                'created_at' => now() 
            ]
        );

        \Log::info("Box {$boxNo} submitted successfully for doc {$docNo} by user {$userId}");

        return response()->json([
            'status' => 'success',
            'message' => "Box {$boxNo} submitted successfully!",
            'box_no' => $boxNo
        ]);

    } catch (\Exception $e) {
        \Log::error('Submit box error: ' . $e->getMessage());
        return response()->json([
            'status' => 'error',
            'message' => 'Failed to submit box: ' . $e->getMessage()
        ], 500);
    }
}

public function getSubmittedBoxes(Request $request)
{
    try {
        $v = $request->validate([
            'branch_code' => 'required|string',
            'doc_no' => 'required|string',
            'user_id' => 'nullable|string', 
        ]);

        $branchCode = $v['branch_code'];
        $docNo = $v['doc_no'];

        $query = DB::table('sto_boxes')
            ->where('doc_no', $docNo)
            ->where('branch_code', $branchCode)
            ->where('status', 'submitted');
        
        if (!empty($v['user_id'])) {
            $query->where('userid', $v['user_id']);
        }
        
        $submittedBoxes = $query->pluck('box_no')->toArray();

        return response()->json([
            'status' => 'success',
            'boxes' => $submittedBoxes
        ]);

    } catch (\Exception $e) {
        \Log::error('Get submitted boxes error: ' . $e->getMessage());
        return response()->json([
            'status' => 'error',
            'message' => 'Failed to get submitted boxes',
            'boxes' => []
        ], 500);
    }
}

public function unsubmitBox(Request $request)
{
    try {
        $v = $request->validate([
            'branch_code' => 'required|string',
            'doc_no' => 'required|string',
            'box_no' => 'required|string',
            'user_id' => 'required|string', 
        ]);

        $branchCode = $v['branch_code'];
        $docNo = $v['doc_no'];
        $boxNo = $v['box_no'];
        $userId = $v['user_id'];

        $box = DB::table('sto_boxes')
            ->where('doc_no', $docNo)
            ->where('branch_code', $branchCode)
            ->where('box_no', $boxNo)
            ->where('status', 'submitted')
            ->first();

        if (!$box) {
            return response()->json([
                'status' => 'error',
                'message' => 'Box not found or not submitted'
            ], 404);
        }

        if ($box->userid != $userId) {
            return response()->json([
                'status' => 'error',
                'message' => 'You can only unsubmit boxes that you submitted'
            ], 403);
        }

        DB::table('sto_boxes')
            ->where('doc_no', $docNo)
            ->where('branch_code', $branchCode)
            ->where('box_no', $boxNo)
            ->delete(); 

        \Log::info("Box {$boxNo} unsubmitted for doc {$docNo} by user {$userId}");

        return response()->json([
            'status' => 'success',
            'message' => "Box {$boxNo} unsubmitted successfully!"
        ]);

    } catch (\Exception $e) {
        \Log::error('Unsubmit box error: ' . $e->getMessage());
        return response()->json([
            'status' => 'error',
            'message' => 'Failed to unsubmit box: ' . $e->getMessage()
        ], 500);
    }
}
}
