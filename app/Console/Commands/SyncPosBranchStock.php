<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Services\PosStockSyncService;

class SyncPosBranchStock extends Command
{
    protected $signature = 'sync:pos-branch-stock {branchCode?}';
    protected $description = 'Sync POS branch stock from WMS API into MySQL (branch_stock table)';

    private function hasOpenShifts(string $branchCode): bool
    {
        return DB::table('shifts')
            ->where('branch_code', $branchCode)
            ->where('status', 'open')
            ->exists();
    }

    public function handle(PosStockSyncService $service)
    {
        $branchCode = $this->argument('branchCode');

        if ($branchCode) {

            // ── Single branch — open shift check ──
            if ($this->hasOpenShifts((string)$branchCode)) {
                $this->warn("Branch {$branchCode} skipped — open shifts exist");
                return;
            }

            $this->info("Syncing stock for Branch: {$branchCode}");
            $service->syncBranch($branchCode);

        } else {

            $this->info("Syncing stock for ALL branches");

            // ── Open shifts wali branches nikalo ──
            $openShiftBranches = DB::table('shifts')
                ->where('status', 'open')
                ->pluck('branch_code')
                ->map(fn($b) => (string)$b)
                ->toArray();

            if (!empty($openShiftBranches)) {
                $this->warn("Skipping branches with open shifts: " . implode(', ', $openShiftBranches));
            }

            $service->syncAllBranches(excludeBranches: $openShiftBranches);
        }

        $this->info("Stock sync completed");
    }
}