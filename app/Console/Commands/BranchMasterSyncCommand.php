<?php

namespace App\Console\Commands;

use App\Services\BranchMasterSyncService;
use Illuminate\Console\Command;

class BranchMasterSyncCommand extends Command
{
    protected $signature = 'sync:branch-master {branch_code?}';

    protected $description = 'Sync branch master from remote API';

    public function handle(BranchMasterSyncService $branchMasterSyncService): int
    {
        ini_set('memory_limit', '512M');
        set_time_limit(0);

        $branchCode = $this->argument('branch_code');

        $this->info('Starting branch master sync...');

        $result = $branchMasterSyncService->sync($branchCode);

        if (!($result['success'] ?? false)) {

            $this->error($result['message'] ?? 'Branch master sync failed');

            return self::FAILURE;
        }

        $this->info($result['message'] ?? 'Branch master sync completed successfully.');
        $this->line('Total saved: ' . ($result['total_saved'] ?? 0));

        return self::SUCCESS;
    }
}