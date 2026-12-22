<?php

namespace App\Services;

use App\Models\OnHandStock;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class OnHandStockSyncService
{
    public const API_CODE = 'ORACLE_OIC_ONHAND_STOCK_SYNC';

    // 13 columns x 100 rows = 1300 params, MSSQL ki 2100 limit se safe
    private const UPSERT_CHUNK = 100;

    /**
     * Ek org ka on-hand stock Oracle se laake On_Hand_Stock me sync karta hai.
     *
     * @param bool $allowEmpty true tabhi dena jab pata ho ki org me sach me zero stock hai
     * @return array summary
     */
    public function syncOrg(
        string $orgCode,
        ?int $orgId = null,
        ?int $branchId = null,
        bool $allowEmpty = false
    ): array {
        $orgCode = trim($orgCode);
        if ($orgCode === '') {
            throw new RuntimeException('org_code is required');
        }

        // Same org ka sync overlap na ho
        $lock = Cache::lock('on_hand_sync:' . $orgCode, 900);
        if (! $lock->get()) {
            return ['org_code' => $orgCode, 'status' => 'skipped_locked'];
        }

        try {
            // Poore run ke liye EK hi timestamp: upsert aur zeroing dono isi se compare karte hain
            $runAt = Carbon::now()->startOfSecond();

            $rows = $this->fetchFromOracle($orgCode);

            [$records, $skipped] = $this->prepareRecords($rows, $orgCode, $orgId, $branchId, $runAt);

            // Safety: API glitch se empty aaye to poora stock zero na ho jaye
            if (count($records) === 0 && ! $allowEmpty) {
                $existing = OnHandStock::forOrg($orgCode)->where('onhand_qty', '>', 0)->count();
                if ($existing > 0) {
                    Log::warning('OnHandStockSync: empty response, zeroing skipped', [
                        'org_code' => $orgCode,
                        'existing_nonzero_rows' => $existing,
                    ]);

                    return [
                        'org_code' => $orgCode,
                        'status'   => 'empty_response_skipped',
                        'existing_nonzero_rows' => $existing,
                    ];
                }
            }

            $zeroed = 0;

            DB::transaction(function () use ($records, $orgCode, $orgId, $branchId, $runAt, &$zeroed) {
                foreach (array_chunk($records, self::UPSERT_CHUNK) as $chunk) {
                    OnHandStock::upsert(
                        $chunk,
                        ['org_code', 'item_code', 'subinventory_code', 'locator_code', 'lot_no'],
                        ['item_description', 'onhand_qty', 'uom', 'last_synced_at', 'updated_at']
                    );
                }

                // org_id / branch_id sirf tab update jab diye gaye ho (NULL se overwrite nahi)
                $meta = array_filter(
                    ['org_id' => $orgId, 'branch_id' => $branchId],
                    fn ($v) => $v !== null
                );
                if ($meta) {
                    OnHandStock::forOrg($orgCode)->update($meta);
                }

                // GREAT_ZERO API: jo row response me nahi aayi, Oracle me uska stock 0 ho chuka hai.
                // Upserted rows ka last_synced_at == $runAt hai, isliye sirf purani rows match hongi.
                $zeroed = OnHandStock::forOrg($orgCode)
                    ->where('onhand_qty', '!=', 0)
                    ->where(function ($q) use ($runAt) {
                        $q->whereNull('last_synced_at')->orWhere('last_synced_at', '<', $runAt);
                    })
                    ->update([
                        'onhand_qty'     => 0,
                        'last_synced_at' => $runAt,
                        'updated_at'     => $runAt,
                    ]);
            });

            $summary = [
                'org_code' => $orgCode,
                'status'   => 'ok',
                'api_rows' => count($rows),
                'upserted' => count($records),
                'skipped'  => $skipped,
                'zeroed'   => $zeroed,
            ];
            Log::info('OnHandStockSync done', $summary);

            return $summary;
        } finally {
            optional($lock)->release();
        }
    }

    // ------------------------------------------------------------------

    private function fetchFromOracle(string $orgCode): array
    {
        // NOTE: yahan api_configs se seedha padh raha hoon. Agar OracleApiConfigService me
        // getter hai to yahi ek jagah usse replace kar dena.
        $cfg = DB::table('api_configs')
            ->where('api_code', self::API_CODE)
            ->where('is_active', 1)
            ->first();

        if (! $cfg) {
            throw new RuntimeException('api_configs row not found/active: ' . self::API_CODE);
        }
        if (strtoupper((string) $cfg->auth_type) !== 'BASIC') {
            throw new RuntimeException('Unsupported auth_type: ' . $cfg->auth_type);
        }

        $url = rtrim($cfg->base_url, '/') . '/' . ltrim($cfg->endpoint_path, '/');

        $response = Http::withBasicAuth($cfg->username, $cfg->password)
            ->acceptJson()
            ->timeout(max((int) $cfg->timeout_seconds, 180))
            ->get($url, ['p_org_name' => $orgCode]);

        if (! $response->successful()) {
            throw new RuntimeException(
                "OIC on-hand API failed for {$orgCode}: HTTP {$response->status()} "
                . mb_substr($response->body(), 0, 500)
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException("OIC on-hand API returned non-JSON for {$orgCode}");
        }

        return $this->extractRows($json);
    }

    /**
     * OIC response ya to seedha array hota hai ya {"items":[...]} jaisa wrapper.
     */
    private function extractRows(array $json): array
    {
        if (array_is_list($json)) {
            return $json;
        }
        foreach (['items', 'Items', 'data', 'Data', 'rows', 'result'] as $key) {
            if (isset($json[$key]) && is_array($json[$key])) {
                return $json[$key];
            }
        }
        // ek hi row object aaya ho
        if (isset($json['ITEM_NUMBER'])) {
            return [$json];
        }

        throw new RuntimeException('Unrecognised OIC response shape, keys: ' . implode(',', array_keys($json)));
    }

    /**
     * Rows ko clean karta hai aur duplicate keys ko sum karta hai
     * (same batch me duplicate key aaya to MSSQL MERGE fail ho jata hai).
     */
    private function prepareRecords(
        array $rows,
        string $orgCode,
        ?int $orgId,
        ?int $branchId,
        Carbon $runAt
    ): array {
        $now     = $runAt;
        $merged  = [];
        $skipped = 0;

        foreach ($rows as $r) {
            $item   = trim((string) ($r['ITEM_NUMBER'] ?? ''));
            $sub    = trim((string) ($r['SUBINVENTORY_CODE'] ?? ''));
            $qtyRaw = $r['ONHAND_PRIMARY_QTY'] ?? null;
            $rowOrg = trim((string) ($r['ORGANIZATION_CODE'] ?? $orgCode));

            if ($item === '' || $sub === '' || ! is_numeric($qtyRaw) || strcasecmp($rowOrg, $orgCode) !== 0) {
                $skipped++;
                continue;
            }

            $locator = OnHandStock::normalizeLocator($r['LOCATOR'] ?? '');
            $lot     = OnHandStock::normalizeLot($r['LOT_NUMBER'] ?? '');
            $qty     = round((float) $qtyRaw, 3);

            $key = implode('|', [$orgCode, $item, $sub, $locator, $lot]);

            if (isset($merged[$key])) {
                $merged[$key]['onhand_qty'] = round($merged[$key]['onhand_qty'] + $qty, 3);
                continue;
            }

            $merged[$key] = [
                'org_id'            => $orgId,
                'org_code'          => $orgCode,
                'branch_id'         => $branchId,
                'item_code'         => $item,
                'item_description'  => mb_substr(trim((string) ($r['ITEM_DESCRIPTION'] ?? '')), 0, 255),
                'subinventory_code' => $sub,
                'locator_code'      => $locator,
                'lot_no'            => $lot,
                'onhand_qty'        => $qty,
                'uom'               => ($u = trim((string) ($r['PRIMARY_UOM_CODE'] ?? ''))) !== '' ? $u : null,
                'last_synced_at'    => $now,
                'created_at'        => $now,
                'updated_at'        => $now,
            ];
        }

        return [array_values($merged), $skipped];
    }
}