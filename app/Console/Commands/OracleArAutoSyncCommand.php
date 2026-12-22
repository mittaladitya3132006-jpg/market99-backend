<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\PushCentralSaleSyncToOracleController;
use App\Services\OracleArSyncService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OracleArAutoSyncCommand extends Command
{
    /**
     * Syncs T-1 (yesterday's) sale data for ALL branches into
     * Central_Sale_Sync_AR_Header/Line, then pushes everything
     * pending to Oracle — meant to run automatically (e.g. twice
     * a night via the scheduler).
     *
     * Usage:
     *   php artisan oracle-ar:auto-sync
     *   php artisan oracle-ar:auto-sync --date=2026-06-13   (override, for testing/backfill)
     *   php artisan oracle-ar:auto-sync --before-time="23:00:00"
     *   php artisan oracle-ar:auto-sync --after-time="23:00:00" --before-time="23:50:00"
     */
    protected $signature = 'oracle-ar:auto-sync {--date= : Override date (YYYY-MM-DD), defaults to T-1} {--after-time= : Only include sales after this time (HH:mm:ss)} {--before-time= : Only include sales before this time (HH:mm:ss)} {--branch= : Restrict to a single branch code (for testing)}';

    protected $description = 'Auto-sync T-1 data for all branches into AR Header/Line, then push pending records to Oracle';

    public function handle(OracleArSyncService $syncService, PushCentralSaleSyncToOracleController $pushController): int
    {
        $date = $this->option('date') ?: date('Y-m-d', strtotime('-1 day'));
        $afterTime  = $this->option('after-time');
        $beforeTime = $this->option('before-time');
        $onlyBranch = $this->option('branch');

        $this->info("Auto-sync starting for date: {$date}" . ($afterTime ? " (after {$afterTime})" : '') . ($beforeTime ? " (before {$beforeTime})" : ''));

        // Full branch list comes from our own branches table
        // (default sqlsrv connection), active branches only.
        $branches = DB::table('branches')
            ->where('is_active', 1)
            ->pluck('branch_code')
            ->unique()
            ->values();

        if ($onlyBranch) {
            $branches = $branches->filter(fn ($b) => (string) $b === (string) $onlyBranch)->values();
        }

        $this->info("Branches to process: {$branches->count()}");

        $synced = 0;
        $failed = 0;

        foreach ($branches as $branchCode) {
            try {
                $result = $syncService->sync((string) $branchCode, $date, $afterTime, $beforeTime);
                $this->line("  Branch {$branchCode}: headers={$result['headers']}, lines={$result['lines']}");
                $synced++;
            } catch (\Throwable $e) {
                $failed++;
                $this->error("  Branch {$branchCode} FAILED: {$e->getMessage()}");
                Log::error('oracle-ar:auto-sync branch failed', [
                    'branch_code' => $branchCode,
                    'date'        => $date,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        $this->info("Sync done. OK: {$synced}, Failed: {$failed}");

        // ── Push everything pending to Oracle ──────────────────────
        $this->info('Pushing pending records to Oracle...');

        $response = $pushController->pushPendingToOracle(new Request());
        $payload  = json_decode($response->getContent(), true);

        $this->info(
            'Push done. Total: ' . ($payload['total_invoices'] ?? 0)
            . ', OK: ' . ($payload['pushed_ok'] ?? 0)
            . ', Failed: ' . ($payload['pushed_failed'] ?? 0)
        );

        return self::SUCCESS;
    }
}