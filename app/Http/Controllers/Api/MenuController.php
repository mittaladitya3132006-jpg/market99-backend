<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class MenuController extends Controller
{
    private const MENU_TYPES   = ['web', 'mobile'];
    private const DEFAULT_TYPE = 'web';

    /*
    |--------------------------------------------------------------------------
    | MSSQL-safe current datetime string
    |--------------------------------------------------------------------------
    */
    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize menu type (null / blank / galat value → 'web')
    |--------------------------------------------------------------------------
    */
    private function normalizeType($type): string
    {
        $type = strtolower(trim((string) $type));
        return in_array($type, self::MENU_TYPES, true) ? $type : self::DEFAULT_TYPE;
    }

    /*
    |--------------------------------------------------------------------------
    | Description normalize: trim, blank → null
    |--------------------------------------------------------------------------
    */
    private function normalizeDescription($desc): ?string
    {
        $desc = trim((string) ($desc ?? ''));
        return $desc === '' ? null : $desc;
    }

    /**
     * Effective Menu (Role + User) (Tree)
     * GET /menus?type=web|mobile   (default: web)
     */
    public function index(Request $request)
    {
        $user   = $request->user();

        $roleId = (int) ($user->role_id ?? 0);
        $userId = (int) ($user->id ?? 0);

        if (!$userId) {

            return response()->json([
                'success' => false,
                'data'    => []
            ], 401);
        }

        $menuType = $this->normalizeType($request->query('type', self::DEFAULT_TYPE));

        $cacheKey = $this->cacheKey($userId, $roleId, $menuType);

        $menusTree = Cache::remember(
            $cacheKey,
            now()->addHours(6),
            function () use ($roleId, $userId, $menuType) {

                /*
                ============================================
                MSSQL SAFE QUERY
                MSSQL FIX: union() removed → two separate
                pluck() queries merged in PHP
                ============================================
                */

                $roleMenuIds = DB::table('menu_role_permissions')
                    ->where('role_id', $roleId)
                    ->pluck('menu_id')
                    ->toArray();

                $userMenuIds = DB::table('menu_user_permissions')
                    ->where('user_id', $userId)
                    ->pluck('menu_id')
                    ->toArray();

                $allowedIds = array_values(array_unique(
                    array_map('intval', array_merge($roleMenuIds, $userMenuIds))
                ));

                if (!count($allowedIds)) {
                    return [];
                }

                $menus = DB::table('menus')
                    ->whereIn('menus.id', $allowedIds)
                    ->where('menus.is_active', 1)
                    ->where('menus.menu_type', $menuType)

                    ->select(
                        'menus.id',
                        'menus.name',
                        'menus.description',
                        'menus.route',
                        'menus.parent_id',
                        'menus.sort_order',
                        'menus.icon',
                        'menus.show_in_menu',
                        'menus.menu_type'
                    )

                    ->orderBy('menus.parent_id')
                    ->orderBy('menus.sort_order')

                    ->get();

                $menus = $menus->map(function ($m) {
                    $m->id           = (int) $m->id;
                    $m->parent_id    = (int) ($m->parent_id ?? 0);
                    $m->sort_order   = (int) ($m->sort_order ?? 0);
                    $m->show_in_menu = (int) ($m->show_in_menu ?? 1);
                    $m->menu_type    = $this->normalizeType($m->menu_type ?? null);
                    $m->description  = $this->normalizeDescription($m->description ?? null);
                    return $m;
                });

                return $this->buildTree($menus, 0);
            }
        );

        return response()->json([
            'success'   => true,
            'menu_type' => $menuType,
            'data'      => $menusTree
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | ALL MENUS
    | GET /menus/all                       → sirf active (purana behaviour, baaki screens ke liye)
    | GET /menus/all?include_inactive=1    → active + inactive (Menu Master)
    | GET /menus/all?type=web|mobile       → type filter (optional, dono ke saath chalega)
    |--------------------------------------------------------------------------
    */

    public function allMenus(Request $request)
    {
        $includeInactive = $request->boolean('include_inactive');
        $type            = $request->query('type');

        $rows = DB::table('menus')

            ->when(!$includeInactive, fn ($q) => $q->where('is_active', 1))

            ->when(
                $type !== null && $type !== '',
                fn ($q) => $q->where('menu_type', $this->normalizeType($type))
            )

            ->select(
                'id',
                'name',
                'description',
                'icon',
                'route',
                'parent_id',
                'sort_order',
                'is_active',
                'show_in_menu',
                'menu_type'
            )

            ->orderBy('parent_id')
            ->orderBy('sort_order')

            ->get()

            ->map(function ($m) {
                $m->id           = (int) $m->id;
                $m->parent_id    = $m->parent_id ? (int) $m->parent_id : null;
                $m->sort_order   = (int) ($m->sort_order ?? 0);
                $m->is_active    = (int) ($m->is_active ?? 1);
                $m->show_in_menu = (int) ($m->show_in_menu ?? 1);
                $m->menu_type    = $this->normalizeType($m->menu_type ?? null);
                $m->description  = $this->normalizeDescription($m->description ?? null);
                return $m;
            });

        return response()->json([
            'success' => true,
            'rows'    => $rows
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CLEAR CACHE (current user, dono types)
    |--------------------------------------------------------------------------
    */

    public function clearCache(Request $request)
    {
        $authUser = $request->user();

        if (!$authUser) {

            return response()->json([
                'success' => false,
                'msg'     => 'Unauthenticated'
            ], 401);
        }

        $userId = (int) ($authUser->id ?? 0);
        $roleId = (int) ($authUser->role_id ?? 0);

        if (!$userId) {

            return response()->json([
                'success' => false,
                'msg'     => 'Invalid user'
            ], 400);
        }

        foreach (self::MENU_TYPES as $type) {
            Cache::forget($this->cacheKey($userId, $roleId, $type));
        }

        return response()->json([
            'success' => true,
            'msg'     => 'Menu cache cleared',
            'user_id' => $userId,
            'role_id' => $roleId,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATION RULES (store + update common)
    |--------------------------------------------------------------------------
    */

    private function rules(): array
    {
        return [
            'name'         => ['required', 'string', 'max:255'],
            'description'  => ['nullable', 'string', 'max:500'],
            'icon'         => ['nullable', 'string', 'max:50'],
            'route'        => ['nullable', 'string', 'max:255'],
            'parent_id'    => ['nullable', 'integer'],
            'sort_order'   => ['nullable', 'integer'],
            'is_active'    => ['required', 'integer', Rule::in([0, 1])],
            'show_in_menu' => ['nullable', 'integer', Rule::in([0, 1])],
            'menu_type'    => ['nullable', 'string', Rule::in(self::MENU_TYPES)],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Request se menu_type lowercase kar do validation se pehle
    | ("Web" / "MOBILE" bhi accept ho jaye)
    |--------------------------------------------------------------------------
    */

    private function prepareMenuType(Request $request): void
    {
        if ($request->filled('menu_type')) {
            $request->merge([
                'menu_type' => strtolower(trim((string) $request->input('menu_type')))
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PARENT CHECK: exist kare + same menu_type ho
    | Returns error message ya null
    |--------------------------------------------------------------------------
    */

    private function validateParent(?int $parentId, string $menuType): ?string
    {
        if (!$parentId) {
            return null;
        }

        $parent = DB::table('menus')
            ->where('id', $parentId)
            ->select('id', 'menu_type')
            ->first();

        if (!$parent) {
            return 'Invalid parent_id';
        }

        $parentType = $this->normalizeType($parent->menu_type ?? null);

        if ($parentType !== $menuType) {
            return "Parent menu is '{$parentType}' type. Child menu must also be '{$parentType}'.";
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | CYCLE CHECK: naye parent se upar ki taraf (ancestors) walk karo.
    | Agar raste mein khud yahi menu mil gaya → cycle (A → B → A).
    | Saare id/parent_id ek hi query mein (menus table chhoti hai).
    | Returns error message ya null
    |--------------------------------------------------------------------------
    */

    private function detectCycle(int $menuId, ?int $newParentId): ?string
    {
        if (!$newParentId) {
            return null;
        }

        // [id => parent_id]
        $parentMap = DB::table('menus')
            ->pluck('parent_id', 'id')
            ->mapWithKeys(fn ($pid, $id) => [(int) $id => (int) ($pid ?? 0)])
            ->all();

        $visited = [];
        $current = $newParentId;

        while ($current) {

            if ($current === $menuId) {
                return 'Invalid parent: selected parent is a child/descendant of this menu (circular hierarchy).';
            }

            // DB mein pehle se koi loop hai (purana bad data) → infinite loop se bacho
            if (isset($visited[$current])) {
                return "Menu hierarchy already has a loop at menu id {$current}. Fix that data first.";
            }

            $visited[$current] = true;

            // parent row exist nahi karti (orphan) → yahin root maan lo
            if (!array_key_exists($current, $parentMap)) {
                break;
            }

            $current = $parentMap[$current];
        }

        return null;
    }
/*
    |--------------------------------------------------------------------------
    | NEXT SORT ORDER: same type ke siblings ka max + 1
    | parent diya → us parent ke children
    | parent nahi → root level menus (parent_id NULL / 0)
    | 'web' type mein purane NULL menu_type rows bhi count honge
    |--------------------------------------------------------------------------
    */

    private function nextSortOrder(?int $parentId, string $menuType): int
    {
        $q = DB::table('menus');

        if ($menuType === self::DEFAULT_TYPE) {
            $q->where(function ($w) use ($menuType) {
                $w->where('menu_type', $menuType)->orWhereNull('menu_type');
            });
        } else {
            $q->where('menu_type', $menuType);
        }

        if ($parentId) {
            $q->where('parent_id', $parentId);
        } else {
            $q->where(function ($w) {
                $w->whereNull('parent_id')->orWhere('parent_id', 0);
            });
        }

        return ((int) $q->max('sort_order')) + 1;
    }
    /*
    |--------------------------------------------------------------------------
    | STORE MENU
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $this->prepareMenuType($request);

        $data = $request->validate($this->rules());

        $menuType = $this->normalizeType($data['menu_type'] ?? null);
        $parentId = !empty($data['parent_id']) ? (int) $data['parent_id'] : null;

        if ($err = $this->validateParent($parentId, $menuType)) {

            return response()->json([
                'success' => false,
                'msg'     => $err
            ], 422);
        }

        /*
        ============================================
        MSSQL SAFE insertGetId
        ============================================
        */

        $nowStr = $this->nowStr();

        // sort_order blank aaye toh auto next; 0 ya koi number aaye toh wahi
        $sortOrder = $request->filled('sort_order')

            ? (int) $data['sort_order']
            : $this->nextSortOrder($parentId, $menuType);
        $id = DB::table('menus')->insertGetId([

            'name'         => $data['name'],
            'description'  => $this->normalizeDescription($data['description'] ?? null),
            'icon'         => $data['icon'] ?? null,
            'route'        => $data['route'] ?? null,
            'parent_id'    => $parentId,          // root = NULL (FK: 0 allowed nahi)
            'sort_order'   => $sortOrder,
            'is_active'    => (int) $data['is_active'],
            'show_in_menu' => (int) ($data['show_in_menu'] ?? 1),
            'menu_type'    => $menuType,
            'created_at'   => $nowStr,            // MSSQL FIX: string instead of Carbon
            'updated_at'   => $nowStr,

        ], 'id');

        Cache::flush();

        return response()->json([
            'success' => true,
            'id'      => $id
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE MENU
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, $id)
    {
        $menu = DB::table('menus')
            ->where('id', $id)
            ->first();

        if (!$menu) {

            return response()->json([
                'success' => false,
                'msg'     => 'Menu not found'
            ], 404);
        }

        $this->prepareMenuType($request);

        $data = $request->validate($this->rules());

        // menu_type na bheja ho toh existing value retain karo
        $menuType = array_key_exists('menu_type', $data) && $data['menu_type'] !== null
            ? $this->normalizeType($data['menu_type'])
            : $this->normalizeType($menu->menu_type ?? null);

        // description key hi na aaye (purana frontend) toh existing retain karo;
        // aaye aur blank ho toh clear (NULL) karo
        $description = $request->has('description')
            ? $this->normalizeDescription($data['description'] ?? null)
            : ($menu->description ?? null);

        $parentId = !empty($data['parent_id']) ? (int) $data['parent_id'] : null;

        /*
        ============================================
        SELF PARENT CHECK
        ============================================
        */

        if ($parentId && $parentId === (int) $id) {

            return response()->json([
                'success' => false,
                'msg'     => 'Menu cannot be its own parent'
            ], 422);
        }

        /*
        ============================================
        PARENT EXISTS + SAME TYPE CHECK
        ============================================
        */

        if ($err = $this->validateParent($parentId, $menuType)) {

            return response()->json([
                'success' => false,
                'msg'     => $err
            ], 422);
        }

        /*
        ============================================
        CYCLE CHECK: apne hi descendant ko parent
        nahi bana sakte
        ============================================
        */

        if ($err = $this->detectCycle((int) $id, $parentId)) {

            return response()->json([
                'success' => false,
                'msg'     => $err
            ], 422);
        }

        /*
        ============================================
        TYPE CHANGE CHECK: children ka type alag
        hai toh block karo (warna wo orphan ho jayenge)
        ============================================
        */

        $oldType = $this->normalizeType($menu->menu_type ?? null);

        if ($oldType !== $menuType) {

            $mismatchChildren = DB::table('menus')
                ->where('parent_id', $id)
                ->where(function ($q) use ($menuType) {
                    $q->where('menu_type', '<>', $menuType)
                      ->orWhereNull('menu_type');
                })
                ->count();

            if ($mismatchChildren > 0) {

                return response()->json([
                    'success' => false,
                    'msg'     => "This menu has {$mismatchChildren} child menu(s) of type '{$oldType}'. Change their type first."
                ], 422);
            }
        }

        DB::table('menus')

            ->where('id', $id)

            ->update([

                'name'         => $data['name'],
                'description'  => $description,
                'icon'         => $data['icon'] ?? null,
                'route'        => $data['route'] ?? null,
                'parent_id'    => $parentId,          // root = NULL (FK: 0 allowed nahi)
                'sort_order'   => $data['sort_order'] ?? 0,
                'is_active'    => (int) $data['is_active'],
                'show_in_menu' => (int) ($data['show_in_menu'] ?? 1),
                'menu_type'    => $menuType,
                'updated_at'   => $this->nowStr(),    // MSSQL FIX
            ]);

        Cache::flush();

        return response()->json([
            'success' => true
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE MENU
    |--------------------------------------------------------------------------
    */

    public function destroy($id)
    {
        $menu = DB::table('menus')
            ->where('id', $id)
            ->first();

        if (!$menu) {

            return response()->json([
                'success' => false,
                'msg'     => 'Menu not found'
            ], 404);
        }

        /*
        ============================================
        CHILD CHECK
        ============================================
        */

        $hasChildren = DB::table('menus')
            ->where('parent_id', $id)
            ->exists();

        if ($hasChildren) {

            return response()->json([
                'success' => false,
                'msg'     => 'This menu has child menus. Remove/move children first.'
            ], 422);
        }

        /*
        ============================================
        TRANSACTION
        ============================================
        */

        DB::beginTransaction();

        try {

            DB::table('menu_role_permissions')
                ->where('menu_id', $id)
                ->delete();

            DB::table('menu_user_permissions')
                ->where('menu_id', $id)
                ->delete();

            DB::table('menus')
                ->where('id', $id)
                ->delete();

            DB::commit();

        } catch (\Exception $e) {

            DB::rollBack();

            throw $e;
        }

        Cache::flush();

        return response()->json([
            'success' => true
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CACHE KEY (type-wise)
    |--------------------------------------------------------------------------
    */

    private function cacheKey(int $userId, int $roleId, string $menuType = self::DEFAULT_TYPE): string
    {
        return "menus_user_{$userId}_role_{$roleId}_type_{$menuType}";
    }

    /*
    |--------------------------------------------------------------------------
    | TREE BUILDER
    | MSSQL FIX: default $parentId = 0 (not null) + strict int compare
    |--------------------------------------------------------------------------
    */

    private function buildTree($items, $parentId = 0)
    {
        $branch   = [];
        $parentId = (int) $parentId;

        foreach ($items as $item) {

            if ((int) $item->parent_id === $parentId) {

                $children = $this->buildTree(
                    $items,
                    $item->id
                );

                if (!empty($children)) {
                    $item->children = $children;
                }

                $branch[] = $item;
            }
        }

        return $branch;
    }
}