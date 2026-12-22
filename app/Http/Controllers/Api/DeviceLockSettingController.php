<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeviceLockSettingController extends Controller
{
    private const FLAGS = [
        'can_force_terminate',
        'allow_multi_device',
        'bind_to_terminal',
        'can_manage_terminal_binding',
    ];

    private const BINDING_FLAGS = ['bind_to_terminal', 'can_manage_terminal_binding'];

    // ── Helpers ───────────────────────────────────────────────────────────

    private function flagsOf($row): array
    {
        $out = [];
        foreach (self::FLAGS as $f) {
            $out[$f] = (bool) ($row->$f ?? false);
        }
        return $out;
    }

    /**
     * Same hierarchy as login: user -> role -> global.
     * FAIL-CLOSED: error / missing setting -> false.
     */
    private function canManageBinding($user): bool
    {
        try {
            if (!$user) {
                return false;
            }

            $u = DB::table('user_device_lock_settings')
                ->where('user_id', $user->id)->whereNull('role_id')->first();
            if ($u !== null) {
                return (bool) $u->can_manage_terminal_binding;
            }

            if ($user->role_id) {
                $r = DB::table('user_device_lock_settings')
                    ->whereNull('user_id')->where('role_id', $user->role_id)->first();
                if ($r !== null) {
                    return (bool) $r->can_manage_terminal_binding;
                }
            }

            $g = DB::table('user_device_lock_settings')
                ->whereNull('user_id')->whereNull('role_id')->first();
            return $g ? (bool) $g->can_manage_terminal_binding : false;
        } catch (\Throwable $e) {
            Log::warning('[DeviceLock] manage-binding check failed (fail-closed)', ['error' => $e->getMessage()]);
            return false;
        }
    }

    // Terminal-binding flags need can_manage_terminal_binding on the caller
    private function guardBindingFlags(Request $request, array $data)
    {
        foreach (self::BINDING_FLAGS as $f) {
            if (array_key_exists($f, $data) && !$this->canManageBinding($request->user())) {
                return response()->json([
                    'message' => 'You are not allowed to change terminal binding settings.',
                    'code'    => 'FORBIDDEN',
                ], 403);
            }
        }
        return null;
    }

    /**
     * Update ONLY the flags that were sent. Missing flags are left untouched
     * (new row -> default false). created_at is set only on insert.
     */
    private function saveSetting(?int $userId, ?int $roleId, array $data): void
    {
        $values = [];
        foreach (self::FLAGS as $f) {
            if (array_key_exists($f, $data)) {
                $values[$f] = (bool) $data[$f];
            }
        }

        $q = DB::table('user_device_lock_settings');
        $userId === null ? $q->whereNull('user_id') : $q->where('user_id', $userId);
        $roleId === null ? $q->whereNull('role_id') : $q->where('role_id', $roleId);

        if ((clone $q)->exists()) {
            if ($values) {
                $q->update($values + ['updated_at' => now()]);
            }
            return;
        }

        DB::table('user_device_lock_settings')->insert(array_merge(
            [
                'user_id'                     => $userId,
                'role_id'                     => $roleId,
                'can_force_terminate'         => false,
                'allow_multi_device'          => false,
                'bind_to_terminal'            => false,
                'can_manage_terminal_binding' => false,
            ],
            $values,
            ['created_at' => now(), 'updated_at' => now()]
        ));
    }

    // ── GET /api/admin/device-lock/users ─────────────────────────────────
    public function users()
    {
        $users = DB::table('user_device_lock_settings as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->whereNotNull('s.user_id')
            ->whereNull('s.role_id')
            ->select(
                's.id',
                's.user_id',
                's.can_force_terminate',
                's.allow_multi_device',
                's.bind_to_terminal',
                's.can_manage_terminal_binding',
                'u.name',
                'u.email'
            )
            ->get()
            ->map(fn($row) => [
                'id'      => $row->id,
                'user_id' => $row->user_id,
                'name'    => $row->name,
                'email'   => $row->email,
            ] + $this->flagsOf($row));

        return response()->json($users);
    }

    // ── GET /api/admin/device-lock/roles ─────────────────────────────────
    public function roles()
    {
        $roles = DB::table('user_device_lock_settings as s')
            ->join('roles as r', 'r.id', '=', 's.role_id')
            ->whereNull('s.user_id')
            ->whereNotNull('s.role_id')
            ->select(
                's.id',
                's.role_id',
                's.can_force_terminate',
                's.allow_multi_device',
                's.bind_to_terminal',
                's.can_manage_terminal_binding',
                'r.name'
            )
            ->get()
            ->map(fn($row) => [
                'id'      => $row->id,
                'role_id' => $row->role_id,
                'name'    => $row->name,
            ] + $this->flagsOf($row));

        return response()->json($roles);
    }

    // ── GET /api/admin/device-lock/global ────────────────────────────────
    public function global()
    {
        $setting = DB::table('user_device_lock_settings')
            ->whereNull('user_id')
            ->whereNull('role_id')
            ->first();

        if (!$setting) {
            return response()->json(['id' => null] + array_fill_keys(self::FLAGS, false));
        }

        return response()->json(['id' => $setting->id] + $this->flagsOf($setting));
    }

    // ── PUT /api/admin/device-lock/global ────────────────────────────────
    public function updateGlobal(Request $request)
    {
        $data = $request->validate([
            'can_force_terminate'         => 'sometimes|boolean',
            'allow_multi_device'          => 'sometimes|boolean',
            'bind_to_terminal'            => 'sometimes|boolean',
            'can_manage_terminal_binding' => 'sometimes|boolean',
        ]);

        // Global manage-permission would give EVERY user access to terminal binding admin
        if (!empty($data['can_manage_terminal_binding'])) {
            return response()->json([
                'message' => 'Manage terminal binding cannot be enabled globally. Use Role-wise or User-wise.',
                'code'    => 'NOT_ALLOWED_GLOBAL',
            ], 422);
        }

        if ($deny = $this->guardBindingFlags($request, $data)) {
            return $deny;
        }

        $this->saveSetting(null, null, $data);

        return response()->json(['message' => 'Global setting updated']);
    }

    // ── POST /api/admin/device-lock/role ─────────────────────────────────
    public function upsertRole(Request $request)
    {
        $data = $request->validate([
            'role_id'                     => 'required|integer|exists:roles,id',
            'can_force_terminate'         => 'sometimes|boolean',
            'allow_multi_device'          => 'sometimes|boolean',
            'bind_to_terminal'            => 'sometimes|boolean',
            'can_manage_terminal_binding' => 'sometimes|boolean',
        ]);

        if ($deny = $this->guardBindingFlags($request, $data)) {
            return $deny;
        }

        $this->saveSetting(null, (int) $data['role_id'], $data);

        return response()->json(['message' => 'Role setting saved']);
    }

    // ── POST /api/admin/device-lock/user ─────────────────────────────────
    public function upsertUser(Request $request)
    {
        $data = $request->validate([
            'user_id'                     => 'required|integer|exists:users,id',
            'can_force_terminate'         => 'sometimes|boolean',
            'allow_multi_device'          => 'sometimes|boolean',
            'bind_to_terminal'            => 'sometimes|boolean',
            'can_manage_terminal_binding' => 'sometimes|boolean',
        ]);

        if ($deny = $this->guardBindingFlags($request, $data)) {
            return $deny;
        }

        $this->saveSetting((int) $data['user_id'], null, $data);

        return response()->json(['message' => 'User setting saved']);
    }

    // ── DELETE /api/admin/device-lock/{type}/{id} ────────────────────────
    public function destroy(Request $request, string $type, int $id)
    {
        $q = DB::table('user_device_lock_settings');

        if ($type === 'role') {
            $q->whereNull('user_id')->where('role_id', $id);
        } elseif ($type === 'user') {
            $q->where('user_id', $id)->whereNull('role_id');
        } else {
            return response()->json(['message' => 'Invalid type'], 422);
        }

        // Removing a row that grants "manage terminal binding" needs the same permission
        $row = (clone $q)->first();
        if ($row && (bool) $row->can_manage_terminal_binding && !$this->canManageBinding($request->user())) {
            return response()->json([
                'message' => 'You are not allowed to remove this entry.',
                'code'    => 'FORBIDDEN',
            ], 403);
        }

        $q->delete();

        return response()->json(['message' => 'Entry removed']);
    }

    // ── GET /api/admin/device-lock/all-users ─────────────────────────────
    public function allUsers(Request $request)
    {
        $q = trim($request->query('q', ''));

        $users = DB::table('users')
            ->when($q, function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%");
                });
            })
            ->select('id', 'name', 'email')
            ->limit(20)
            ->get();

        return response()->json($users);
    }

    // ── GET /api/admin/device-lock/all-roles ─────────────────────────────
    public function allRoles(Request $request)
    {
        $roles = DB::table('roles')
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        return response()->json($roles);
    }
}