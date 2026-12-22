<?php

namespace App\Http\Controllers\Pcm;

use App\Exceptions\PcmException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * S13: PCM ke apne masters ka CRUD. No deletes: deactivate instead.
 * Stores (branches) aur Users (users + roles) POS ke apne masters hain, yahan sirf dikhte hain, edit nahi hote.
 * Route par pehle se pcm.role:Super Admin,Admin guard hai.
 */
class MasterController extends PcmController
{
    private const READ_ONLY = ['stores', 'users'];

    private function def(string $master): array
    {
        $defs = [
            'expense-types' => ['table' => 'PCM_EXPENSE_TYPE', 'key' => 'EXPENSE_TYPE_ID', 'rules' => [
                'TYPE_CODE' => 'required|string|max:20', 'TYPE_NAME' => 'required|string|max:100',
                'ATTACHMENT_MANDATORY' => 'boolean', 'IS_ACTIVE' => 'boolean']],
            'ledger-map' => ['table' => 'PCM_LEDGER_MAP', 'key' => 'MAP_ID', 'rules' => [
                'EXPENSE_TYPE_ID' => 'required|integer', 'FUSION_ACCOUNT' => 'required|string|max:30',
                'EFFECTIVE_FROM' => 'required|date', 'IS_ACTIVE' => 'boolean']],
            'limits' => ['table' => 'PCM_LIMIT', 'key' => 'LIMIT_ID', 'rules' => [
                'STORE_ID' => 'nullable|integer|exists:branches,id|required_without:SIZE_CATEGORY',
                'SIZE_CATEGORY' => 'nullable|string|max:20|required_without:STORE_ID',
                'EXPENSE_TYPE_ID' => 'required|integer', 'DAILY_LIMIT' => 'nullable|numeric|min:0|required_unless:DAILY_MODE,NONE',
                'DAILY_MODE' => 'required|in:NONE,WARN,HARD', 'MONTHLY_LIMIT' => 'nullable|numeric|min:0']],
            'approver-map' => ['table' => 'PCM_APPROVER_MAP', 'key' => 'MAP_ID', 'rules' => [
                'STORE_ID' => 'required|integer|exists:branches,id', 'LEVEL_NO' => 'required|integer|between:1,4',
                'APPROVER_USER_ID' => 'required|integer|exists:users,id']],
            'approval-settings' => ['table' => 'PCM_APPROVAL_SETTING', 'key' => 'LEVEL_NO', 'update_only' => true, 'rules' => [
                'LEVEL_NAME' => 'required|string|max:30', 'PARTIAL_ALLOWED' => 'boolean', 'SLA_DAYS' => 'required|integer|between:1,15']],
            'cutover' => ['table' => 'PCM_CUTOVER_CALENDAR', 'key' => 'BILL_PERIOD', 'rules' => [
                'BILL_PERIOD' => 'required|regex:/^\d{4}-\d{2}$/', 'ENTRY_END_DATE' => 'required|date',
                'POSTING_END_DATE' => 'required|date|after_or_equal:ENTRY_END_DATE']],
            'settings' => ['table' => 'PCM_SETTING', 'key' => 'SETTING_KEY', 'update_only' => true, 'rules' => [
                'SETTING_VALUE' => 'required|string|max:400']],
        ];

        return $defs[$master] ?? throw PcmException::notFound('Unknown master');
    }

    private function assertWritable(string $master): void
    {
        if (in_array($master, self::READ_ONLY, true)) {
            throw new PcmException('READ_ONLY', 'Stores and users are maintained in POS, not in PCM');
        }
    }

    public function index(Request $request, string $master)
    {
        // POS ke stores: branches (Fin_Act_Code blank ya 0 wali rows, jaise ECOMMERCE, store nahi hain).
        if ($master === 'stores') {
            return $this->ok(DB::table('branches')
                ->whereRaw("NULLIF(LTRIM(RTRIM(CAST(Fin_Act_Code AS NVARCHAR(50)))), '') IS NOT NULL")
                ->whereRaw("LTRIM(RTRIM(CAST(Fin_Act_Code AS NVARCHAR(50)))) <> '0'")
                ->orderBy('id')
                ->get(['id as STORE_ID', 'branch_code as STORE_CODE', 'branch_name as STORE_NAME',
                    'Fin_Act_Code as FUSION_COST_CENTER', 'store_grade as SIZE_CATEGORY', 'is_active as IS_ACTIVE']));
        }

        // POS ke users aur unka role (roles.name jaisa hai waisa).
        if ($master === 'users') {
            return $this->ok(DB::table('users as u')
                ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
                ->orderBy('u.id')
                ->get(['u.id as USER_ID', 'u.user_uid as POS_USER_ID', 'u.name as USER_NAME', 'u.email as EMAIL',
                    'r.name as ROLE', 'u.is_active as IS_ACTIVE']));
        }

        $def = $this->def($master);

        return $this->ok(DB::table($def['table'])->orderBy($def['key'])->get());
    }

    public function store(Request $request, string $master)
    {
        $this->assertWritable($master);
        $def = $this->def($master);
        if (! empty($def['update_only'])) {
            throw new PcmException('UPDATE_ONLY', 'Rows of this master can only be updated');
        }
        $data = $request->validate($def['rules']);
        try {
            DB::table($def['table'])->insert($data);
        } catch (\Illuminate\Database\QueryException $e) {
            throw new PcmException('DUPLICATE', 'Duplicate or invalid record: ' . ($e->errorInfo[2] ?? ''));
        }

        return $this->ok(true, 201);
    }

    public function update(Request $request, string $master, string $id)
    {
        $this->assertWritable($master);
        $def = $this->def($master);
        $data = $request->validate(array_map(fn ($r) => str_replace('required|', 'sometimes|required|', $r), $def['rules']));
        $data['UPDATED_AT'] = now();
        $n = DB::table($def['table'])->where($def['key'], $id)->update($data);
        if (! $n) {
            throw PcmException::notFound();
        }

        return $this->ok(true);
    }
}