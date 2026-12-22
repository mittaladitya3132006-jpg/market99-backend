<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Generic, provider-agnostic outbound API call logger.
 *
 * Writes to api_call_logs. Used by OracleApiConfigService for every Oracle
 * REST/SOAP call, and can be called directly by ANY other service that makes
 * outbound API calls (Paytm ECR, GST lookup, WhatsApp, etc.) — it has no
 * Oracle-specific knowledge.
 *
 * Never throws — a logging failure must never break the actual API call it's
 * logging. Failures fall back to the regular file log.
 */
class ApiCallLogger
{
    public static function log(array $data): void
    {
        try {
            DB::connection('sqlsrv')->table('api_call_logs')->insert([
                'provider'         => $data['provider'],
                'process'          => $data['process'] ?? null,
                'reference'        => $data['reference'] ?? null,
                'operation'        => $data['operation'] ?? null,
                'api_code'         => $data['api_code'] ?? null,
                'protocol'         => $data['protocol'],
                'url'              => $data['url'],
                'http_method'      => $data['http_method'] ?? null,
                'request_payload'  => self::toStorable($data['request_payload'] ?? null),
                'response_status'  => $data['response_status'] ?? null,
                'response_payload' => self::toStorable($data['response_payload'] ?? null),
                'is_success'       => $data['is_success'] ?? false,
                'duration_ms'      => $data['duration_ms'] ?? null,
                'created_at'       => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('ApiCallLogger: failed to write api_call_logs row', [
                'provider' => $data['provider'] ?? 'unknown',
                'error'    => $e->getMessage(),
            ]);
        }
    }

    protected static function toStorable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : json_encode($value);
    }
}