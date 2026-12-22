<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiConfig;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApiConfigController extends Controller
{
    public function index(Request $request)
    {
        $rows = ApiConfig::query()
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $rows,
        ]);
    }

    public function show($id)
    {
        $row = ApiConfig::find($id);

        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => 'API config not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $row->makeVisible(['password', 'bearer_token', 'access_key', 'api_key_value']),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateRequest($request);

        $row = ApiConfig::create(array_merge(
            $this->preparePayload($validated),
            [
                'created_by' => $request->user()?->id ?? null,
                'updated_by' => $request->user()?->id ?? null,
            ]
        ));

        return response()->json([
            'success' => true,
            'message' => 'API config created successfully.',
            'data' => $row,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $row = ApiConfig::find($id);

        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => 'API config not found.',
            ], 404);
        }

        $validated = $this->validateRequest($request, $row->id);

        $row->update(array_merge(
            $this->preparePayload($validated),
            [
                'updated_by' => $request->user()?->id ?? null,
            ]
        ));

        return response()->json([
            'success' => true,
            'message' => 'API config updated successfully.',
            'data' => $row->fresh(),
        ]);
    }

    public function destroy($id)
    {
        $row = ApiConfig::find($id);

        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => 'API config not found.',
            ], 404);
        }

        $row->delete();

        return response()->json([
            'success' => true,
            'message' => 'API config deleted successfully.',
        ]);
    }

    private function validateRequest(Request $request, $id = null): array
    {
        return $request->validate([
            'api_code' => [
                'required',
                'string',
                'max:255',
                Rule::unique('api_configs', 'api_code')->ignore($id),
            ],
            'api_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'api_source_type' => ['required', Rule::in(['INTERNAL', 'EXTERNAL'])],
            'base_url' => ['required', 'string', 'max:500'],
            'endpoint_path' => ['nullable', 'string', 'max:500'],
            'http_method' => ['required', Rule::in(['GET', 'POST', 'PUT', 'DELETE'])],
            'auth_type' => [
                'required',
                Rule::in([
                    'NONE',
                    'ACCESS_KEY',
                    'BASIC',
                    'BEARER',
                    'API_KEY_HEADER',
                    'API_KEY_QUERY',
                ]),
            ],
            'access_key' => ['nullable', 'string', 'max:1000'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'bearer_token' => ['nullable', 'string'],
            'api_key_name' => ['nullable', 'string', 'max:255'],
            'api_key_value' => ['nullable', 'string'],
            'timeout_seconds' => ['required', 'integer', 'min:1'],
            'default_headers' => ['nullable', 'array'],
            'default_query_params' => ['nullable', 'array'],
            'default_body' => ['nullable', 'array'],
            'is_active' => ['required', 'boolean'],
        ]);
    }

    private function preparePayload(array $validated): array
    {
        return [
            'api_code' => strtoupper(trim((string) $validated['api_code'])),
            'api_name' => trim((string) $validated['api_name']),
            'description' => $validated['description'] ?? null,
            'api_source_type' => $validated['api_source_type'],
            'base_url' => rtrim(trim((string) $validated['base_url']), '/'),
            'endpoint_path' => isset($validated['endpoint_path']) && $validated['endpoint_path'] !== null
                ? ltrim(trim((string) $validated['endpoint_path']), '/')
                : null,
            'http_method' => strtoupper((string) $validated['http_method']),
            'auth_type' => strtoupper((string) $validated['auth_type']),
            'access_key' => $validated['access_key'] ?? null,
            'username' => $validated['username'] ?? null,
            'password' => $validated['password'] ?? null,
            'bearer_token' => $validated['bearer_token'] ?? null,
            'api_key_name' => $validated['api_key_name'] ?? null,
            'api_key_value' => $validated['api_key_value'] ?? null,
            'timeout_seconds' => (int) $validated['timeout_seconds'],
            'default_headers' => $validated['default_headers'] ?? null,
            'default_query_params' => $validated['default_query_params'] ?? null,
            'default_body' => $validated['default_body'] ?? null,
            'is_active' => (bool) $validated['is_active'],
        ];
    }
    public function showByCode(string $code): \Illuminate\Http\JsonResponse
    {
        $row = ApiConfig::where('api_code', strtoupper(trim($code)))
                        ->where('is_active', true)
                        ->first();

        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => "Config not found for code: {$code}",
            ], 404);
        }

        
        $data = $row->toArray();
        $data['api_key_value'] = $row->getRawOriginal('api_key_value');
        $data['bearer_token']  = $row->getRawOriginal('bearer_token');
        $data['access_key']    = $row->getRawOriginal('access_key');

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }
}