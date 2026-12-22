<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;


class SchemeOfferController extends Controller
{
    private const TABLE = 'm99_reg_offer';

    
    public function index(Request $request): JsonResponse
    {
        $query = DB::table(self::TABLE);

        if ($request->filled('group_name')) {
            $query->whereRaw('UPPER(TRIM(group_name)) = ?', [strtoupper(trim($request->group_name))]);
        }
        if ($request->filled('item_code')) {
            $query->where('itm_code', $request->item_code);
        }
        if ($request->filled('schm_type')) {
            $query->where('schm_type', $request->schm_type);
        }
        if ($request->filled('schm_camp_grp')) {
            $query->where('schm_camp_grp', $request->schm_camp_grp);
        }
        if ($request->filled('branch_code')) {
            $query->where('branch_code', $request->branch_code);
        }
        if ($request->boolean('active_only')) {
            $query->where('regStatus', 'active');
        }

        $rows = $query->orderBy('group_name')->orderBy('itm_code')->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }


    public function distinctCampaignGroups(): JsonResponse
    {
        $rows = DB::table(self::TABLE)
            ->whereIn('schm_type', [4, 5])
            ->whereNotNull('schm_camp_grp')
            ->where('schm_camp_grp', '!=', '')
            ->where('regStatus', 'active')
            ->select('schm_type', 'schm_camp_grp')
            ->distinct()
            ->orderBy('schm_type')
            ->orderBy('schm_camp_grp')
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function groups(): JsonResponse
    {
        $groups = DB::table(self::TABLE)
            ->whereNotNull('group_name')
            ->where('group_name', '!=', '')
            ->where('regStatus', 'active')
            ->select('group_name')
            ->selectRaw('COUNT(*) as item_count')
            ->selectRaw('MIN(schm_type) as schm_type')
            ->selectRaw('MIN(schm_camp_grp) as scheme_text')
            ->groupBy('group_name')
            ->orderBy('group_name')
            ->get();

        return response()->json(['success' => true, 'data' => $groups]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateScheme($request);
        if ($validated instanceof JsonResponse) return $validated;

        $id = DB::table(self::TABLE)->insertGetId([
            'schm_type'     => $validated['schm_type'],
            'schm_camp_nm'  => $validated['schm_camp_nm'] ?? null,
            'schm_camp_grp' => $validated['schm_camp_grp'],
            'group_name'    => $validated['group_name'] ?? null,
            'itm_code'      => $validated['itm_code'],
            'branch_code'   => $validated['branch_code'] ?? null,
            'offerType'     => $validated['offerType'] ?? 1,
            'start_date'    => $validated['start_date'] ?? null,
            'end_date'      => $validated['end_date'] ?? null,
            'start_day'     => $validated['start_day'] ?? null,
            'end_day'       => $validated['end_day'] ?? null,
            'regStatus'     => 'active',
            'synced_at'     => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'Scheme created', 'data' => ['id' => $id]], 201);
    }

    public function addItemToGroup(Request $request, string $groupName): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'itm_code' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $itemCode = $request->input('itm_code');

        $itemRow = DB::table(self::TABLE)
            ->where('itm_code', $itemCode)
            ->where('regStatus', 'active')
            ->first();

        if (!$itemRow) {
            return response()->json([
                'success' => false,
                'message' => "No active scheme row found for item '{$itemCode}' — its row must exist before it can be added to a group",
            ], 404);
        }

        $groupMember = DB::table(self::TABLE)
            ->whereRaw('UPPER(TRIM(group_name)) = ?', [strtoupper(trim($groupName))])
            ->where('regStatus', 'active')
            ->first();

        if (!$groupMember) {
            return response()->json(['success' => false, 'message' => "Group '{$groupName}' not found or has no active items"], 404);
        }

        if (strtoupper(trim($itemRow->group_name ?? '')) === strtoupper(trim($groupName))) {
            return response()->json(['success' => false, 'message' => "Item '{$itemCode}' is already in this group"], 409);
        }

        DB::table(self::TABLE)
            ->where('id', $itemRow->id)
            ->update([
                'group_name'    => $groupMember->group_name,     // copied — not accepted from the request
                'schm_type'     => $groupMember->schm_type,      // copied — not accepted from the request
                'schm_camp_grp' => $groupMember->schm_camp_grp,  // copied — not accepted from the request
                'schm_camp_nm'  => $groupMember->schm_camp_nm,
                'synced_at'     => now(),
            ]);

        return response()->json([
            'success' => true,
            'message' => "Item '{$itemCode}' updated and added to group '{$groupMember->group_name}'",
            'data' => ['id' => $itemRow->id, 'schm_type' => $groupMember->schm_type, 'scheme_text' => $groupMember->schm_camp_grp],
        ]);
    }

    // PATCH /admin/schemes/{id}
    public function update(Request $request, int $id): JsonResponse
    {
        $row = DB::table(self::TABLE)->find($id);
        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Scheme not found'], 404);
        }

        // schm_type / schm_camp_grp / group_name intentionally not editable here —
        // changing them for one row without updating its group siblings recreates
        // the exact mismatch this controller exists to prevent. Deactivate + recreate instead.
        $updatable = $request->only([
            'branch_code', 'offerType', 'start_date', 'end_date', 'start_day', 'end_day', 'regStatus',
        ]);

        if (empty($updatable)) {
            return response()->json(['success' => false, 'message' => 'No updatable fields supplied'], 422);
        }

        DB::table(self::TABLE)->where('id', $id)->update($updatable + ['synced_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Scheme updated']);
    }

    // DELETE /admin/schemes/{id} — soft delete (deactivate), matches the regStatus convention
    public function destroy(int $id): JsonResponse
    {
        $row = DB::table(self::TABLE)->find($id);
        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Scheme not found'], 404);
        }

        DB::table(self::TABLE)->where('id', $id)->update(['regStatus' => 'inactive', 'synced_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Scheme deactivated']);
    }

    private function validateScheme(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'itm_code'      => 'required|string',
            'schm_type'     => 'required|integer|in:1,2,3,4,5,6',
            'schm_camp_grp' => 'required|string',
            'schm_camp_nm'  => 'nullable|string',
            'group_name'    => 'nullable|string',
            'branch_code'   => 'nullable|string',
            'offerType'     => 'nullable|integer',
            'start_date'    => 'nullable|date',
            'end_date'      => 'nullable|date|after_or_equal:start_date',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $data = $validator->validated();

        // Enforce that the scheme text actually matches its declared type —
        // schemeEngine.js's regexes expect exactly these shapes.
        $text = strtoupper($data['schm_camp_grp']);
        if ((int) $data['schm_type'] === 5 && !preg_match('/\d+\s*IN\s*\d+/', $text)) {
            return response()->json(['success' => false, 'message' => 'schm_type 5 requires scheme text like "3 IN 99"'], 422);
        }
        if ((int) $data['schm_type'] === 4 && !str_contains($text, 'BOGO') && !preg_match('/BUY\s*\d+\s*GET\s*\d+/', $text)) {
            return response()->json(['success' => false, 'message' => 'schm_type 4 requires scheme text like "BUY 2 GET 1" or "BOGO"'], 422);
        }

        return $data;
    }
}