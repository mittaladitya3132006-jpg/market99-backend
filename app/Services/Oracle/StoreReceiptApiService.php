<?php

namespace App\Services\Oracle;

use App\Services\ApiCallLogger;
use App\Services\OracleApiConfigService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Store Receipt ke saare Oracle REST calls.
 * - URL / method / auth: api_configs table (OracleApiConfigService::getConfig — sirf read, existing file untouched)
 * - Logging: ApiCallLogger → api_call_logs (process = STORE_RECEIPT)
 * - endpoint_path me {Placeholder} support: .../receivingReceiptTransactionRequests/{InterfaceTransactionId}
 */
class StoreReceiptApiService
{
    private const PROCESS = 'STORE_RECEIPT';
    public const ADF_ITEM = 'application/vnd.oracle.adf.resourceitem+json';

    public function __construct(private OracleApiConfigService $configs) {}

    /**
     * GET — 5xx / connection error par $retries baar retry (read call, safe hai)
     */
    public function get(string $apiCode, array $query = [], array $pathParams = [], array $context = [], int $retries = 2): Response
    {
        $attempt = 0;
        while (true) {
            try {
                $res = $this->send($apiCode, 'GET', $pathParams, [], $query, $context);
                if ($res->serverError() && $attempt < $retries) {
                    $attempt++;
                    sleep(2 * $attempt);
                    continue;
                }
                return $res;
            } catch (ConnectionException $e) {
                if ($attempt++ >= $retries) throw $e;
                sleep(2 * $attempt);
            }
        }
    }

    /**
     * POST — koi retry NAHI (receipt / transaction duplicate ban sakta hai)
     */
        public function post(string $apiCode, array $body, array $pathParams = [], array $context = [], string $contentType = 'application/json'): Response
    {
        return $this->send($apiCode, 'POST', $pathParams, $body, [], $context, $contentType);
    }

    /* ------------------------------------------------------------------ */

        private function send(string $apiCode, string $expected, array $pathParams, array $body, array $query, array $context, string $contentType = 'application/json'): Response
    {
        $config = $this->configs->getConfig($apiCode);
        $method = strtoupper($config->http_method);

        // api_configs me galat method pada ho to silently galat call na jaaye
        if ($method !== $expected) {
            throw new \RuntimeException("api_configs.{$apiCode} has http_method {$method}, expected {$expected}");
        }

        $url = $this->resolveUrl($this->configs->fullUrl($config), $pathParams, $apiCode);

        Log::info("Oracle REST Request [{$apiCode}]", ['method' => $method, 'url' => $url, 'query' => $query, 'body' => $body]);

        $start   = microtime(true);
        $request = $this->authRequest($config);
        $response = null;

        try {
            $response = $method === 'GET'
                ? $request->get($url, $query)
                : $request->withBody(json_encode($body, JSON_UNESCAPED_SLASHES), $contentType)->post($url);
            return $response;
        } finally {
            // Exception (timeout) me bhi log jaaye
            $this->log($apiCode, $url, $method, $method === 'GET' ? $query : $body, $response, $start, $context);
        }
    }

    private function resolveUrl(string $url, array $pathParams, string $apiCode): string
    {
        foreach ($pathParams as $key => $value) {
            $url = str_replace('{' . $key . '}', rawurlencode((string) $value), $url);
        }
        if (preg_match('/\{[A-Za-z0-9_]+\}/', $url, $m)) {
            throw new \InvalidArgumentException("Path param missing {$m[0]} for api_code {$apiCode}");
        }
        return $url;
    }

    private function authRequest(object $config): PendingRequest
    {
        $request = Http::timeout($config->timeout_seconds ?? 60)->acceptJson();

        return match ($config->auth_type) {
            'BASIC'          => $request->withBasicAuth($config->username, $config->password),
            'BEARER'         => $request->withToken($config->bearer_token),
            'API_KEY_HEADER' => $request->withHeaders([$config->api_key_name => $config->api_key_value]),
            default          => $request,
        };
    }

    private function log(string $apiCode, string $url, string $method, array $payload, ?Response $res, float $start, array $context): void
    {
        $durationMs = (int) ((microtime(true) - $start) * 1000);

        Log::info("Oracle REST Response [{$apiCode}]", [
            'status' => $res?->status(),
            'body'   => $res ? ($res->json() ?? $res->body()) : 'NO RESPONSE (timeout / connection error)',
        ]);

        try {
            ApiCallLogger::log([
                'provider'         => 'oracle',
                'process'          => $context['process'] ?? self::PROCESS,
                'reference'        => $context['reference'] ?? null,
                'operation'        => $context['operation'] ?? null,
                'api_code'         => $apiCode,
                'protocol'         => 'REST',
                'url'              => $url,
                'http_method'      => $method,
                'request_payload'  => $payload,
                'response_status'  => $res?->status(),
                'response_payload' => $res ? ($res->json() ?? $res->body()) : null,
                'is_success'       => (bool) $res?->successful(),
                'duration_ms'      => $durationMs,
            ]);
        } catch (\Throwable $e) {
            // Log table issue se receipt flow nahi rukna chahiye
            Log::warning("ApiCallLogger failed for {$apiCode}: {$e->getMessage()}");
        }
    }
}