<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\CashierBranchOtpController;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GenerateMonthlyCashierOtps extends Command
{
    protected $signature = 'otp:generate-monthly {--branch= : Sirf ek branch ke liye} {--force : Existing OTPs delete karke dobara banao}';
    protected $description = 'Saari active branches ke liye current month ke cashier OTPs generate karo, aur naye cashiers ke missing OTPs bharo';

    // SQL Server allows max 2100 parameters per statement; one row has 10 columns
    private const INSERT_CHUNK = 150;

    public function handle(): int
    {
        $branches = DB::table('pos_terminals')
            ->where('active', 1)
            ->when($this->option('branch'), fn ($q, $b) => $q->where('branch_code', $b))
            ->distinct()
            ->pluck('branch_code');

        if ($branches->isEmpty()) {
            $this->warn('Koi active branch nahi mili.');
            return self::SUCCESS;
        }

        $controller = app(CashierBranchOtpController::class);
        $failed = 0;

        foreach ($branches as $branchCode) {
            $request = Request::create('/', 'POST', ['branch_code' => $branchCode]);

            $response = $this->option('force')
                ? $controller->forceRegenerate($request)
                : $controller->generateMonthlyOtps($request);

            $data = $response->getData(true);

            if (!($data['success'] ?? false)) {
                $failed++;
                $this->error("{$branchCode}: " . ($data['message'] ?? 'failed'));
                continue;
            }

            $this->info("{$branchCode}: " . ($data['action'] ?? 'ok') . ' (' . ($data['total_otps_generated'] ?? $data['total_otps'] ?? 0) . ')');

            // Cashiers added after this month's OTPs were generated get theirs here
            try {
                $added = $this->topUpMissingCashiers((string) $branchCode);
                if ($added['users'] > 0) {
                    $this->line("   top-up: +{$added['users']} cashier(s), {$added['otps']} OTPs");
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->error("{$branchCode}: top-up failed - " . $e->getMessage());
            }
        }

        $this->line("Done. Branches: {$branches->count()}, Failed: {$failed}");
        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * For a branch that already has this month's OTPs: find cashiers (active terminals) that have
     * NO OTP rows this month and create the whole month for them. Existing OTPs are never touched.
     *
     * @return array{users:int, otps:int}
     */
    private function topUpMissingCashiers(string $branchCode): array
    {
        $none = ['users' => 0, 'otps' => 0];

        $now         = Carbon::now();
        $month       = (int) $now->month;
        $year        = (int) $now->year;
        $daysInMonth = $now->daysInMonth;

        $thisMonth = DB::table('cashier_branch_otp')
            ->where('branch_code', $branchCode)
            ->where('month', $month)
            ->where('year', $year);

        // Reuse the month_year value the controller already wrote (exact same format).
        // No rows yet => generateMonthlyOtps has not created this branch, nothing to top up.
        $monthYear = (clone $thisMonth)->value('month_year');
        if (!$monthYear) {
            return $none;
        }

        $haveUsers = (clone $thisMonth)->distinct()->pluck('user_id')
            ->map(fn ($v) => (int) $v)->all();

        $terminalUsers = DB::table('pos_terminals')
            ->where('branch_code', $branchCode)
            ->where('active', 1)
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($v) => (int) $v)
            ->filter()
            ->all();

        $missing = array_values(array_diff($terminalUsers, $haveUsers));
        if (!$missing) {
            return $none;
        }

        // Same uniqueness rule as generateMonthlyOtps: one OTP value per date (all branches)
        $taken = [];
        DB::table('cashier_branch_otp')
            ->where('month', $month)
            ->where('year', $year)
            ->select('otp_date', 'otp')
            ->get()
            ->each(function ($r) use (&$taken) {
                $taken[substr((string) $r->otp_date, 0, 10) . '|' . $r->otp] = true;
            });

        $stamp = $now->format('Y-m-d H:i:s');
        $rows  = [];

        foreach ($missing as $userId) {
            for ($day = 1; $day <= $daysInMonth; $day++) {
                $date = Carbon::create($year, $month, $day)->toDateString();

                do {
                    $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                    $key = $date . '|' . $otp;
                } while (isset($taken[$key]));
                $taken[$key] = true;

                $rows[] = [
                    'branch_code' => $branchCode,
                    'user_id'     => $userId,
                    'otp'         => $otp,
                    'otp_date'    => $date,
                    'month_year'  => $monthYear,
                    'month'       => $month,
                    'year'        => $year,
                    'is_used'     => 0,
                    'created_at'  => $stamp,
                    'updated_at'  => $stamp,
                ];
            }
        }

        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
                DB::table('cashier_branch_otp')->insert($chunk);
            }
        });

        return ['users' => count($missing), 'otps' => count($rows)];
    }
}