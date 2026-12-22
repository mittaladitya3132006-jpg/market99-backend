<?php

namespace App\Console\Commands;

use App\Services\OnHandStockSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class OnHandStockSyncCommand extends Command
{
    protected $signature = 'oracle:on-hand-sync
                            {--org= : Org code(s), comma separated (e.g. WHM99 ya WHM99,GPROM). Na do to Oracle_Inv_Org se saare}
                            {--allow-empty : Empty response ko sach maan ke us org ka stock zero karne do}
                            {--sleep=1 : Orgs ke beech me seconds ka gap}';

    protected $description = 'Oracle OIC se org-wise on-hand stock ko On_Hand_Stock table me sync karta hai';

    public function handle(OnHandStockSyncService $service): int
    {
        $orgs = $this->resolveOrgs();

        if ($orgs->isEmpty()) {
            $this->error('Koi org nahi mili. --org=WHM99 do, ya Oracle_Inv_Org table (Inv_Org column) bharo.');

            return self::FAILURE;
        }

        $allowEmpty = (bool) $this->option('allow-empty');
        $sleep      = max(0, (int) $this->option('sleep'));

        $this->info('Orgs to sync: ' . $orgs->count());

        $rows   = [];
        $failed = 0;
        $last   = $orgs->count() - 1;

        foreach ($orgs->values() as $i => $orgCode) {
            try {
                $r = $service->syncOrg($orgCode, null, null, $allowEmpty);

                $rows[] = [
                    $orgCode,
                    $r['status'],
                    $r['api_rows'] ?? '-',
                    $r['upserted'] ?? '-',
                    $r['zeroed'] ?? '-',
                    $r['skipped'] ?? '-',
                ];

                if (! in_array($r['status'], ['ok', 'skipped_locked'], true)) {
                    $failed++; // empty_response_skipped bhi dhyan dilane ke liye count hota hai
                }
            } catch (Throwable $e) {
                $failed++;
                $rows[] = [$orgCode, 'ERROR: ' . mb_substr($e->getMessage(), 0, 80), '-', '-', '-', '-'];
                $this->error("[{$orgCode}] " . $e->getMessage());
            }

            // Ek org fail hone se baaki orgs nahi rukte
            if ($sleep > 0 && $i < $last) {
                sleep($sleep);
            }
        }

        $this->table(['Org', 'Status', 'API rows', 'Upserted', 'Zeroed', 'Skipped'], $rows);
        $this->info('Done. Problem orgs: ' . $failed);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function resolveOrgs()
    {
        $opt = trim((string) $this->option('org'));

        if ($opt !== '') {
            return collect(explode(',', $opt))
                ->map(fn ($v) => trim($v))
                ->filter()
                ->unique()
                ->values();
        }

        if (! Schema::hasTable('Oracle_Inv_Org')) {
            $this->warn('Oracle_Inv_Org table is database me nahi hai. --org=WHM99 do.');

            return collect();
        }

        return DB::table('Oracle_Inv_Org')
            ->whereNotNull('Inv_Org')
            ->pluck('Inv_Org')
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->values();
    }
}