<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OracleOrgResolver
{
    private const API_CODE = 'inventory_organizations_lookup';
    // v2: cached value is now a list with names (the old key held a code => id map)
    private const CACHE_KEY = 'oracle:inv-orgs:v2';
    private const TTL_SECONDS = 86400;
    private const PAGE_LIMIT = 500;
    private const MAX_PAGES = 20;

    /**
     * Oracle OrganizationId for an org code (e.g. WHM99). Cached; refreshed once if the code is not found.
     */
    public function idFor(string $orgCode): int
    {
        $code = strtoupper(trim($orgCode));

        $map = $this->map();
        if (!isset($map[$code])) {
            $map = $this->map(true); // a new org may have been added in Oracle
        }

        if (!isset($map[$code])) {
            throw new RuntimeException("Org code '{$code}' not found in Oracle inventory organizations.");
        }

        return (int) $map[$code];
    }

    /**
     * @return array<string,int>  OrganizationCode => OrganizationId
     */
    public function map(bool $refresh = false): array
    {
        $map = [];
        foreach ($this->all($refresh) as $org) {
            $map[$org['code']] = $org['id'];
        }

        return $map;
    }

    /**
     * @return array<int,array{code:string,name:string,id:int}>  sorted by code
     */
    public function all(bool $refresh = false): array
    {
        if ($refresh) {
            Cache::forget(self::CACHE_KEY);
        }

        // A failed fetch throws, so nothing wrong ever gets cached
        return Cache::remember(self::CACHE_KEY, self::TTL_SECONDS, fn () => $this->fetch());
    }

    private function fetch(): array
    {
        $config = DB::table('api_configs')
            ->where('api_code', self::API_CODE)
            ->where('is_active', 1)
            ->first();

        if (!$config) {
            throw new RuntimeException('api_configs row ' . self::API_CODE . ' is missing or inactive.');
        }

        $url = rtrim($config->base_url, '/') . $config->endpoint_path;

        $params = json_decode((string) $config->default_query_params, true) ?: [];
        foreach ($params as $k => $v) {
            if (is_bool($v)) {
                $params[$k] = $v ? 'true' : 'false'; // Oracle rejects onlyData=1
            }
        }

        $byCode = [];
        $offset = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $resp = Http::withBasicAuth($config->username, $config->password)
                ->acceptJson()
                ->timeout((int) ($config->timeout_seconds ?: 60))
                ->get($url, array_merge($params, ['limit' => self::PAGE_LIMIT, 'offset' => $offset]));

            if (!$resp->successful()) {
                throw new RuntimeException('Org lookup failed: HTTP ' . $resp->status() . ' ' . mb_substr($resp->body(), 0, 300));
            }

            $body = $resp->json() ?? [];

            foreach ($body['items'] ?? [] as $item) {
                $code = strtoupper(trim((string) ($item['OrganizationCode'] ?? '')));
                $id   = $item['OrganizationId'] ?? null;

                if ($code !== '' && $id) {
                    $byCode[$code] = [
                        'code' => $code,
                        'name' => trim((string) ($item['OrganizationName'] ?? '')),
                        'id'   => (int) $id,
                    ];
                }
            }

            if (empty($body['hasMore'])) {
                break;
            }

            $offset += self::PAGE_LIMIT;
        }

        if (!$byCode) {
            throw new RuntimeException('Org lookup returned no organizations.');
        }

        ksort($byCode);

        return array_values($byCode);
    }
}