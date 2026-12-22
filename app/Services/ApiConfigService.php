<?php

namespace App\Services;

use App\Models\ApiConfig;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class ApiConfigService
{
    public function getActiveConfig(string $apiCode): ?ApiConfig
    {
        return ApiConfig::where('api_code', $apiCode)
            ->where('is_active', 1)
            ->first();
    }

    public function call(string $apiCode, array $runtimeBody = [], array $runtimeQuery = [], array $runtimeHeaders = []): array
    {
        $config = $this->getActiveConfig($apiCode);
        // \Log::info('API CONFIG', [
        //     'api_code' => $apiCode,
        //     'base_url' => $config->base_url,
        //     'endpoint_path' => $config->endpoint_path,
        //     'full_url' => $config->full_url,
        // ]);
        if (!$config) {
            return [
                'success' => false,
                'message' => "API config not found or inactive for code: {$apiCode}",
                'status_code' => 500,
            ];
        }

        $method = strtoupper((string) $config->http_method);
        $url = $config->full_url;

        $defaultHeaders = is_array($config->default_headers) ? $config->default_headers : [];
        $defaultQuery = is_array($config->default_query_params) ? $config->default_query_params : [];
        $defaultBody = is_array($config->default_body) ? $config->default_body : [];

        $headers = array_merge($defaultHeaders, $runtimeHeaders);
        $query = array_merge($defaultQuery, $runtimeQuery);
        $body = array_merge($defaultBody, $runtimeBody);

        $http = Http::timeout((int) ($config->timeout_seconds ?: 300))
            ->acceptJson();

        if (app()->environment('local')) {
            $http = $http->withoutVerifying();
        }
        
        if (!empty($headers)) {
            $http = $http->withHeaders($headers);
        }

        $http = $this->applyAuthentication($http, $config, $query, $body);

        $response = $this->sendRequest($http, $method, $url, $query, $body);

        return [
            'success' => $response->successful(),
            'status_code' => $response->status(),
            'response' => $response->json() ?? $response->body(),
            'raw_response' => $response,
            'config' => $config,
        ];
    }

    protected function applyAuthentication($http, ApiConfig $config, array &$query, array &$body)
    {
        $authType = strtoupper((string) $config->auth_type);

        switch ($authType) {
            case 'ACCESS_KEY':
                $body['access_key'] = $config->access_key;
                break;

            case 'BASIC':
                $http = $http->withBasicAuth(
                    (string) $config->username,
                    (string) $config->password
                );
                break;

            case 'BEARER':
                $http = $http->withToken((string) $config->bearer_token);
                break;

            case 'API_KEY_HEADER':
                if (!empty($config->api_key_name)) {
                    $http = $http->withHeaders([
                        $config->api_key_name => (string) $config->api_key_value,
                    ]);
                }
                break;

            case 'API_KEY_QUERY':
                if (!empty($config->api_key_name)) {
                    $query[$config->api_key_name] = $config->api_key_value;
                }
                break;

            case 'NONE':
            default:
                break;
        }

        return $http;
    }

    protected function sendRequest($http, string $method, string $url, array $query = [], array $body = []): Response
    {
        switch ($method) {
            case 'GET':
                if (!empty($query)) {
                    $http = $http->withQueryParameters($query);
                }

                if (!empty($body)) {
                    return $http->send('GET', $url, [
                        'body' => json_encode($body),
                    ]);
                }

                return $http->get($url);

            case 'POST':
                if (!empty($query)) {
                    $http = $http->withQueryParameters($query);
                }
                return $http->post($url, $body);

            case 'PUT':
                if (!empty($query)) {
                    $http = $http->withQueryParameters($query);
                }
                return $http->put($url, $body);

            case 'DELETE':
                if (!empty($query)) {
                    $http = $http->withQueryParameters($query);
                }
                return $http->delete($url, $body);

            default:
                if (!empty($query)) {
                    $http = $http->withQueryParameters($query);
                }

                return $http->send($method, $url, [
                    'body' => json_encode($body),
                ]);
        }
    }
}