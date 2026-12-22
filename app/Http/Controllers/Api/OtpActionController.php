<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OtpActionController extends Controller
{
    public function index()
    {
        /*
        ============================================
        MSSQL SAFE ORDER BY
        orderByRaw(COALESCE()) avoid kiya
        ============================================
        */

        $rows = DB::table('otp_actions')

            ->orderBy('module')
            ->orderBy('label')

            ->get();

        /*
        ============================================
        routes_json normalize
        ============================================
        */

        $rows = $rows->map(function ($r) {

            if (
                isset($r->routes_json) &&
                is_string($r->routes_json) &&
                $r->routes_json !== ''
            ) {

                $decoded = json_decode($r->routes_json, true);

                $r->routes_json = is_array($decoded)
                    ? $decoded
                    : [];

            } elseif (
                !isset($r->routes_json) ||
                $r->routes_json === null
            ) {

                $r->routes_json = [];
            }

            return $r;
        });

        return response()->json([
            'success' => true,
            'rows'    => $rows
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | MATCH ACTION
    |--------------------------------------------------------------------------
    */

    public function match(Request $request)
    {
        $path = trim((string) $request->query('path', ''));

        if ($path === '') {

            return response()->json([
                'success'     => true,
                'action_code' => null
            ]);
        }

        $rows = DB::table('otp_actions')

            ->where('is_active', 1)

            ->select(
                'action_code',
                'routes_json'
            )

            ->get();

        $bestAction = null;
        $bestLen    = -1;

        foreach ($rows as $r) {

            $routes = [];

            if (
                is_string($r->routes_json) &&
                $r->routes_json !== ''
            ) {

                $decoded = json_decode(
                    $r->routes_json,
                    true
                );

                $routes = is_array($decoded)
                    ? $decoded
                    : [];

            } elseif (is_array($r->routes_json)) {

                $routes = $r->routes_json;
            }

            foreach ($routes as $rule) {

                $rule = trim((string) $rule);

                if ($rule === '') {
                    continue;
                }

                /*
                ============================================
                only route rules
                ============================================
                */

                if (!str_starts_with($rule, '/')) {
                    continue;
                }

                $matched =
                    ($path === $rule) ||
                    str_starts_with($path, $rule . '/');

                if (!$matched) {
                    continue;
                }

                $len = strlen($rule);

                if ($len > $bestLen) {

                    $bestLen    = $len;
                    $bestAction = $r->action_code;
                }
            }
        }

        return response()->json([
            'success'     => true,
            'action_code' => $bestAction
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | STORE
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $data = $request->validate([

            'action_code' => [
                'required',
                'string',
                'max:50',
                'regex:/^[A-Z0-9_]+$/',
                'unique:otp_actions,action_code'
            ],

            'label' => [
                'required',
                'string',
                'max:100'
            ],

            'ui_hint' => [
                'nullable',
                'string',
                'max:255'
            ],

            'routes_json' => [
                'nullable',
                'array'
            ],

            'routes_json.*' => [
                'string',
                'max:255'
            ],

            'risk_level' => [
                'nullable',
                'string',
                'max:20'
            ],

            'description' => [
                'nullable',
                'string',
                'max:255'
            ],

            'module' => [
                'nullable',
                'string',
                'max:50'
            ],

            'is_active' => [
                'required',
                Rule::in([0, 1])
            ]
        ]);

        $uid = $request->user()?->id;

        /*
        ============================================
        MSSQL SAFE insertGetId
        ============================================
        */

        $id = DB::table('otp_actions')->insertGetId([

            'action_code' => strtoupper(
                trim($data['action_code'])
            ),

            'label' => trim(
                $data['label']
            ),

            'ui_hint' => isset($data['ui_hint'])
                ? trim((string) $data['ui_hint'])
                : null,

            /*
            ============================================
            MSSQL JSON SAFE
            ============================================
            */

            'routes_json' => isset($data['routes_json'])
                ? json_encode(
                    $data['routes_json'],
                    JSON_UNESCAPED_UNICODE
                )
                : null,

            'risk_level' => isset($data['risk_level'])
                ? trim((string) $data['risk_level'])
                : null,

            'description' => $data['description'] ?? null,

            'module' => $data['module'] ?? null,

            /*
            ============================================
            MSSQL BIT SAFE
            ============================================
            */

            'is_active' => (int) $data['is_active'],

            'created_by' => $uid,

            'updated_by' => $uid,

            'created_at' => now(),

            'updated_at' => now(),

        ], 'id');

        return response()->json([
            'success' => true,
            'id'      => $id
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, $id)
    {
        $id = (int)$id;

        $row = DB::table('otp_actions')->where('id', $id)->first();

        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => 'Not found'
            ], 404);
        }

        $data = $request->validate([
            'label'         => ['required', 'string', 'max:100'],

            'ui_hint'       => ['nullable', 'string', 'max:255'],
            'routes_json'   => ['nullable', 'array'],
            'routes_json.*' => ['string', 'max:255'],
            'risk_level'    => ['nullable', 'string', 'max:20'],

            'description'   => ['nullable', 'string', 'max:255'],
            'module'        => ['nullable', 'string', 'max:50'],
            'is_active'     => ['required', Rule::in([0, 1])]
        ]);

        $uid = $request->user()?->id;

        DB::table('otp_actions')->where('id', $id)->update([

            'label'       => trim($data['label']),

            'ui_hint'     => array_key_exists('ui_hint', $data)
                ? (trim((string)$data['ui_hint']) ?: null)
                : $row->ui_hint,

            'routes_json' => array_key_exists('routes_json', $data)
                ? json_encode($data['routes_json'] ?? [])
                : $row->routes_json,

            'risk_level'  => array_key_exists('risk_level', $data)
                ? (trim((string)$data['risk_level']) ?: null)
                : $row->risk_level,

            'description' => array_key_exists('description', $data)
                ? $data['description']
                : $row->description,

            'module'      => array_key_exists('module', $data)
                ? $data['module']
                : $row->module,

            'is_active'   => (int)$data['is_active'],

            'updated_by'  => $uid,
            'updated_at'  => now(),
        ]);

        return response()->json([
            'success' => true
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE
    |--------------------------------------------------------------------------
    */

    public function destroy($id)
    {
        $id = (int) $id;

        $row = DB::table('otp_actions')
            ->where('id', $id)
            ->first();

        if (!$row) {

            return response()->json([
                'success' => false,
                'message' => 'Not found'
            ], 404);
        }

        /*
        ============================================
        TRANSACTION SAFE
        ============================================
        */

        DB::beginTransaction();

        try {

            DB::table('otp_policies')
                ->where('action_code', $row->action_code)
                ->delete();

            DB::table('otp_actions')
                ->where('id', $id)
                ->delete();

            DB::commit();

        } catch (\Exception $e) {

            DB::rollBack();

            throw $e;
        }

        return response()->json([
            'success' => true
        ]);
    }
}