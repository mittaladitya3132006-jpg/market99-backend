<?php
// app/Console/Commands/GenerateBranchCodeMapCommand.php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateBranchCodeMapCommand extends Command
{
    protected $signature = 'branch-code:generate-map';

    protected $description = 'Generate/append unique mapping numbers for branch_code from branches table into a JSON file (used for API validation)';

    private const DB_CONN = 'sqlsrv';

    private string $jsonPath;

    public function __construct()
    {
        parent::__construct();
        $this->jsonPath = storage_path('app/branch_code_map.json');
    }

    public function handle(): int
    {
        $this->info('Starting branch code map generation...');

        try {
            // ── Load existing map (if file exists) ─────────────────────
            $existingMap = $this->loadExistingMap();
            $existingCodes = array_column($existingMap, 'branch_code');

            // ── Fetch all branch_codes from branches table ─────────────
            $branches = DB::connection(self::DB_CONN)
                ->table('branches')
                ->select('branch_code')
                ->whereNotNull('branch_code')
                ->where('branch_code', '!=', '')
                ->get();

            if ($branches->isEmpty()) {
                $this->info('No branches found.');
                return self::SUCCESS;
            }

            // ── Collect already-used unique numbers (avoid collisions) ─
            $usedNumbers = array_column($existingMap, 'unique_no');

            $newCount = 0;

            foreach ($branches as $branch) {
                $branchCode = (string) $branch->branch_code;

                // ── Skip if branch_code already mapped ──────────────────
                if (in_array($branchCode, $existingCodes, true)) {
                    continue;
                }

                $uniqueNo = $this->generateUniqueNumber($usedNumbers);
                $usedNumbers[] = $uniqueNo;

                $existingMap[] = [
                    'branch_code' => $branchCode,
                    'unique_no' => $uniqueNo,
                    'created_at' => now()->toDateTimeString(),
                ];

                $existingCodes[] = $branchCode;
                $newCount++;
            }

            if ($newCount === 0) {
                $this->info('No new branch_codes found. Nothing to append.');
                Log::info('[BranchCodeMap] No new branch_codes found.');
                return self::SUCCESS;
            }

            // ── Save updated map ─────────────────────────────────────
            $this->saveMap($existingMap);

            $this->info("Added {$newCount} new branch_code(s) to map.");
            Log::info('[BranchCodeMap] Map updated', [
                'new_count' => $newCount,
                'total_count' => count($existingMap),
            ]);

            return self::SUCCESS;

        } catch (\Throwable $e) {
            $this->error("Failed: {$e->getMessage()}");
            Log::error('[BranchCodeMap] Failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return self::FAILURE;
        }
    }

    // =========================================================================
    //  LOAD EXISTING MAP FROM JSON FILE
    // =========================================================================

    private function loadExistingMap(): array
    {
        if (! file_exists($this->jsonPath)) {
            return [];
        }

        $content = file_get_contents($this->jsonPath);
        $data = json_decode($content, true);

        return is_array($data) ? $data : [];
    }

    // =========================================================================
    //  SAVE MAP TO JSON FILE
    // =========================================================================

    private function saveMap(array $map): void
    {
        $directory = dirname($this->jsonPath);

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents(
            $this->jsonPath,
            json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    // =========================================================================
    //  GENERATE UNIQUE NUMBER (64-char cryptographically secure hex string)
    // =========================================================================

    private function generateUniqueNumber(array $usedNumbers): string
    {
        do {
            // 32 random bytes -> 64 hex characters, effectively unguessable
            $candidate = bin2hex(random_bytes(32));
        } while (in_array($candidate, $usedNumbers, true));

        return $candidate;
    }
}