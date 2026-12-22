<?php

namespace App\Console\Commands;

use App\Services\SaleReportSyncService;
use Illuminate\Console\Command;

class SaleReportSyncCommand extends Command
{
    /**
     * Usage:
     *   php artisan sale-report:sync --branch=5003 --date=2026-09-01
     */
    protected $signature = 'sale-report:sync {--branch= : Branch code} {--date= : Date (YYYY-MM-DD)}';

    protected $description = 'Sync one branch\'s sale data for one day into dbo.Central_Sale_Report_Sync';

    public function handle(SaleReportSyncService $service): int
    {
        $branch = $this->option('branch');
        $date   = $this->option('date');

        if (!$branch || !$date) {
            $this->error('Both --branch and --date are required.');
            return self::FAILURE;
        }

        $this->info("Syncing branch {$branch} for {$date}...");

        $inserted = $service->sync($branch, $date);

        $this->info("Done. Rows inserted: {$inserted}");

        return self::SUCCESS;
    }
}