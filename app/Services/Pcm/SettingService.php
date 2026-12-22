<?php

namespace App\Services\Pcm;

use Illuminate\Support\Facades\DB;

class SettingService
{
    private ?array $cache = null;

    public function get(string $key, ?string $default = null): ?string
    {
        if ($this->cache === null) {
            $this->cache = DB::table('PCM_SETTING')->pluck('SETTING_VALUE', 'SETTING_KEY')->all();
        }

        return $this->cache[$key] ?? $default;
    }

    public function int(string $key, int $default): int
    {
        return (int) ($this->get($key) ?? $default);
    }
}
