<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OtpPolicyController extends Controller
{
    /**
     * Active actions list (DB driven)
     */
    private function getActiveActions()
    {
        return DB::table('otp_actions')
            ->where('is_active', 1)
            ->orderByRaw("COALESCE(module,'') ASC")
            ->orderBy('label')
            ->get();
    }

    /**
     * GET /api/otp/policies/meta
     * returns: actions + branches + branch override applied flag
     */
    public function meta()
    {
        $actions = $this->getActiveActions();

        $branches = DB::table('branches')
            ->select('branch_code', 'branch_name')
            ->orderBy('branch_code')
            ->get();

        // BRANCH scope rows: scope_id stores branch_code
        $overrideCounts = DB::table('otp_policies')
            ->where('scope_type', 'BRANCH')
            ->whereNotNull('scope_id')
            ->selectRaw('scope_id as branch_code, COUNT(*) as cnt')
            ->groupBy('scope_id')
            ->get()
            ->keyBy('branch_code');

        $branches = $branches->map(function ($b) use ($overrideCounts) {
            $cnt = (int) ($overrideCounts[$b->branch_code]->cnt ?? 0);

            return [
                'branch_code'    => $b->branch_code,
                'branch_name'    => $b->branch_name,
                'policy_applied' => $cnt > 0,
                'policy_rules'   => $cnt,
            ];
        });

        return response()->json([
            'success'  => true,
            'actions'  => $actions,
            'branches' => $branches,
        ]);
    }

    /**
     * GET /api/otp/policies/global
     * returns: all actions with global required/cooldown
     */
    public function global()
    {
        $actions = $this->getActiveActions();

        $rows = DB::table('otp_policies')
            ->where('scope_type', 'GLOBAL')
            ->whereNull('scope_id')
            ->get()
            ->keyBy('action_code');

        $out = [];

        foreach ($actions as $a) {
            $code = strtoupper(trim((string) $a->action_code));
            $r = $rows[$code] ?? null;

            $out[] = [
                'action_code'      => $code,
                'label'            => $a->label,
                'is_required'      => (bool) ($r->is_required ?? false),
                'cooldown_seconds' => $r->cooldown_seconds ?? null,
            ];
        }

        return response()->json([
            'success' => true,
            'rows' => $out,
        ]);
    }

    /**
     * POST /api/otp/policies/global
     * body: { rows: [{action_code,is_required,cooldown_seconds?}, ...] }
     */
    public function saveGlobal(Request $request)
    {
        $data = $request->validate([
            'rows' => ['required', 'array'],
            'rows.*.action_code' => ['required', 'string', 'max:50'],
            'rows.*.is_required' => ['required', 'boolean'],
            'rows.*.cooldown_seconds' => ['nullable', 'integer', 'min:0'],
        ]);

        $userId = $request->user()?->id;

        foreach ($data['rows'] as $r) {
            $code = strtoupper(trim((string) $r['action_code']));

            DB::table('otp_policies')->updateOrInsert(
                [
                    'scope_type'  => 'GLOBAL',
                    'scope_id'    => null,
                    'action_code' => $code,
                ],
                [
                    'is_required'      => (int) $r['is_required'],
                    'cooldown_seconds' => $r['cooldown_seconds'] ?? null,
                    'updated_by'       => $userId,
                    'updated_at'       => now(),
                    'created_at'       => now(),
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Global policies saved',
        ]);
    }

    /**
     * GET /api/otp/policies/branch/{branchCode}
     * returns: action list with override flag (row exists or not)
     *
     * Note:
     * For BRANCH scope, otp_policies.scope_id stores branch_code.
     */
    public function branch($branchCode)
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

        $actions = $this->getActiveActions();

        $rows = DB::table('otp_policies')
            ->where('scope_type', 'BRANCH')
            ->where('scope_id', $branchCode)
            ->get()
            ->keyBy('action_code');

        $out = [];

        foreach ($actions as $a) {
            $code = strtoupper(trim((string) $a->action_code));
            $r = $rows[$code] ?? null;

            $out[] = [
                'action_code'      => $code,
                'label'            => $a->label,
                'override'         => (bool) $r,
                'is_required'      => $r ? (bool) $r->is_required : false,
                'cooldown_seconds' => $r->cooldown_seconds ?? null,
            ];
        }

        return response()->json([
            'success' => true,
            'rows' => $out,
        ]);
    }

    /**
     * POST /api/otp/policies/branch/{branchCode}
     * body: { rows: [{action_code, override, is_required, cooldown_seconds?}, ...] }
     *
     * override=false => DELETE row (inherit global)
     * override=true  => UPSERT row
     *
     * Note:
     * For BRANCH scope, otp_policies.scope_id stores branch_code.
     */
    public function saveBranch(Request $request, $branchCode)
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
            'rows' => ['required', 'array'],
            'rows.*.action_code' => ['required', 'string', 'max:50'],
            'rows.*.override' => ['required', 'boolean'],
            'rows.*.is_required' => ['required', 'boolean'],
            'rows.*.cooldown_seconds' => ['nullable', 'integer', 'min:0'],
        ]);

        $userId = $request->user()?->id;

        foreach ($data['rows'] as $r) {
            $code = strtoupper(trim((string) $r['action_code']));

            if (!(bool) $r['override']) {
                DB::table('otp_policies')
                    ->where('scope_type', 'BRANCH')
                    ->where('scope_id', $branchCode)
                    ->where('action_code', $code)
                    ->delete();

                continue;
            }

            DB::table('otp_policies')->updateOrInsert(
                [
                    'scope_type'  => 'BRANCH',
                    'scope_id'    => $branchCode,
                    'action_code' => $code,
                ],
                [
                    'is_required'      => (int) $r['is_required'],
                    'cooldown_seconds' => $r['cooldown_seconds'] ?? null,
                    'updated_by'       => $userId,
                    'updated_at'       => now(),
                    'created_at'       => now(),
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Branch policies saved',
        ]);
    }
}
