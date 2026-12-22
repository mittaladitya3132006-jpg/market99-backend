<?php

namespace App\Console\Commands;

use App\Services\RegOfferSyncService;
use Illuminate\Console\Command;

class RegOfferSyncCommand extends Command
{
    protected $signature = 'sync:reg-offer {itm_code?}';
    protected $description = 'Sync regular offer master from remote API';

    public function handle(RegOfferSyncService $regOfferSyncService): int
    {
        $itmCode = $this->argument('itm_code');

        $this->info('Starting reg offer sync...');

        $result = $regOfferSyncService->sync($itmCode);

        if (!($result['success'] ?? false)) {
            $this->error($result['message'] ?? 'Sync failed');
            return self::FAILURE;
        }

        $this->info($result['message'] ?? 'Sync completed successfully.');
        $this->line('Total saved: ' . ($result['total_saved'] ?? 0));

        return self::SUCCESS;
    }
}