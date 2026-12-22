<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $query = DB::table('users as u')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->select([
                'u.id',
                'u.name',
                'u.email',
                'u.role_id',
                'u.default_dashboard_route',
                DB::raw('r.name as role_name'),
            ])
            ->orderBy('u.name');

        if ($q !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('u.name', 'like', "%{$q}%")
                  ->orWhere('u.email', 'like', "%{$q}%");
            });
        }

        $rows = $query->limit(200)->get();

        return response()->json(['ok' => true, 'rows' => $rows]);
    }

    public function menuPermissions($userId)
    {
        $menuIds = DB::table('menu_user_permissions')
            ->where('user_id', $userId)
            ->pluck('menu_id')
            ->map(fn ($v) => (int) $v)
            ->toArray();

        return response()->json([
            'ok' => true,
            'user_id' => (int) $userId,
            'menu_ids' => $menuIds
        ]);
    }

    public function saveMenuPermissions(Request $request, $userId)
    {
        $data = $request->validate([
            'menu_ids' => 'array',
            'menu_ids.*' => 'integer',
        ]);

        $menuIds = $data['menu_ids'] ?? [];
        $now = now();

        DB::transaction(function () use ($userId, $menuIds, $now) {
            DB::table('menu_user_permissions')->where('user_id', $userId)->delete();

            if (count($menuIds)) {
                $insert = array_map(fn ($mid) => [
                    'user_id' => (int) $userId,
                    'menu_id' => (int) $mid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $menuIds);

                DB::table('menu_user_permissions')->insert($insert);
            }
        });

        $roleId = (int) DB::table('users')->where('id', $userId)->value('role_id');
        Cache::forget("menus_user_{$userId}_role_{$roleId}");

        return response()->json(['ok' => true, 'msg' => 'Saved']);
    }
    public function saveDefaultDashboard(Request $request, $userId)
    {
        $data = $request->validate([
            'route' => 'nullable|string|max:255',
        ]);

        DB::table('users')->where('id', $userId)->update([
            'default_dashboard_route' => $data['route'] ?? null,
            'updated_at' => now(),
        ]);

        return response()->json(['ok' => true, 'msg' => 'Saved']);
    }
    /**
     * Copy menu permissions from one user to another
     */
    public function copyMenuPermissions(Request $request)
    {
        $data = $request->validate([
            'source_user_id' => 'required|integer|exists:users,id',
            'target_user_id' => 'required|integer|exists:users,id|different:source_user_id',
            'menu_ids' => 'required|array',
            'menu_ids.*' => 'integer|exists:menus,id',
            'mode' => 'required|in:skip,overwrite',
        ]);

        $sourceUserId = (int) $data['source_user_id'];
        $targetUserId = (int) $data['target_user_id'];
        $menuIds = array_map('intval', $data['menu_ids']);
        $mode = $data['mode'];
        $now = now();

        DB::transaction(function () use ($sourceUserId, $targetUserId, $menuIds, $mode, $now) {
            if ($mode === 'overwrite') {
                // Delete all existing permissions for target user
                DB::table('menu_user_permissions')
                    ->where('user_id', $targetUserId)
                    ->delete();

                // Insert all source permissions
                if (count($menuIds)) {
                    $insert = array_map(fn ($menuId) => [
                        'user_id' => $targetUserId,
                        'menu_id' => $menuId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $menuIds);

                    DB::table('menu_user_permissions')->insert($insert);
                }
            } else {
                // Skip mode: Only insert permissions that don't already exist
                $existingPermissions = DB::table('menu_user_permissions')
                    ->where('user_id', $targetUserId)
                    ->pluck('menu_id')
                    ->map(fn ($v) => (int) $v)
                    ->toArray();

                $newMenuIds = array_diff($menuIds, $existingPermissions);

                if (count($newMenuIds)) {
                    $insert = array_map(fn ($menuId) => [
                        'user_id' => $targetUserId,
                        'menu_id' => $menuId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $newMenuIds);

                    DB::table('menu_user_permissions')->insert($insert);
                }
            }

            // Clear cache for target user
            $roleId = (int) DB::table('users')->where('id', $targetUserId)->value('role_id');
            Cache::forget("menus_user_{$targetUserId}_role_{$roleId}");
        });

        return response()->json([
            'ok' => true,
            'message' => 'Permissions copied successfully',
            'mode' => $mode,
            'source_user_id' => $sourceUserId,
            'target_user_id' => $targetUserId,
            'copied_count' => count($menuIds),
        ]);
    }
    public function cashiersByBranch(Request $request)
    {
        $branchCode = $request->query('branch_code');

        $query = DB::table('pos_terminals as pt')
            ->join('users as u', 'u.id', '=', 'pt.user_id')
            ->select(['u.id', 'u.name'])
            ->distinct()
            ->orderBy('u.name');
 
        if ($branchCode) {
            $query->where('pt.branch_code', $branchCode);
        }

        $rows = $query->get();

        return response()->json($rows);
    }
}