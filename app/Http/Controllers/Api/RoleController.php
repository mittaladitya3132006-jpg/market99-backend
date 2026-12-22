<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class RoleController extends Controller
{
    public function index()
    {
        return response()->json(
            Role::select('id', 'name', 'default_dashboard_route', 'is_active')->orderBy('name')->get()
        );
    }
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:roles,name',
        ]);

        $role = Role::create([
            'name' => $data['name'],
            'is_active' => 1,
        ]);

        return response()->json(['ok' => true, 'role' => $role]);
    }

    public function update(Request $request, $roleId)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:roles,name,' . $roleId,
        ]);

        $role = Role::findOrFail($roleId);
        $role->update(['name' => $data['name']]);

        return response()->json(['ok' => true, 'role' => $role]);
    }

    public function toggleStatus($roleId)
    {
        $role = Role::findOrFail($roleId);
        $role->update(['is_active' => $role->is_active ? 0 : 1]);

        return response()->json(['ok' => true, 'is_active' => $role->is_active]);
    }
    public function menuPermissions($roleId)
    {
        $menuIds = DB::table('menu_role_permissions')
            ->where('role_id', $roleId)
            ->pluck('menu_id')
            ->map(fn ($v) => (int) $v)
            ->toArray();

        return response()->json([
            'ok' => true,
            'role_id' => (int) $roleId,
            'menu_ids' => $menuIds
        ]);
    }

    public function saveMenuPermissions(Request $request, $roleId)
    {
        $data = $request->validate([
            'menu_ids' => 'array',
            'menu_ids.*' => 'integer',
        ]);

        $menuIds = $data['menu_ids'] ?? [];
        $now = now();

        DB::transaction(function () use ($roleId, $menuIds, $now) {
            DB::table('menu_role_permissions')->where('role_id', $roleId)->delete();

            if (count($menuIds)) {
                $insert = array_map(fn ($mid) => [
                    'role_id' => (int) $roleId,
                    'menu_id' => (int) $mid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $menuIds);

                DB::table('menu_role_permissions')->insert($insert);
            }
        });

        Cache::flush();

        return response()->json(['ok' => true, 'msg' => 'Saved']);
    }
    public function saveDefaultDashboard(Request $request, $roleId)
    {
        $data = $request->validate([
            'route' => 'nullable|string|max:255',
        ]);

        $role = Role::findOrFail($roleId);
        $role->update(['default_dashboard_route' => $data['route'] ?? null]);

        Cache::flush();

        return response()->json(['ok' => true, 'msg' => 'Saved']);
    }

}