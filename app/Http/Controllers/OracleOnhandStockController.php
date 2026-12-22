<?php

namespace App\Http\Controllers;

use App\Services\OracleApiConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class OracleOnhandStockController extends Controller
{
    private const API_ONHAND = 'OIC_ONHAND_STOCK';
    private const API_ORGS   = 'inventory_organizations_lookup';

    private const ONHAND_TTL    = 300;       // 5 minutes
    private const ORG_TTL       = 6 * 3600;  // 6 hours
    private const ORG_CACHE_KEY = 'oracle-stock:inv-orgs';
    private const ORG_EXCLUDE   = ['M99_IMO']; // master org has no on-hand

    public function __construct(private OracleApiConfigService $api)
    {
    }

    /**
     * GET /api/oracle-stock/orgs[?refresh=1]
     * Branch dropdown. Store users (users.organization_code set) get only their own org, locked.
     */
    public function orgs(Request $request): JsonResponse
    {
        if ($own = $this->userOrg($request)) {
            return response()->json([
                'orgs'   => [['code' => $own, 'name' => $own, 'id' => null, 'store_code' => null]],
                'locked' => true,
            ]);
        }

        if ($request->boolean('refresh')) {
            Cache::forget(self::ORG_CACHE_KEY);
        }

        $cached = Cache::get(self::ORG_CACHE_KEY);
        if (is_array($cached) && $cached) {
            return response()->json(['orgs' => $cached, 'locked' => false, 'cached' => true]);
        }

        $limit  = 500;
        $offset = 0;
        $all    = [];

        try {
            for ($page = 0; $page < 20; $page++) {
                $res = $this->api->callRest(self::API_ORGS, [], [
                    'onlyData' => 'true', // string, not bool: a bool reaches Oracle as "1" and is rejected
                    'limit'    => $limit,
                    'offset'   => $offset,
                    'fields'   => 'OrganizationId,OrganizationCode,OrganizationName;invOrgParameters.organizationParameterDFF:storeCode',
                ], ['operation' => 'INVENTORY_ORGS', 'module' => 'ONHAND_STOCK']);

                if (!$res->successful()) {
                    Log::warning('Inventory org lookup non-2xx', ['status' => $res->status(), 'body' => mb_substr($res->body(), 0, 1000)]);
                    return response()->json([
                        'message' => "Oracle returned HTTP {$res->status()} for inventory organizations",
                        'detail'  => mb_substr(strip_tags($res->body()), 0, 500),
                    ], 502);
                }

                $items = $res->json('items');
                if (!is_array($items) || !$items) {
                    break;
                }
                foreach ($items as $it) {
                    $all[] = $it;
                }
                if (!$res->json('hasMore')) {
                    break;
                }
                $offset += $limit;
            }
        } catch (\Throwable $e) {
            Log::error('Inventory org lookup failed', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'Inventory organization lookup failed: ' . $e->getMessage()], 502);
        }

        $exclude = array_flip(self::ORG_EXCLUDE);

        $orgs = collect($all)
            ->filter(fn ($o) => is_array($o) && !empty($o['OrganizationCode']))
            ->map(fn ($o) => [
                'code'       => strtoupper(trim($o['OrganizationCode'])),
                'name'       => trim((string) ($o['OrganizationName'] ?? '')),
                'id'         => $o['OrganizationId'] ?? null,
                'store_code' => $this->storeCode($o),
            ])
            ->reject(fn ($o) => isset($exclude[$o['code']]))
            ->unique('code')->sortBy('code')->values()->all();

        if (!$orgs) {
            // Never cache an empty list; surface the reason
            return response()->json([
                'orgs'    => [],
                'locked'  => false,
                'message' => 'Oracle returned 0 inventory organizations (' . count($all) . ' raw rows).',
            ]);
        }

        try {
            Cache::put(self::ORG_CACHE_KEY, $orgs, self::ORG_TTL);
        } catch (\Throwable $e) {
            Log::warning('Org list cache put failed', ['error' => $e->getMessage()]);
        }

        return response()->json(['orgs' => $orgs, 'locked' => false, 'cached' => false]);
    }

    /**
     * GET /api/oracle-stock/onhand?org=WHM99[&refresh=1]
     * Lot-wise on-hand stock (qty > 0) from OIC flow M99_ITEM_ONHAN_INVEN_GREAT_ZERO.
     */
    public function onhand(Request $request): JsonResponse
    {
        $request->validate([
            'org' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_\-]+$/'],
        ]);

        $org = strtoupper(trim((string) $request->query('org')));

        // Store users can only read their own org, whatever the query string says
        $own = $this->userOrg($request);
        if ($own && $own !== $org) {
            return response()->json(['message' => "You can only view stock for {$own}."], 403);
        }

        $key = "oracle-onhand:{$org}";

        if ($request->boolean('refresh')) {
            Cache::forget($key);
        }

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return response()->json($cached + ['cached' => true]);
        }

        try {
            $res = $this->api->callRest(self::API_ONHAND, [], ['p_org_name' => $org], [
                'operation' => 'ONHAND_STOCK_GET',
                'module'    => 'ONHAND_STOCK',
                'reference' => $org,
            ]);
        } catch (\Throwable $e) {
            Log::error('OIC onhand request failed', ['org' => $org, 'error' => $e->getMessage()]);
            return response()->json(['message' => 'OIC on-hand request failed: ' . $e->getMessage()], 502);
        }

        // Some OIC flows return 204 / 404 when the query has no rows
        if ($res->status() === 204 || ($res->status() === 404 && $this->looksLikeNoData($res->body()))) {
            return response()->json($this->storeOnhand($key, $org, []));
        }

        if (!$res->successful()) {
            Log::warning('OIC onhand non-2xx', ['org' => $org, 'status' => $res->status(), 'body' => mb_substr($res->body(), 0, 1000)]);
            return response()->json([
                'message' => "OIC returned HTTP {$res->status()}",
                'detail'  => mb_substr(strip_tags($res->body()), 0, 500),
            ], 502);
        }

        $raw = $this->extractRows($res->body());
        if ($raw === null) {
            Log::warning('OIC onhand unparseable body', ['org' => $org, 'body' => mb_substr($res->body(), 0, 1000)]);
            return response()->json(['message' => 'OIC response is not valid JSON.'], 502);
        }

        $rows = [];
        foreach ($raw as $r) {
            if (is_array($r) && isset($r['ITEM_NUMBER'])) {
                $rows[] = $this->mapRow($r);
            }
        }

        return response()->json($this->storeOnhand($key, $org, $rows));
    }

    /** Org code assigned to the logged-in user (store users), or null for HO/admin users. */
    private function userOrg(Request $request): ?string
    {
        $code = strtoupper(trim((string) ($request->user()?->organization_code ?? '')));
        return $code !== '' ? $code : null;
    }

    /** storeCode from invOrgParameters → organizationParameterDFF; children may be a list or {items: [...]}. */
    private function storeCode(array $org): ?string
    {
        $params = $org['invOrgParameters'] ?? null;
        $params = is_array($params) && isset($params['items']) ? $params['items'] : $params;
        if (!is_array($params) || !$params) return null;

        $first = array_is_list($params) ? ($params[0] ?? null) : $params;
        $dff   = is_array($first) ? ($first['organizationParameterDFF'] ?? null) : null;
        $dff   = is_array($dff) && isset($dff['items']) ? $dff['items'] : $dff;
        if (!is_array($dff) || !$dff) return null;

        $row  = array_is_list($dff) ? ($dff[0] ?? null) : $dff;
        $code = is_array($row) ? trim((string) ($row['storeCode'] ?? '')) : '';

        return $code !== '' ? $code : null;
    }

    /** Accepts a JSON list, a wrapped object ({items|data|rows: [...]}), a single row, or bare comma-joined objects. */
    private function extractRows(string $body): ?array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }

        $json = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE && str_starts_with($body, '{')) {
            $json = json_decode('[' . rtrim($body, ", \n\r\t") . ']', true);
        }

        if (!is_array($json)) {
            return null;
        }

        if (array_is_list($json)) {
            return $json;
        }

        if (isset($json['ITEM_NUMBER'])) {
            return [$json];
        }

        foreach (['items', 'data', 'rows', 'Items', 'response'] as $k) {
            if (isset($json[$k]) && is_array($json[$k])) {
                return array_is_list($json[$k]) ? $json[$k] : [$json[$k]];
            }
        }

        foreach ($json as $v) {
            if (is_array($v) && array_is_list($v)) {
                return $v;
            }
        }

        return [];
    }

    private function mapRow(array $r): array
    {
        $qty       = $this->num($r['ONHAND_PRIMARY_QTY'] ?? null) ?? 0.0;
        $lotRate   = $this->num($r['BASIC_RATE_AT_LOT'] ?? null);
        $lotMrp    = $this->num($r['MRP_AT_LOT'] ?? null);
        $basicRate = $this->num($r['BASIC_RATE_ITEM_MASTER'] ?? null);
        $mrp       = $this->num($r['MRP_ITEM_MASTER'] ?? null);

        $rate   = $lotRate ?? $basicRate;
        $effMrp = $lotMrp ?? $mrp;

        return [
            'org'        => trim((string) ($r['ORGANIZATION_CODE'] ?? '')),
            'item'       => trim((string) ($r['ITEM_NUMBER'] ?? '')),
            'desc'       => trim((string) ($r['ITEM_DESCRIPTION'] ?? '')),
            'subinv'     => trim((string) ($r['SUBINVENTORY_CODE'] ?? '')),
            'locator'    => trim((string) ($r['LOCATOR'] ?? '')),
            'lot'        => trim((string) ($r['LOT_NUMBER'] ?? '')),
            'uom'        => trim((string) ($r['PRIMARY_UOM_CODE'] ?? '')),
            'qty'        => $qty,
            'lot_rate'   => $lotRate,
            'lot_mrp'    => $lotMrp,
            'basic_rate' => $basicRate,
            'sale_rate'  => $this->num($r['SALE_RATE_ITEM_MASTER'] ?? null),
            'mrp'        => $mrp,
            'rate'       => $rate,
            'eff_mrp'    => $effMrp,
            'value'      => $rate !== null ? round($qty * $rate, 2) : null,
            'mrp_value'  => $effMrp !== null ? round($qty * $effMrp, 2) : null,
            'vendor'     => trim((string) ($r['VENDOR_NAME'] ?? '')),
            'cat_code'   => trim((string) ($r['LEAF_CATEGORY_CODE'] ?? '')),
            'cat_path'   => trim((string) ($r['LEAF_CATEGORY_NAME_PATH'] ?? '')),
        ];
    }

    private function num($v): ?float
    {
        if ($v === null) return null;
        $v = str_replace(',', '', trim((string) $v));
        return ($v === '' || !is_numeric($v)) ? null : (float) $v;
    }

    private function looksLikeNoData(string $body): bool
    {
        $b = strtolower($body);
        return $body === '' || str_contains($b, 'no data') || str_contains($b, 'not found') || str_contains($b, 'no record');
    }

    private function storeOnhand(string $key, string $org, array $rows): array
    {
        $payload = [
            'org'        => $org,
            'count'      => count($rows),
            'fetched_at' => now()->toIso8601String(),
            'rows'       => $rows,
        ];

        try {
            Cache::put($key, $payload, self::ONHAND_TTL);
        } catch (\Throwable $e) {
            Log::warning('OIC onhand cache put failed', ['org' => $org, 'error' => $e->getMessage()]);
        }

        return $payload + ['cached' => false];
    }
}