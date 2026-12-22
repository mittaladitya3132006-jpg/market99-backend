<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FinancialYearsSeeder extends Seeder
{
    public function run(): void
    {
        $today = now();

        // FY starts April
        $currentStartYear = ($today->month >= 4) ? $today->year : ($today->year - 1);

        $rows = [];

        for ($i = 0; $i < 5; $i++) {

            $startYear = $currentStartYear - $i;
            $endYear   = $startYear + 1;

            $fyCode = (string)$startYear . (string)$endYear;

            $label = "FY {$startYear}-" . substr((string)$endYear, -2);

            $rows[] = [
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
            $rows,
            ['fy_code'],
            ['label', 'start_date', 'end_date', 'is_active', 'updated_at']
        );
    }
}