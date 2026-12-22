<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OracleAuthService
{
    protected string $baseUrl;
    protected string $username;
    protected string $password;

    protected array $config = [];

    public function __construct()
    {
        // Load API configuration dynamically from central MSSQL 'cpdb.dbo.api_configs' multi-row setup (cached for 1 hour)
        $this->config = Cache::remember('oracle_api_config_mssql', 3600, function () {
            try {
                // Querying existing central MSSQL table rows: [cpdb].[dbo].[api_configs]
                $rows = DB::connection('sqlsrv')
                    ->table('api_configs')
                    ->where(function ($query) {
                        $query->where('api_code', 'LIKE', 'ORACLE_%')
                              ->orWhere('api_name', 'LIKE', '%Oracle%');
                    })
                    ->where('is_active', 1)
                    ->get();

                if ($rows->isNotEmpty()) {
                    $endpoints = [];
                    $firstRow  = $rows->first();

                    foreach ($rows as $row) {
                        $code = strtoupper($row->api_code);
                        $path = $row->endpoint_path;

                        if (str_contains($code, 'PARTY') || str_contains($code, 'HUB') || str_contains($code, 'ORG')) {
                            $endpoints['hub_organizations'] = $path;
                        } elseif (str_contains($code, 'ACCOUNT') || str_contains($code, 'ACCT')) {
                            $endpoints['customer_account'] = $path;
                        } elseif (str_contains($code, 'SET_ID') || str_contains($code, 'SETID')) {
                            $endpoints['set_id_assignments'] = $path;
                        } elseif (str_contains($code, 'PROFILE') || str_contains($code, 'REF')) {
                            $endpoints['receivables_customer_profile'] = $path;
                        } elseif (str_contains($code, 'INVOICE') || str_contains($code, 'AR')) {
                            $endpoints['receivables_invoices'] = $path;
                        }
                    }

                    return [
                        'base_url'           => rtrim($firstRow->base_url, '/'),
                        'username'           => $firstRow->username,
                        'password'           => $firstRow->password,
                        'bearer_token'       => $firstRow->bearer_token,
                        'timeout_seconds'    => $firstRow->timeout_seconds ?? 30,
                        'business_unit'      => config('oracle.defaults.business_unit', 'M99 BU'),
                        'set_code'           => config('oracle.defaults.set_code', 'M99_IND_BU'),
                        'revenue_account'    => config('oracle.defaults.revenue_account'),
                        'receivable_account' => config('oracle.defaults.receivable_account'),
                        'endpoints'          => array_merge(config('oracle.endpoints'), config('oracle.soap_services'), $endpoints),
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning("Failed to fetch MSSQL api_configs rows, falling back to config/oracle.php: " . $e->getMessage());
            }

            // Fallback to static config/oracle.php if MSSQL query is unavailable
            return [
                'base_url'           => config('oracle.base_url'),
                'username'           => config('oracle.username'),
                'password'           => config('oracle.password'),
                'timeout_seconds'    => 30,
                'business_unit'      => config('oracle.defaults.business_unit'),
                'set_code'           => config('oracle.defaults.set_code'),
                'revenue_account'    => config('oracle.defaults.revenue_account'),
                'receivable_account' => config('oracle.defaults.receivable_account'),
                'endpoints'          => array_merge(config('oracle.endpoints'), config('oracle.soap_services')),
            ];
        });

        $this->baseUrl  = $this->config['base_url'];
        $this->username = $this->config['username'];
        $this->password = $this->config['password'];
    }

    public function getConfigParam(string $key, $default = null)
    {
        return $this->config[$key] ?? $default;
    }

    /**
     * Get pre-configured HTTP client with Basic Authentication
     */
    public function restClient()
    {
        return Http::withBasicAuth($this->username, $this->password)
            ->acceptJson()
            ->contentType('application/json');
    }

    /**
     * Send SOAP XML Request to Oracle Cloud endpoint
     */
    public function sendSoapRequest(string $endpointUri, string $xmlPayload): string
    {
        $fullUrl = str_starts_with($endpointUri, 'http') ? $endpointUri : rtrim($this->baseUrl, '/') . '/' . ltrim($endpointUri, '/');
        
        Log::info("Sending SOAP Request to: {$fullUrl}");

        $response = Http::withBasicAuth($this->username, $this->password)
            ->withHeaders([
                'Content-Type' => 'text/xml;charset=UTF-8',
            ])
            ->withBody($xmlPayload, 'text/xml')
            ->post($fullUrl);

        if (!$response->successful()) {
            Log::error("SOAP Error [{$response->status()}]: " . $response->body());
            throw new \Exception("Oracle SOAP API failed with status {$response->status()}: " . $response->body());
        }

        return $response->body();
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }
}
