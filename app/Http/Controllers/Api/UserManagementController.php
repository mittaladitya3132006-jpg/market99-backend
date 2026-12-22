<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use App\Models\User;

class UserManagementController extends Controller
{
    // ─── login_client helpers ────────────────────────────────────────────────
    // users.login_client: 'any' (web + desktop), 'web' (browser only), 'desktop' (POS desktop app only)
    // Enforced in AuthController::login(). Default 'any'.
    private const LOGIN_CLIENTS = 'any,web,desktop';

    // Safe to deploy before the ALTER TABLE: without the column everything works as before.
    private function hasLoginClientColumn(): bool
    {
        try {
            return Schema::hasColumn('users', 'login_client');
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ─── Create New User ─────────────────────────────────────────────────────
    public function store(Request $request)
    {
        $request->validate([
            'name'         => 'required|string|max:255',
            'user_uid'     => 'required|string|max:255|unique:users,user_uid',
            'email'        => 'nullable|email|unique:users,email',
            'password'     => 'required|min:6',
            'role_id'      => 'required|exists:roles,id',
            'login_client' => 'nullable|in:' . self::LOGIN_CLIENTS,
        ]);

        $loginClient = $request->input('login_client') ?: 'any';

        // Do not silently ignore a restriction if the column is missing
        if ($loginClient !== 'any' && !$this->hasLoginClientColumn()) {
            return response()->json([
                'success' => false,
                'message' => 'Login client setting is not available yet (users.login_client column is missing).',
            ], 422);
        }

        DB::beginTransaction();

        try {
            $roleName = DB::table('roles')
                ->where('id', $request->role_id)
                ->value('name');

            $user = User::create([
                'name'     => $request->name,
                'user_uid' => trim($request->user_uid),
                'email'    => $request->email ?? null,
                'password' => Hash::make($request->password),
                'role_id'  => $request->role_id,
                'is_active' => 1,
            ]);

            if ($loginClient !== 'any') {
                $user->forceFill(['login_client' => $loginClient])->save();
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'User created successfully',
                'data'    => [
                    'id'           => $user->id,
                    'user_uid'     => $user->user_uid,
                    'name'         => $user->name,
                    'email'        => $user->email,
                    'role_id'      => $request->role_id,
                    'role'         => $roleName,
                    'is_active'    => 1,
                    'login_client' => $loginClient,
                ]
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'User creation failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ─── Get All Users ──────────────────────────────────────────────────────
    public function listUsers()
    {
        $columns = [
            'u.id',
            'u.user_uid',
            'u.name',
            'u.email',
            'u.role_id',
            'u.is_active',
            'u.created_at',
            'u.updated_at',
            'r.name as role_name',
        ];

        if ($this->hasLoginClientColumn()) {
            $columns[] = 'u.login_client';
        }

        $users = DB::table('users as u')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->select($columns)
            ->orderBy('u.name')
            ->get();

        return response()->json($users);
    }

    // ─── Get Single User ────────────────────────────────────────────────────
    public function showUser($id)
    {
        $columns = [
            'u.id',
            'u.user_uid',
            'u.name',
            'u.email',
            'u.role_id',
            'u.is_active',
            'u.created_at',
            'u.updated_at',
            'r.name as role_name',
        ];

        if ($this->hasLoginClientColumn()) {
            $columns[] = 'u.login_client';
        }

        $user = DB::table('users as u')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->select($columns)
            ->where('u.id', $id)
            ->first();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found',
            ], 404);
        }

        return response()->json($user);
    }

    // ─── Update User ─────────────────────────────────────────────────────────
    public function updateUser(Request $request, $id)
    {
        $request->validate([
            'name'         => 'required|string|max:255',
            'user_uid'     => 'required|string|max:255|unique:users,user_uid,' . $id,
            'email'        => 'nullable|email|unique:users,email,' . $id,
            'role_id'      => 'required|exists:roles,id',
            'password'     => 'nullable|min:6',
            'login_client' => 'sometimes|in:' . self::LOGIN_CLIENTS,
        ]);

        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found',
            ], 404);
        }

        // login_client is changed only when the request carries it
        $newLoginClient = null;
        if ($request->has('login_client')) {
            $newLoginClient = $request->input('login_client') ?: 'any';

            if (!$this->hasLoginClientColumn()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Login client setting is not available yet (users.login_client column is missing).',
                ], 422);
            }

            // An admin must not change their own login client: setting own account to
            // "desktop" would lock them out of the web page they are using right now.
            // (Remove this block if you want to allow it.)
            $current = (string) ($user->login_client ?? 'any');
            if ((int) $request->user()?->id === (int) $user->id && $newLoginClient !== $current) {
                return response()->json([
                    'success' => false,
                    'message' => 'You cannot change your own login client. Ask another admin to do it.',
                ], 422);
            }
        }

        DB::beginTransaction();

        try {
            $updateData = [
                'name'     => $request->name,
                'user_uid' => trim($request->user_uid),
                'email'    => $request->email ?? null,
                'role_id'  => $request->role_id,
            ];

            if ($request->filled('password')) {
                $updateData['password'] = Hash::make($request->password);
            }

            $user->update($updateData);

            if ($newLoginClient !== null) {
                $user->forceFill(['login_client' => $newLoginClient])->save();
            }

            $roleName = DB::table('roles')
                ->where('id', $request->role_id)
                ->value('name');

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'User updated successfully',
                'data'    => [
                    'id'           => $user->id,
                    'user_uid'     => $user->user_uid,
                    'name'         => $user->name,
                    'email'        => $user->email,
                    'role_id'      => $user->role_id,
                    'role'         => $roleName,
                    'is_active'    => $user->is_active,
                    'login_client' => $user->login_client ?? 'any',
                ]
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'User update failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ─── Delete User ─────────────────────────────────────────────────────────
    public function deleteUser($id)
    {
        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found',
            ], 404);
        }

        DB::beginTransaction();

        try {
            // First, deactivate all mappings for this user
            DB::table('user_branch_roles')
                ->where('user_id', $id)
                ->update([
                    'is_active' => 0,
                    'updated_at' => now(),
                ]);

            // Delete the user
            $user->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'User deleted successfully',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'User deletion failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ─── Toggle User Status ─────────────────────────────────────────────────
    public function toggleUserStatus($id)
    {
        $user = User::find($id);
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found',
            ], 404);
        }

        $user->is_active = $user->is_active ? 0 : 1;
        $user->save();

        // If deactivating user, deactivate all their mappings
        if ($user->is_active == 0) {
            DB::table('user_branch_roles')
                ->where('user_id', $id)
                ->update([
                    'is_active' => 0,
                    'updated_at' => now(),
                ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'User status updated successfully',
            'is_active' => $user->is_active,
        ]);
    }

    // ─── Mapping Dropdowns ──────────────────────────────────────────────────
    public function mappingDropdowns()
    {
        $branches = DB::table('branches')
            ->select('branch_code', 'branch_name')
            ->orderBy('branch_code')
            ->get();

        $users = DB::table('users')
            ->select('id', 'name')
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        $roles = DB::table('roles')
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        return response()->json([
            'branches' => $branches,
            'users'    => $users,
            'roles'    => $roles,
        ]);
    }

    // ─── Map User to Branch ─────────────────────────────────────────────────
    public function mapUserToBranch(Request $request)
    {
        $request->validate([
            'user_id'     => 'required|exists:users,id',
            'branch_code' => 'required|integer|exists:branches,branch_code',
            'role_id'     => 'required|exists:roles,id',
        ]);

        // Check if user exists and is active
        $user = User::find($request->user_id);
        if (!$user || $user->is_active == 0) {
            return response()->json([
                'success' => false,
                'message' => 'User not found or inactive',
            ], 400);
        }

        DB::beginTransaction();

        try {
            $existing = DB::table('user_branch_roles')
                ->where('user_id', $request->user_id)
                ->where('branch_code', $request->branch_code)
                ->where('role_id', $request->role_id)
                ->first();

            if ($existing) {
                DB::table('user_branch_roles')
                    ->where('id', $existing->id)
                    ->update([
                        'is_active'   => 1,
                        'assigned_at' => now(),
                        'updated_at'  => now(),
                    ]);

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Mapping updated successfully',
                ]);
            }

            DB::table('user_branch_roles')->insert([
                'user_id'     => $request->user_id,
                'branch_code' => $request->branch_code,
                'role_id'     => $request->role_id,
                'is_active'   => 1,
                'assigned_at' => now(),
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'User mapped to branch successfully',
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'User branch mapping failed',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ─── Mapping List ──────────────────────────────────────────────────────
    public function mappingList()
    {
        $rows = DB::table('user_branch_roles as ubr')
            ->join('users as u', 'u.id', '=', 'ubr.user_id')
            ->join('branches as b', 'b.branch_code', '=', 'ubr.branch_code')
            ->join('roles as r', 'r.id', '=', 'ubr.role_id')
            ->select(
                'ubr.id',
                'ubr.user_id',
                'ubr.branch_code',
                'ubr.role_id',
                'ubr.is_active',
                'ubr.assigned_at',
                'u.name as user_name',
                'u.user_uid',
                'b.branch_name',
                'r.name as role_name'
            )
            ->orderBy('b.branch_code')
            ->orderBy('u.name')
            ->get();

        return response()->json($rows);
    }

    // ─── Deactivate Mapping ─────────────────────────────────────────────────
    public function deactivateMapping($id)
    {
        $updated = DB::table('user_branch_roles')
            ->where('id', $id)
            ->update([
                'is_active'  => 0,
                'updated_at' => now(),
            ]);

        if (!$updated) {
            return response()->json([
                'success' => false,
                'message' => 'Mapping not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Mapping deactivated successfully',
        ]);
    }
}