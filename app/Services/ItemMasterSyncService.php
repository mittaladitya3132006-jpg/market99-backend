<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Item master sync (.tech server -> m99itemmaster).
 *
 *   sync()                     INCREMENTAL: only items created / changed since the last successful run (upsert)
 *   sync(null, true)           FULL: every item (upsert), then items the server no longer has are removed
 *   sync('ITEM001')            ONE item (upsert); nothing else in the table is touched
 *
 * Nothing is deleted before the data has arrived, and a failed run changes nothing (the watermark only moves
 * forward after every page was saved), so the next run simply retries the same window.
 *
 * Needs (once):  unique index on m99itemmaster.itemCode, table sync_state  (SQL in the docs of this change)
 *
 * The .tech API filters on ITS column last_update ("updated_after", Y-m-d H:i:s, in the .tech server's timezone), so the
 * watermark is the newest last_update the API returned (the .tech clock, never ours). If the API ignores the filter
 * the run still works, it just fetches everything (a warning is logged).
 */
class ItemMasterSyncService
{
    private const API_CODE        = 'ITEM_MASTER_SYNC';
    private const STATE_KEY       = 'item_master_watermark';
    private const BATCH_LIMIT     = 2000;
    private const OVERLAP_MINUTES = 10;     // re-read a little before the watermark (clock differences, same-second changes)
    private const MAX_PARAMS      = 2000;   // SQL Server allows 2100 parameters per statement
    private const RETRY_DELAYS      = [2, 6, 15];            // incremental ticks and single items: a short blip passes by itself, the next tick is 15 minutes away anyway
    private const RETRY_DELAYS_FULL = [5, 15, 30, 60, 120];  // a full run needs ~20 pages in a row and is worth waiting for (about 4 minutes in total)

    private int $retries = 0;                   // retries used in the current run
    private array $retryDelays = self::RETRY_DELAYS;
    private ?bool $hasLastUpdate = null;        // does m99itemmaster have the last_update column yet? (checked once per run)

    public function __construct(
        protected ApiConfigService $apiConfigService
    ) {}

    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    public function sync(?string $itemCode = null, bool $full = false): array
    {
        set_time_limit(0);
        ini_set('max_execution_time', '0');
        $logId = null;
        $this->retries = 0;
        $this->hasLastUpdate = null;
        $this->retryDelays = self::RETRY_DELAYS;

        try {
            $logId = DB::table('sync_logs')->insertGetId([
                'sync_type'  => self::API_CODE,
                'started_at' => $this->nowStr(),
                'created_at' => $this->nowStr(),
            ]);

            /* ------------------------------ ONE ITEM ------------------------------ */
            if (!empty($itemCode)) {
                $apiResult = $this->callApi(['item_code' => (string) $itemCode]);
                $rows      = $this->extractRowsFromApiResult($apiResult);
                $saved     = $this->upsertBatch($rows)['saved'];

                $this->finishLog($logId, true, $saved, 'Item master synced successfully (single item' . ($this->retries ? ", {$this->retries} retries" : '') . ')');
                Log::info('Item master sync completed successfully', ['mode' => 'item_code', 'item_code' => $itemCode, 'total_saved' => $saved]);

                return [
                    'success' => true, 'message' => 'Item master synced successfully.', 'mode' => 'item_code', 'since' => null,
                    'total_saved' => $saved, 'api_calls' => 1, 'removed' => 0, 'retries' => $this->retries, 'status_code' => 200,
                ];
            }

            /* ------------------------- INCREMENTAL OR FULL ------------------------ */
            $watermark = $full ? null : $this->readWatermark();
            $since     = $watermark ? Carbon::parse($watermark)->subMinutes(self::OVERLAP_MINUTES)->format('Y-m-d H:i:s') : null;
            $mode      = $since === null ? 'full' : 'incremental';
            if ($mode === 'full') {
                $this->retryDelays = self::RETRY_DELAYS_FULL;
            }

            $totalSaved = 0;
            $skipped    = 0;
            $apiCalls   = 0;
            $lastId     = 0;
            $maxStamp   = null;                         // newest change time the SERVER reported (not our clock)
            $seen       = [];                           // full mode: every item code the server returned

            do {
                $body = ['last_id' => $lastId, 'limit' => self::BATCH_LIMIT];
                if ($since !== null) {
                    $body['updated_after'] = $since;
                }

                $json = $this->extractRowsFromApiResult($this->callApi($body), true);
                $apiCalls++;

                if ($since !== null && $apiCalls === 1 && array_key_exists('updated_after_used', $json) && $json['updated_after_used'] === null) {
                    Log::warning('Item master incremental sync: the API did not apply "updated_after" (updated_after_used is null), everything is fetched', ['sent' => $since]);
                }

                $rows       = $json['data'] ?? [];
                $hasMore    = (bool) ($json['has_more'] ?? false);
                $nextLastId = $json['next_last_id'] ?? null;

                $res = $this->upsertBatch($rows);
                $totalSaved += $res['saved'];
                $skipped    += $res['skipped'];
                if ($res['maxStamp'] !== null && ($maxStamp === null || $res['maxStamp'] > $maxStamp)) {
                    $maxStamp = $res['maxStamp'];
                }
                if ($mode === 'full') {
                    foreach ($res['codes'] as $c) {
                        $seen[$c] = true;
                    }
                }

                if (!$hasMore) {
                    break;
                }
                // has_more without a usable next_last_id would end the run half way and still report success: fail instead
                if (empty($nextLastId) || (int) $nextLastId <= $lastId) {
                    throw new \RuntimeException('Item master API paging did not advance (has_more is true, last_id ' . $lastId . ', next_last_id ' . var_export($nextLastId, true) . ').');
                }
                $lastId = (int) $nextLastId;
            } while (true);

            // full run: only now, with the complete list in hand, drop what the server no longer has
            $removed = $mode === 'full' ? $this->removeMissing($seen) : 0;

            // incremental run that returned most of the table: the API is probably ignoring "updated_after"
            if ($mode === 'incremental') {
                $localCount = (int) DB::table('m99itemmaster')->count();
                if ($localCount > 200 && $totalSaved > $localCount * 0.5) {
                    Log::warning('Item master incremental sync fetched most of the table: the API probably ignores "updated_after"', ['fetched' => $totalSaved, 'local' => $localCount]);
                }
            }

            // the watermark moves only after EVERYTHING above succeeded
            $watermarkSaved = true;
            $noStamp        = false;
            if ($maxStamp !== null && ($watermark === null || $maxStamp > $watermark)) {
                $watermarkSaved = $this->saveWatermark($maxStamp);
            } elseif ($mode === 'full' && $maxStamp === null) {
                $noStamp        = $totalSaved > 0;       // rows came, but none carried a last_update
                $watermarkSaved = $watermark !== null;   // an empty full answer sets nothing
            }

            $message = "Item master synced successfully ({$mode}" . ($since ? ", since {$since}" : '') . ($this->retries ? ", {$this->retries} retries" : '') . ")";
            if ($noStamp) {
                $message .= ' - the API rows carry no last_update: the next run will be a full run';
            } elseif (!$watermarkSaved) {
                $message .= ' - sync_state table missing: every run will be a full run until it is created';
            }
            $this->finishLog($logId, true, $totalSaved, $message);

            Log::info('Item master sync completed successfully', ['mode' => $mode, 'since' => $since, 'total_saved' => $totalSaved, 'removed' => $removed, 'skipped_blank' => $skipped, 'api_calls' => $apiCalls]);

            return [
                'success' => true, 'message' => 'Item master synced successfully.', 'mode' => $mode, 'since' => $since,
                'total_saved' => $totalSaved, 'api_calls' => $apiCalls, 'removed' => $removed, 'skipped_blank' => $skipped,
                'watermark_saved' => $watermarkSaved, 'retries' => $this->retries, 'status_code' => 200,
            ];
        } catch (Throwable $e) {
            if ($logId) {
                $this->finishLog($logId, false, null, $e->getMessage());
            }

            Log::error('Item master sync exception', ['message' => $e->getMessage(), 'line' => $e->getLine(), 'file' => $e->getFile()]);

            return ['success' => false, 'message' => $e->getMessage(), 'status_code' => 500];
        }
    }

    /* ---------------------------------------------------------------------- api call */

    /** One API call; a short network blip (see isTransient) is retried a few times before the run is given up. */
    private function callApi(array $body): array
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                $result = $this->apiConfigService->call(self::API_CODE, $body);
            } catch (Throwable $e) {
                $result = ['success' => false, 'message' => $e->getMessage()];
            }

            if (($result['success'] ?? false) || !$this->isTransient($result) || $attempt >= count($this->retryDelays)) {
                return $result;
            }

            $wait = $this->retryDelays[$attempt];
            $this->retries++;
            Log::warning('Item master API call failed, retrying', ['attempt' => $attempt + 1, 'wait_seconds' => $wait, 'status_code' => $result['status_code'] ?? null, 'message' => substr((string) ($result['message'] ?? ''), 0, 200)]);
            $this->pause($wait);
        }
    }

    /** Connection level problems and "try again later" answers. A refused key (401/403), a wrong address (404) or bad data (4xx) are NOT retried. */
    private function isTransient(array $result): bool
    {
        $status = (int) ($result['status_code'] ?? 0);
        if (in_array($status, [408, 425, 429, 500, 502, 503, 504], true)) {
            return true;
        }
        if ($status >= 400 && $status < 500) {
            return false;
        }

        $m = strtolower((string) ($result['message'] ?? ''));

        return (bool) preg_match('/curl error (6|7|18|28|35|52|55|56)\b/', $m)
            || str_contains($m, 'timed out')
            || str_contains($m, 'connection was aborted')
            || str_contains($m, 'connection reset')
            || str_contains($m, 'could not resolve');
    }

    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    private function finishLog(int $logId, bool $ok, ?int $rows, string $message): void
    {
        $data = ['success' => $ok ? 1 : 0, 'message' => $message, 'finished_at' => $this->nowStr(), 'updated_at' => $this->nowStr()];
        if ($rows !== null) {
            $data['total_rows'] = $rows;
        }
        DB::table('sync_logs')->where('id', $logId)->update($data);
    }

    /* ----------------------------------------------------------------- watermark */

    private function readWatermark(): ?string
    {
        try {
            $v = DB::table('sync_state')->where('state_key', self::STATE_KEY)->value('state_value');

            return $v ? (string) $v : null;
        } catch (Throwable $e) {
            Log::warning('Item master sync: could not read sync_state, running a full sync', ['message' => $e->getMessage()]);

            return null;
        }
    }

    private function saveWatermark(string $value): bool
    {
        try {
            DB::table('sync_state')->upsert(
                [['state_key' => self::STATE_KEY, 'state_value' => $value, 'updated_at' => $this->nowStr()]],
                ['state_key'],
                ['state_value', 'updated_at']
            );

            return true;
        } catch (Throwable $e) {
            Log::warning('Item master sync: could not save the watermark', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /* -------------------------------------------------------------------- remove */

    /** Full run only: delete local items the server did not return. A suspiciously short answer deletes nothing. */
    private function removeMissing(array $seen): int
    {
        $local = DB::table('m99itemmaster')->pluck('itemCode')->all();
        $gone  = [];
        foreach ($local as $code) {
            if (!isset($seen[strtolower(trim((string) $code))])) {
                $gone[] = $code;
            }
        }

        $limit = max(50, (int) (count($local) * 0.2));
        if (count($gone) > $limit) {
            Log::warning('Item master full sync: too many local items are missing in the API answer, nothing was removed', ['missing' => count($gone), 'local' => count($local), 'seen' => count($seen)]);

            return 0;
        }

        foreach (array_chunk($gone, 1000) as $chunk) {
            DB::table('m99itemmaster')->whereIn('itemCode', $chunk)->delete();
        }

        return count($gone);
    }

    /* -------------------------------------------------------------------- upsert */

    /**
     * @return array{saved:int, skipped:int, maxStamp:?string, codes:array<int,string>}
     */
    private function upsertBatch(array $rows): array
    {
        $data     = [];
        $skipped  = 0;
        $maxStamp = null;
        $nowStr   = $this->nowStr();
        $withLast = $this->hasLastUpdateColumn();

        foreach ($rows as $row) {
            $mapped = $this->mapRow($row, $nowStr, $withLast);
            if ($mapped['itemCode'] === '') {
                $skipped++;
                continue;
            }
            // newest change time as reported by the server: last_update is the column the API filters on, so it alone decides
            // the watermark (a wrong updatedOn, e.g. a future date, must never push it forward)
            $stamps = array_key_exists('last_update', $row)
                ? [$this->normalizeDateTime($row['last_update'])]
                : [$this->normalizeDateTime($row['updatedOn'] ?? null), $this->normalizeDateTime($row['created_on'] ?? null)];
            foreach ($stamps as $stamp) {
                if ($stamp !== null && ($maxStamp === null || $stamp > $maxStamp)) {
                    $maxStamp = $stamp;
                }
            }
            $data[strtolower($mapped['itemCode'])] = $mapped;   // the same code twice in one page: the last one wins (MERGE refuses duplicates)
        }

        $data = array_values($data);
        if ($data) {
            $columns   = count($data[0]);
            $chunkSize = max(1, (int) floor(self::MAX_PARAMS / $columns));
            // created_on is written when the item is new and never overwritten afterwards
            $update = array_values(array_diff(array_keys($data[0]), ['itemCode', 'created_on']));

            foreach (array_chunk($data, $chunkSize) as $chunk) {
                DB::table('m99itemmaster')->upsert($chunk, ['itemCode'], $update);
            }
        }

        return ['saved' => count($data), 'skipped' => $skipped, 'maxStamp' => $maxStamp, 'codes' => array_map(fn ($r) => strtolower($r['itemCode']), $data)];
    }

    /**
     * The terminals ask central "what changed since ...", so central keeps the .tech change time of every item in
     * m99itemmaster.last_update. Until the column exists the sync simply runs without it (deploy order does not matter).
     */
    private function hasLastUpdateColumn(): bool
    {
        if ($this->hasLastUpdate === null) {
            try {
                $this->hasLastUpdate = Schema::hasColumn('m99itemmaster', 'last_update');
            } catch (Throwable $e) {
                $this->hasLastUpdate = false;
            }
            if (!$this->hasLastUpdate) {
                Log::warning('Item master sync: m99itemmaster has no last_update column yet, terminals can not sync incrementally');
            }
        }

        return $this->hasLastUpdate;
    }

    private function mapRow(array $row, string $nowStr, bool $withLastUpdate = false): array
    {
        $mapped = [
            'itemCodePrefix'      => $this->toString($row['itemCodePrefix'] ?? ''),
            'itemCode'            => $this->toString($row['itemCode'] ?? ''),
            'itemName'            => $this->toString($row['itemName'] ?? ''),
            'oldBarCode'          => $this->toString($row['oldBarCode'] ?? ''),
            'itemDesc'            => $this->toString($row['itemDesc'] ?? ''),
            'signage_desc'        => $this->nullableString($row['signage_desc'] ?? null),
            'printDesc'           => $this->toString($row['printDesc'] ?? ''),
            'size'                => $this->toString($row['size'] ?? ''),
            'packing'             => $this->toString($row['packing'] ?? ''),
            'innerPacking'        => $this->toString($row['innerPacking'] ?? ''),
            'cartonPacking'       => $this->toString($row['cartonPacking'] ?? ''),
            'shadeName'           => $this->toString($row['shadeName'] ?? ''),
            'shadeCode'           => $this->toString($row['shadeCode'] ?? ''),
            'supplierName'        => $this->toString($row['supplierName'] ?? ''),
            'supplierCode'        => $this->toString($row['supplierCode'] ?? ''),
            'department'          => $this->toString($row['department'] ?? ''),
            'category'            => $this->toString($row['category'] ?? ''),
            'subCategory'         => $this->toString($row['subCategory'] ?? ''),
            'material'            => $this->toString($row['material'] ?? ''),
            'brand'               => $this->toString($row['brand'] ?? ''),
            'subClass'            => $this->toString($row['subClass'] ?? ''),
            'priceRange'          => $this->toString($row['priceRange'] ?? ''),
            'gstCategory'         => $this->toString($row['gstCategory'] ?? ''),
            'taxRate'             => $this->toInt($row['taxRate'] ?? 0),
            'powerPrice'          => $this->toString($row['powerPrice'] ?? ''),
            'activeInactive'      => $this->toString($row['activeInactive'] ?? ''),
            'launchMonth'         => $this->toString($row['launchMonth'] ?? ''),
            'basicRate'           => $this->toDecimal($row['basicRate'] ?? 0),
            'purchaseRate'        => $this->toDecimal($row['purchaseRate'] ?? 0),
            'saleRate'            => $this->toDecimal($row['saleRate'] ?? 0),
            'mrp'                 => $this->toDecimal($row['mrp'] ?? 0),
            'expImpSur'           => $this->toString($row['expImpSur'] ?? ''),
            'itemType'            => $this->toString($row['itemType'] ?? ''),
            'hsn_code'            => $this->nullableInt($row['hsn_code'] ?? null),
            'CBM'                 => $this->nullableString($row['CBM'] ?? null),
            'STORE_FORMAT'        => $this->nullableString($row['STORE_FORMAT'] ?? null),
            'fileName'            => $this->nullableString($row['fileName'] ?? null),
            'newfileName'         => $this->nullableString($row['newfileName'] ?? null),
            'created_on'          => $this->normalizeDateTime($row['created_on'] ?? null) ?? $nowStr,
            'status'              => $this->normalizeStatus($row['status'] ?? null),
            'status_1'            => $this->nullableInt($row['status_1'] ?? 0),
            'promo_type'          => $this->nullableString($row['promo_type'] ?? null),
            'wms_dept'            => $this->nullableString($row['wms_dept'] ?? null),
            'buy_permission'      => $this->toInt($row['buy_permission'] ?? 0),
            'Location_Permission' => $this->toInt($row['Location_Permission'] ?? 0),
            'updatedOn'           => $this->normalizeDateTime($row['updatedOn'] ?? null),
            'updatedBy'           => $this->nullableInt($row['updatedBy'] ?? 0),
            'Del_Time_By_Vendor'  => $this->toInt($row['Del_Time_By_Vendor'] ?? 15),
            'Grn_Make_Time'       => $this->toInt($row['Grn_Make_Time'] ?? 3),
            'wh_stock_days'       => $this->toInt($row['wh_stock_days'] ?? 0),
        ];

        if ($withLastUpdate) {
            // the .tech change time, copied as it is: an unchanged item keeps the same value in every full run,
            // so terminals only download what really changed
            $mapped['last_update'] = $this->normalizeDateTime($row['last_update'] ?? null);
        }

        return $mapped;
    }

    private function extractRowsFromApiResult(array $apiResult, bool $returnFullJson = false): array
    {
        if (!($apiResult['success'] ?? false)) {
            Log::error('Item master sync failed: API call failed', [
                'status_code' => $apiResult['status_code'] ?? null,
                'message'     => $apiResult['message'] ?? null,
            ]);

            throw new \RuntimeException($apiResult['message'] ?? 'Remote API request failed.');
        }

        $json = $apiResult['response'] ?? null;

        if (!is_array($json)) {
            throw new \RuntimeException('Invalid response format received from remote API.');
        }

        if (!isset($json['success']) || $json['success'] !== true) {
            throw new \RuntimeException($json['message'] ?? 'Remote API returned unsuccessful response.');
        }

        if (!isset($json['data']) || !is_array($json['data'])) {
            throw new \RuntimeException('Remote API data is invalid.');
        }

        return $returnFullJson ? $json : $json['data'];
    }

    private function normalizeDateTime($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return null;
        }
    }

    private function toString($value): string
    {
        return trim((string) ($value ?? ''));
    }

    private function nullableString($value): ?string
    {
        if ($value === null) return null;
        $v = trim((string) $value);
        return $v === '' ? null : $v;
    }

    private function toInt($value, int $default = 0): int
    {
        if ($value === null || $value === '') return $default;
        return is_numeric($value) ? (int) $value : $default;
    }

    private function nullableInt($value, ?int $default = null): ?int
    {
        if ($value === null || $value === '') return $default;
        return is_numeric($value) ? (int) $value : $default;
    }

    private function toDecimal($value, float|int|null $default = null): ?float
    {
        if ($value === null || $value === '') {
            return $default === null ? null : (float) $default;
        }

        $value = str_replace(',', '', (string) $value);

        return is_numeric($value) ? (float) $value : ($default === null ? null : (float) $default);
    }

    private function normalizeStatus($value): string
    {
        $value = trim((string) ($value ?? ''));

        if (strcasecmp($value, 'Inactive') === 0) {
            return 'Inactive';
        }

        return 'Active';
    }
}