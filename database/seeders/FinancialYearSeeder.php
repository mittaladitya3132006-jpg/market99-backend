<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FinancialYearsSeeder extends Seeder
{
    public function run(): void
    {
        // Current FY based on today's date
        // FY starts Apr 1 and ends Mar 31
        $today = now();

        $currentStartYear = ($today->month >= 4) ? $today->year : ($today->year - 1);

        // Last 5 FY including current
        // Example (Feb 2026): currentStartYear = 2025
        // FYs: 2025-26, 2024-25, 2023-24, 2022-23, 2021-22
        $years = [];
        for ($i = 0; $i < 5; $i++) {
            $startYear = $currentStartYear - $i;
            $endYear   = $startYear + 1;

            $fyCode = (string)$startYear . (string)$endYear; // 20252026
            $label  = "FY {$startYear}-" . substr((string)$endYear, -2); // FY 2025-26

            $years[] = [
                'fy_code'    => $fyCode,
                'label'      => $label,
                'start_date' => "{$startYear}-04-01",
                'end_date'   => "{$endYear}-03-31",
                'is_active'  => ($i === 0), // only current FY active
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('mst_fin_year')->upsert(
            $years,
            ['fy_code'],
            ['label', 'start_date', 'end_date', 'is_active', 'updated_at']
        );
    }
}