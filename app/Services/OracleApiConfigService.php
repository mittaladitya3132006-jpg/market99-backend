<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OracleApiConfigService
{
    /** Responses bigger than this are truncated in file log + api_call_logs (the returned response stays complete). */
    private const LOG_MAX_BYTES = 200_000;

    protected array $cache = [];

    public function getConfig(string $apiCode): object
    {
        if (isset($this->cache[$apiCode])) {
            return $this->cache[$apiCode];
        }

        $config = DB::connection('sqlsrv')
            ->table('api_configs')
            ->where('api_code', $apiCode)
            ->where('is_active', 1)
            ->first();

        if (!$config) {
            throw new \RuntimeException("API config not found ya inactive for api_code: {$apiCode}");
        }

        $this->cache[$apiCode] = $config;
        return $config;
    }

    public function fullUrl(object $config): string
    {
        return rtrim($config->base_url, '/') . '/' . ltrim((string) $config->endpoint_path, '/');
    }

    /**
     * REST call — payload aur response dono log hote hain (file log + api_call_logs
     * table, via ApiCallLogger). $context optional hai — pass karo
     * ['process' => ..., 'reference' => ..., 'operation' => ...] richer labelling
     * ke liye, warna bhi call fully logged hoga (bas labels NULL rahenge).
     */
    public function callRest(string $apiCode, array $body = [], array $query = [], array $context = []): Response
    {
        $config = $this->getConfig($apiCode);
        $url    = $this->fullUrl($config);

        Log::info("Oracle REST Request [{$apiCode}]", [
            'method' => $config->http_method,
            'url'    => $url,
            'query'  => $query,
            'body'   => $body,
        ]);

        $startTime = microtime(true);

        $request = $this->applyAuth(Http::timeout($config->timeout_seconds ?? 60), $config);

        // Agar query params diye gaye hain (chahe config ka method POST ho),
        // to force GET karo — kyunki ye ek lookup/filter call hai, create nahi.
        if (!empty($query)) {
            $response = $request->get($url, $query);
        } else {
            $response = match (strtoupper((string) $config->http_method)) {
                'GET'  => $request->get($url, $query),
                'POST' => $request->post($url, $body),
                default => throw new \RuntimeException("Unsupported method {$config->http_method} for {$apiCode}"),
            };
        }

        $durationMs = (int) ((microtime(true) - $startTime) * 1000);
        $logPayload = $this->responseForLog($response);

        Log::info("Oracle REST Response [{$apiCode}]", [
            'status' => $response->status(),
            'body'   => $logPayload,
        ]);

        ApiCallLogger::log([
            'provider'         => 'oracle',
            'process'          => $context['process'] ?? null,
            'reference'        => $context['reference'] ?? null,
            'operation'        => $context['operation'] ?? null,
            'api_code'         => $apiCode,
            'protocol'         => 'REST',
            'url'              => $url,
            'http_method'      => $config->http_method,
            'request_payload'  => !empty($query) ? $query : $body,
            'response_status'  => $response->status(),
            'response_payload' => $logPayload,
            'is_success'       => $response->successful(),
            'duration_ms'      => $durationMs,
        ]);

        return $response;
    }

    /**
     * SOAP call — XML payload aur response dono log hote hain (file log +
     * api_call_logs table, via ApiCallLogger). $context optional hai, jaisa
     * callRest() me.
     */
    public function callSoap(string $apiCode, string $xmlBody, string $operationName, array $context = []): \SimpleXMLElement
    {
        $config = $this->getConfig($apiCode);
        $url    = $this->fullUrl($config);

        // --- OUTGOING XML PAYLOAD LOG ---
        Log::info("Oracle SOAP Request [{$apiCode} :: {$operationName}]", [
            'url' => $url,
            'xml' => $xmlBody,
        ]);

        $startTime = microtime(true);

        $request = Http::timeout($config->timeout_seconds ?? 60)
            ->withHeaders([
                'Content-Type' => 'text/xml; charset=UTF-8',
                'SOAPAction'   => '',
            ]);

        $request = $this->applyAuth($request, $config);

        $response = $request->withBody($xmlBody, 'text/xml')->post($url);
        $durationMs = (int) ((microtime(true) - $startTime) * 1000);

        $rawBody = $response->body();
        $logBody = $this->truncate($rawBody);

        // --- RESPONSE XML LOG ---
        Log::info("Oracle SOAP Response [{$apiCode} :: {$operationName}]", [
            'status' => $response->status(),
            'xml'    => $logBody,
        ]);

        // Some Oracle SOAP services (confirmed: ORACLE_STANDARD_RECEIPT) return a
        // multipart/related (MTOM) MIME envelope instead of plain XML — the actual
        // <Envelope> is one part of that multipart body, wrapped in MIME boundary
        // markers and headers. Extract just the XML envelope before parsing, so both
        // plain-XML and MTOM-wrapped responses parse correctly either way.
        $xmlBodyExtracted = $rawBody;

        if (preg_match('/<([a-zA-Z0-9]+:)?Envelope\b.*<\/[a-zA-Z0-9]*:?Envelope>/is', $rawBody, $envelopeMatch)) {
            $xmlBodyExtracted = $envelopeMatch[0];
        }

        $xml = @simplexml_load_string($xmlBodyExtracted);
        $isFault = false;
        $faultString = null;

        if ($xml !== false) {
            $xml->registerXPathNamespace('env', 'http://schemas.xmlsoap.org/soap/envelope/');
            $fault = $xml->xpath('//env:Fault');

            if (!empty($fault)) {
                $isFault = true;
                $faultString = (string) ($xml->xpath('//*[local-name()="faultstring"]')[0] ?? 'Unknown SOAP fault');
            }
        }

        // Log BEFORE throwing — so failures (unparseable response, SOAP fault,
        // non-2xx) are captured in api_call_logs too, not just successes.
        ApiCallLogger::log([
            'provider'         => 'oracle',
            'process'          => $context['process'] ?? null,
            'reference'        => $context['reference'] ?? null,
            'operation'        => $context['operation'] ?? $operationName,
            'api_code'         => $apiCode,
            'protocol'         => 'SOAP',
            'url'              => $url,
            'http_method'      => 'POST',
            'request_payload'  => $xmlBody,
            'response_status'  => $response->status(),
            'response_payload' => $logBody,
            'is_success'       => $response->successful() && !$isFault && $xml !== false,
            'duration_ms'      => $durationMs,
        ]);

        if ($xml === false) {
            throw new \RuntimeException("Oracle SOAP [{$operationName}] returned unparseable response: " . mb_substr($rawBody, 0, 2000));
        }

        if ($isFault) {
            throw new \RuntimeException("Oracle SOAP [{$operationName}] failed with status {$response->status()}: {$faultString}");
        }

        if (!$response->successful()) {
            throw new \RuntimeException("Oracle SOAP [{$operationName}] failed with status {$response->status()}: " . mb_substr($response->body(), 0, 2000));
        }

        return $xml;
    }

    /** auth_type is matched case-insensitively ('basic', 'BASIC', ' Basic ' all work). */
    private function applyAuth(PendingRequest $request, object $config): PendingRequest
    {
        $authType = strtoupper(trim((string) ($config->auth_type ?? '')));

        return match ($authType) {
            'BASIC'          => $request->withBasicAuth((string) $config->username, (string) $config->password),
            'BEARER'         => $request->withToken((string) $config->bearer_token),
            'API_KEY_HEADER' => $request->withHeaders([$config->api_key_name => $config->api_key_value]),
            default          => $request,
        };
    }

    /** Decoded JSON for normal responses; a truncated string for very large ones (e.g. OIC on-hand). */
    private function responseForLog(Response $response)
    {
        $body = $response->body();

        if (strlen($body) > self::LOG_MAX_BYTES) {
            return $this->truncate($body);
        }

        return $response->json() ?? $body;
    }

    private function truncate(string $body): string
    {
        $len = strlen($body);

        return $len > self::LOG_MAX_BYTES
            ? substr($body, 0, self::LOG_MAX_BYTES) . "\n...[truncated, total {$len} bytes]"
            : $body;
    }
}