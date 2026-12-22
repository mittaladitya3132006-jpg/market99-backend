<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
class BranchOtpApproverController extends Controller
{
    // GET /api/otp/branch-approvers
    public function index()
    {
        $branches = DB::table('branches')
            ->select('branch_code', 'branch_name')
            ->orderBy('branch_code')
            ->get();

        $counts = DB::table('branch_otp_approvers')
            ->selectRaw('branch_code, COUNT(*) as total_count, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count')
            ->groupBy('branch_code')
            ->get()
            ->keyBy('branch_code');

        $rows = $branches->map(function ($b) use ($counts) {
            $row = $counts[$b->branch_code] ?? null;

            return [
                'branch_code'  => $b->branch_code,
                'branch_name'  => $b->branch_name,
                'total_count'  => (int) ($row->total_count ?? 0),
                'active_count' => (int) ($row->active_count ?? 0),
            ];
        });

        return response()->json([
            'success' => true,
            'rows' => $rows,
        ]);
    }

    // GET /api/otp/branch-approvers/{branchCode}
    public function show($branchCode)
    {
        $branchCode = (int) $branchCode;

        $branch = DB::table('branches')
            ->select('branch_code', 'branch_name')
            ->where('branch_code', $branchCode)
            ->first();

        if (!$branch) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid branch code',
            ], 404);
        }

        $rows = DB::table('branch_otp_approvers as a')
            ->join('users as u', 'u.id', '=', 'a.approver_user_id')
            ->where('a.branch_code', $branchCode)
            ->orderBy('a.priority')
            ->orderBy('a.id')
            ->select(
                'a.id',
                'a.branch_code',
                'a.approver_user_id as user_id',
                'a.priority',
                'a.is_active',
                'a.created_at',
                'a.updated_at',
                'u.name',
                'u.email'
            )
            ->get();

        return response()->json([
            'success' => true,
            'branch' => $branch,
            'rows' => $rows,
        ]);
    }

    // POST /api/otp/branch-approvers/{branchCode}/add
    // body: { approver_user_id, priority? }
    public function add(Request $request, $branchCode)
    {
        $branchCode = (int) $branchCode;

        $branchExists = DB::table('branches')
            ->where('branch_code', $branchCode)
            ->exists();

        if (!$branchExists) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid branch code',
            ], 404);
        }

        $data = $request->validate([
            'approver_user_id' => ['required', 'integer', 'exists:users,id'],
            'priority' => ['nullable', 'integer', 'min:1'],
        ]);

        $existing = DB::table('branch_otp_approvers')
            ->where('branch_code', $branchCode)
            ->where('approver_user_id', $data['approver_user_id'])
            ->first();

        if ($existing) {
            return response()->json([
                'success' => false,
                'message' => 'This user is already assigned to the selected branch.',
            ], 422);
        }

        $priority = $data['priority'] ?? (
            (int) DB::table('branch_otp_approvers')
                ->where('branch_code', $branchCode)
                ->max('priority') + 1
        );

        $id = DB::table('branch_otp_approvers')->insertGetId([
            'branch_code' => $branchCode,
            'approver_user_id' => (int) $data['approver_user_id'],
            'priority' => $priority,
            'is_active' => 1,
            'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
            'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Approver added successfully',
            'id' => $id,
        ]);
    }

    // POST /api/otp/branch-approvers/{id}/status
    // body: { is_active: 0|1 }
    public function updateStatus(Request $request, $id)
    {
        $id = (int) $id;

        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $row = DB::table('branch_otp_approvers')
            ->where('id', $id)
            ->first();

        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => 'Approver mapping not found',
            ], 404);
        }

        DB::table('branch_otp_approvers')
            ->where('id', $id)
            ->update([
                'is_active' => (int) $data['is_active'],
                'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);

        return response()->json([
            'success' => true,
            'message' => ((int) $data['is_active'] === 1)
                ? 'Approver activated successfully'
                : 'Approver deactivated successfully',
        ]);
    }

    // DELETE /api/otp/branch-approvers/{id}
    public function destroy($id)
    {
        $id = (int) $id;

        $row = DB::table('branch_otp_approvers')
            ->where('id', $id)
            ->first();

        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => 'Approver mapping not found',
            ], 404);
        }

        DB::table('branch_otp_approvers')
            ->where('id', $id)
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Approver removed successfully',
        ]);
    }
}
