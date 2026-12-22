<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Small key/value settings kept in the database, changeable from an admin screen, with a log of every change.
 *
 *   item_master.send_cost_rates   true / false   do the terminals receive basicRate and purchaseRate (the BUYING prices)?
 *   item_master.cost_version      number         +1 on every change of the switch; terminals compare it and refresh once
 *
 * Reading never throws: if the table or the database is not there, the safe value is returned (cost rates are NOT sent).
 * Only the keys listed in KEYS can be written, so this can not be used to change anything else.
 *
 * Tables (SQL Server), see the SQL given with this file:  app_settings, app_setting_logs
 */
class AppSettingsService
{
    public const KEY_SEND_COST    = 'item_master.send_cost_rates';
    public const KEY_COST_VERSION = 'item_master.cost_version';

    private const KEYS = [
        self::KEY_SEND_COST    => 'bool',
        self::KEY_COST_VERSION => 'int',
    ];

    private const CACHE_SECONDS = 60;

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function cacheKey(string $key): string
    {
        return 'app_setting:' . $key;
    }

    /** Raw value (text) or $default. Cached for a minute; a change made through setBool() is visible at once. */
    public function get(string $key, ?string $default = null): ?string
    {
        try {
            $value = Cache::remember($this->cacheKey($key), self::CACHE_SECONDS, function () use ($key) {
                $v = DB::table('app_settings')->where('setting_key', $key)->value('setting_value');

                return $v === null ? '' : (string) $v;       // '' = "no row", so a missing row is cached too (a cached null would not be)
            });

            return $value === '' ? $default : $value;
        } catch (Throwable $e) {
            Log::warning('AppSettingsService: could not read a setting, using the default', ['key' => $key, 'message' => $e->getMessage()]);

            return $default;
        }
    }

    public function bool(string $key, bool $default = false): bool
    {
        $v = $this->get($key);
        if ($v === null) {
            return $default;
        }

        return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->get($key);

        return $v !== null && is_numeric($v) ? (int) $v : $default;
    }

    /** What the item master answer needs to know. send = false when anything is wrong. */
    public function itemMasterCost(): array
    {
        return [
            'send'    => $this->bool(self::KEY_SEND_COST, false),
            'version' => $this->int(self::KEY_COST_VERSION, 0),
        ];
    }

    /**
     * Switch "terminals receive the buying prices" on or off.
     * Writes the value, raises cost_version by one and logs who did it, all in ONE transaction.
     * Setting the value it already has changes nothing (no new version, no log row).
     *
     * @param  object|null $user  the logged in user (id and name are logged)
     * @return array{changed:bool, old:bool, new:bool, version:int}
     */
    public function setSendCostRates(bool $value, $user = null, ?string $ip = null): array
    {
        $result = DB::transaction(function () use ($value, $user, $ip) {
            $oldText = DB::table('app_settings')->lockForUpdate()->where('setting_key', self::KEY_SEND_COST)->value('setting_value');
            $old     = $oldText !== null && in_array(strtolower(trim((string) $oldText)), ['1', 'true', 'yes', 'on'], true);

            $versionText = DB::table('app_settings')->lockForUpdate()->where('setting_key', self::KEY_COST_VERSION)->value('setting_value');
            $version     = is_numeric($versionText) ? (int) $versionText : 0;

            if ($old === $value && $oldText !== null) {
                return ['changed' => false, 'old' => $old, 'new' => $value, 'version' => $version];
            }

            $now      = $this->now();
            $userId   = data_get($user, 'id');
            $userName = data_get($user, 'name') ?? data_get($user, 'username') ?? data_get($user, 'email');

            DB::table('app_settings')->updateOrInsert(
                ['setting_key' => self::KEY_SEND_COST],
                ['setting_value' => $value ? 'true' : 'false', 'updated_by' => $userId, 'updated_at' => $now]
            );
            $version++;
            DB::table('app_settings')->updateOrInsert(
                ['setting_key' => self::KEY_COST_VERSION],
                ['setting_value' => (string) $version, 'updated_by' => $userId, 'updated_at' => $now]
            );
            DB::table('app_setting_logs')->insert([
                'setting_key'     => self::KEY_SEND_COST,
                'old_value'       => $oldText === null ? null : ($old ? 'true' : 'false'),
                'new_value'       => $value ? 'true' : 'false',
                'changed_by'      => $userId,
                'changed_by_name' => $userName === null ? null : substr((string) $userName, 0, 150),
                'changed_at'      => $now,
                'ip'              => $ip === null ? null : substr($ip, 0, 64),
            ]);

            return ['changed' => true, 'old' => $old, 'new' => $value, 'version' => $version];
        });

        // outside the transaction: the next read must see the new values at once
        Cache::forget($this->cacheKey(self::KEY_SEND_COST));
        Cache::forget($this->cacheKey(self::KEY_COST_VERSION));

        return $result;
    }

    /** Last changes, newest first (the audit list on the admin screen). */
    public function history(int $limit = 20): array
    {
        $limit = max(1, min(200, $limit));

        return array_map(
            fn ($r) => (array) $r,
            DB::table('app_setting_logs')->where('setting_key', self::KEY_SEND_COST)->orderBy('id', 'desc')->limit($limit)->get()->all()
        );
    }

    /** Anything not on the list is refused: this class must never become a way to write arbitrary settings. */
    public static function isKnownKey(string $key): bool
    {
        return array_key_exists($key, self::KEYS);
    }
}