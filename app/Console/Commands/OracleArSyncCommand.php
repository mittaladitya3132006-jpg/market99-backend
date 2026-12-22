<?php

namespace App\Console\Commands;

use App\Services\OracleArSyncService;
use Illuminate\Console\Command;

class OracleArSyncCommand extends Command
{
    /**
     * Usage:
     *   php artisan oracle-ar:sync --branch=5003 --date=2026-09-01
     */
    protected $signature = 'oracle-ar:sync {--branch= : Branch code} {--date= : Date (YYYY-MM-DD)}';

    protected $description = 'Build Header/Line AR records from Central_Sale_Report_Sync for one branch and date';

    public function handle(OracleArSyncService $service): int
    {
        $branch = $this->option('branch');
        $date   = $this->option('date');

        if (!$branch || !$date) {
            $this->error('Both --branch and --date are required.');
            return self::FAILURE;
        }

        $this->info("Syncing AR header/line for branch {$branch}, {$date}...");

        $result = $service->sync($branch, $date);

        $this->info("Done. Headers: {$result['headers']}, Lines: {$result['lines']}");

        return self::SUCCESS;
    }
}