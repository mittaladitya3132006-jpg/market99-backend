<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Models\Branch;

class BranchController extends Controller
{
    /*
    |------------------------------------------------------------
    | Get all active branches
    |------------------------------------------------------------
    */
    public function index()
    {
        $branches = DB::table('branches')
            ->select('id', 'branch_code', 'branch_name')
            ->where('is_active', 1)
            ->orderBy('branch_name')
            ->get();

        return response()->json($branches);
    }

    /*
    |------------------------------------------------------------
    | POS Bootstrap API
    |------------------------------------------------------------
    | Returns full branch master for logged in user
    */
    public function bootstrap(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'User not authenticated'
            ], 401);
        }

        /* Get user's branch */
        $branchCode = DB::table('user_branch_roles')
            ->where('user_id', $user->id)
            ->value('branch_code');

        if (!$branchCode) {
            return response()->json([
                'message' => 'Branch not mapped'
            ], 404);
        }

        /* Fetch full branch master */
        $branch = DB::table('branches')
            ->select(
                'id',
                'branch_code',
                'branch_name',
                'short_name',
                'wh_store_code',
                'state',
                'gst_state_code',
                'city',
                'pin_code',
                'store_grade',
                'tax_region',
                'gst_number',
                'gst_date',
                'accnt_name',
                'accnt_user_code',
                'branch_phone_number',
                'mobile_no',
                'address',
                'opn_date',
                'cls_date',
                'is_active',
                'pos_totp_required',
                'created_at',
                'updated_at'
            )
            ->where('branch_code', $branchCode)
            ->first();

        if (!$branch) {
            return response()->json([
                'message' => 'Branch not found'
            ], 404);
        }

        return response()->json($branch);
    }
        public function getByCode($code)
        {
            $branch = DB::table('branches')
                ->where('branch_code', $code)
                ->first();

            if (!$branch) {
                return response()->json([
                    'status' => false,
                    'message' => 'Branch not found'
                ]);
            }

            return response()->json([
                'status' => true,
                'data' => $branch
            ]);
        }
}