<?php

namespace App\Services\Oracle;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Warehouse team ne jo shipments approve kiye hain unki list
 * (api_configs: WMS_APPROVED_SHIPMENT_REPORT). Store receiving list isse filter hogi.
 */
class ApprovedShipmentService
{
    private const API_CODE  = 'WMS_APPROVED_SHIPMENT_REPORT';
    private const MAX_PAGES = 50;   // safety cap, infinite loop se bachne ke liye
    private const PER_PAGE  = 100;

    /**
     * @return string[] approved shipment numbers (strings)
     * @throws RuntimeException API/config fail ho to (caller ko khali list nahi, error dikhana hai)
     */
    public function approvedShipmentNumbers(string $orgCode): array
    {
        return array_map('strval', array_keys($this->approvedShipments($orgCode)));
    }

    /**
     * shipment_number => approved_on (API ka string, e.g. "2026-10-23 15:06:15", ya null)
     * NOTE: numeric shipment numbers PHP array me int key ban jaate hain — compare karte waqt (string) cast karo.
     *
     * @throws RuntimeException
     */
    public function approvedShipments(string $orgCode): array
    {
        $orgCode = strtoupper(trim($orgCode));
        if ($orgCode === '') {
            throw new RuntimeException('Organization code missing');
        }

        // 30 sec cache: ek search me baar-baar API na jaye. Exception cache nahi hota.
        return Cache::remember("approved_shipments:{$orgCode}", 30, fn () => $this->fetchAll($orgCode));
    }

    private function loadConfig(): object
    {
        $cfg = DB::connection('sqlsrv')
            ->table('cpdb.dbo.api_configs')
            ->where('api_code', self::API_CODE)
            ->where('is_active', 1)
            ->first();

        if (!$cfg) {
            throw new RuntimeException('API config ' . self::API_CODE . ' nahi mila ya inactive hai');
        }

        return $cfg;
    }

    private function fetchAll(string $orgCode): array
    {
        $cfg = $this->loadConfig();

        $url     = rtrim((string) $cfg->base_url, '/') . '/' . ltrim((string) $cfg->endpoint_path, '/');
        $method  = strtoupper((string) ($cfg->http_method ?: 'POST'));
        $timeout = (int) ($cfg->timeout_seconds ?: 20);
        $headers = [];
        if (!empty($cfg->default_headers)) {
            $decoded = json_decode((string) $cfg->default_headers, true);
            $headers = is_array($decoded) ? $decoded : [];
        }

        $map      = [];
        $page     = 1;
        $lastPage = 1;

        do {
            $req = Http::withHeaders($headers)->acceptJson()->timeout($timeout);

            if (strtoupper((string) $cfg->auth_type) === 'BASIC') {
                $req = $req->withBasicAuth((string) $cfg->username, (string) $cfg->password);
            }

            $res = $req->retry(2, 500, throw: false)->send($method, $url, [
                'json' => [
                    'organization_code' => $orgCode,
                    'page'              => $page,
                    'per_page'          => self::PER_PAGE,
                ],
            ]);

            if (!$res->successful() || $res->json('status') !== true) {
                Log::error('approved-shipment-report failed', [
                    'org'  => $orgCode,
                    'page' => $page,
                    'http' => $res->status(),
                    'body' => mb_substr($res->body(), 0, 500),
                ]);
                throw new RuntimeException('Approval service se data nahi aa paya');
            }

            foreach ((array) $res->json('data', []) as $row) {
                $n = trim((string) ($row['shipment_number'] ?? ''));
                if ($n === '') {
                    continue;
                }

                $on = trim((string) ($row['approved_on'] ?? '')) ?: null;

                // Same shipment kai baar aaye to sabse latest approved_on (delay rule me conservative)
                if (!array_key_exists($n, $map) || ($on !== null && ($map[$n] === null || $on > $map[$n]))) {
                    $map[$n] = $on;
                }
            }

            $lastPage = (int) $res->json('meta.last_page', 1);
            $page++;
        } while ($page <= $lastPage && $page <= self::MAX_PAGES);

        return $map;
    }
}