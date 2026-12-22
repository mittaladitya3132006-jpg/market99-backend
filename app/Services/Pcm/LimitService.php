<?php

namespace App\Services\Pcm;

use App\Exceptions\PcmException;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Daily limit (NONE / WARN / HARD) is checked date-wise across all entries of the store and type,
 * so splitting a claim into several entries cannot bypass it. Monthly limit is always hard.
 */
class LimitService
{
    public function resolve(int $storeId, int $typeId): ?object
    {
        $row = DB::table('PCM_LIMIT')->where('STORE_ID', $storeId)->where('EXPENSE_TYPE_ID', $typeId)->first();
        if ($row) {
            return $row;
        }
        // Size category = branches.store_grade jaisa hai waisa (jaise 'A +', 'B', 'NEW STORE'); blank ho to 'NEW STORE'.
        $size = strtoupper(trim((string) DB::table('branches')->where('id', $storeId)->value('store_grade'))) ?: 'NEW STORE';

        return DB::table('PCM_LIMIT')->whereNull('STORE_ID')->where('SIZE_CATEGORY', $size)
            ->where('EXPENSE_TYPE_ID', $typeId)->first();
    }

    /**
     * @param array $pendingUsage  in-batch usage not yet saved: [date => amount] for this store+type
     * @param float $pendingMonth  in-batch monthly usage not yet saved for this store+type+period
     * @return array{warning:?string, error:?string, allocation:array<string,float>, allowed:?float}
     */
    public function check(int $storeId, int $typeId, string $from, string $to, float $amount,
                          ?int $excludeLineId = null, array $pendingUsage = [], float $pendingMonth = 0): array
    {
        $limit = $this->resolve($storeId, $typeId);
        $dates = array_map(fn ($d) => $d->toDateString(), iterator_to_array(CarbonPeriod::create($from, $to)));
        $result = ['warning' => null, 'error' => null, 'allocation' => [], 'allowed' => null];

        // Monthly (always hard)
        if ($limit && $limit->MONTHLY_LIMIT !== null) {
            $period = substr($from, 0, 7);
            $used = (float) DB::table('PCM_EXPENSE_LINE')
                ->where('STORE_ID', $storeId)->where('EXPENSE_TYPE_ID', $typeId)->where('BILL_PERIOD', $period)
                ->whereIn('LINE_STATUS', LineStatus::LIMIT_ACTIVE)
                ->when($excludeLineId, fn ($q) => $q->where('LINE_ID', '<>', $excludeLineId))
                ->sum('CLAIM_AMOUNT') + $pendingMonth;
            $left = round((float) $limit->MONTHLY_LIMIT - $used, 2);
            if ($amount > $left + 0.001) {
                $result['error'] = sprintf('Monthly limit Rs %.2f; Rs %.2f left for %s', $limit->MONTHLY_LIMIT, max($left, 0), $period);
                $result['allowed'] = max($left, 0);
            }
        }

        // Daily, date-wise
        $capacity = [];
        if ($limit && $limit->DAILY_MODE !== 'NONE') {
            $used = DB::table('PCM_LIMIT_USAGE')
                ->where('STORE_ID', $storeId)->where('EXPENSE_TYPE_ID', $typeId)
                ->whereBetween('USAGE_DATE', [$from, $to])
                ->when($excludeLineId, fn ($q) => $q->where('LINE_ID', '<>', $excludeLineId))
                ->groupBy('USAGE_DATE')->selectRaw('USAGE_DATE, SUM(AMOUNT) AS USED')
                ->pluck('USED', 'USAGE_DATE')->all();
            $usedByDate = [];
            foreach ($used as $d => $u) {
                $usedByDate[substr((string) $d, 0, 10)] = (float) $u;
            }
            foreach ($dates as $d) {
                $u = ($usedByDate[$d] ?? 0) + ($pendingUsage[$d] ?? 0);
                $capacity[$d] = max(0, round((float) $limit->DAILY_LIMIT - $u, 2));
            }
            $total = round(array_sum($capacity), 2);
            if ($amount > $total + 0.001) {
                $msg = sprintf('Daily limit Rs %.2f x %d day(s): Rs %.2f allowed, Rs %.2f entered',
                    $limit->DAILY_LIMIT, count($dates), $total, $amount);
                if ($limit->DAILY_MODE === 'HARD') {
                    $result['error'] ??= $msg;
                    $result['allowed'] = min($result['allowed'] ?? $total, $total);
                } else {
                    $result['warning'] = $msg;
                }
            }
        }

        $result['allocation'] = $this->allocate($dates, $amount, $capacity);

        return $result;
    }

    /** Fill each date up to its free capacity; spread any remainder evenly (warn / no daily limit). */
    public function allocate(array $dates, float $amount, array $capacity = []): array
    {
        $alloc = array_fill_keys($dates, 0.0);
        $left = round($amount, 2);
        if ($capacity) {
            foreach ($dates as $d) {
                $take = min($capacity[$d] ?? 0, $left);
                $alloc[$d] = round($take, 2);
                $left = round($left - $take, 2);
            }
        }
        if ($left > 0) {
            $n = count($dates);
            $each = floor($left / $n * 100) / 100;
            foreach ($dates as $i => $d) {
                $add = $i === $n - 1 ? round($left - $each * ($n - 1), 2) : $each;
                $alloc[$d] = round($alloc[$d] + $add, 2);
            }
        }

        return array_filter($alloc, fn ($a) => $a > 0);
    }

    public function saveUsage(object $line, array $allocation): void
    {
        DB::table('PCM_LIMIT_USAGE')->where('LINE_ID', $line->LINE_ID)->delete();
        $rows = [];
        foreach ($allocation as $d => $a) {
            $rows[] = ['LINE_ID' => $line->LINE_ID, 'STORE_ID' => $line->STORE_ID,
                'EXPENSE_TYPE_ID' => $line->EXPENSE_TYPE_ID, 'USAGE_DATE' => $d, 'AMOUNT' => $a];
        }
        if ($rows) {
            DB::table('PCM_LIMIT_USAGE')->insert($rows);
        }
    }

    public function clearUsage(int $lineId): void
    {
        DB::table('PCM_LIMIT_USAGE')->where('LINE_ID', $lineId)->delete();
    }

    /** Re-allocate after the claim amount changed (partial approval). No validation. */
    public function reallocate(object $line): void
    {
        $chk = $this->check($line->STORE_ID, $line->EXPENSE_TYPE_ID,
            substr((string) $line->DATE_FROM, 0, 10), substr((string) $line->DATE_TO, 0, 10),
            (float) $line->CLAIM_AMOUNT, $line->LINE_ID);
        $this->saveUsage($line, $chk['allocation']);
    }

    /** For the entry screen: what is left for a type on given dates. */
    public function hint(int $storeId, int $typeId, string $from, string $to): array
    {
        $limit = $this->resolve($storeId, $typeId);
        if (! $limit) {
            return ['has_limit' => false];
        }
        $chk = $this->check($storeId, $typeId, $from, $to, 0);
        $dates = iterator_count(CarbonPeriod::create($from, $to));
        $usedDaily = (float) DB::table('PCM_LIMIT_USAGE')->where('STORE_ID', $storeId)->where('EXPENSE_TYPE_ID', $typeId)
            ->whereBetween('USAGE_DATE', [$from, $to])->sum('AMOUNT');
        $usedMonth = (float) DB::table('PCM_EXPENSE_LINE')->where('STORE_ID', $storeId)->where('EXPENSE_TYPE_ID', $typeId)
            ->where('BILL_PERIOD', substr($from, 0, 7))->whereIn('LINE_STATUS', LineStatus::LIMIT_ACTIVE)->sum('CLAIM_AMOUNT');

        return [
            'has_limit'      => true,
            'daily_mode'     => $limit->DAILY_MODE,
            'daily_limit'    => $limit->DAILY_LIMIT !== null ? (float) $limit->DAILY_LIMIT : null,
            'daily_left'     => $limit->DAILY_MODE === 'NONE' ? null : round(max(0, $limit->DAILY_LIMIT * $dates - $usedDaily), 2),
            'monthly_limit'  => $limit->MONTHLY_LIMIT !== null ? (float) $limit->MONTHLY_LIMIT : null,
            'monthly_left'   => $limit->MONTHLY_LIMIT !== null ? round(max(0, $limit->MONTHLY_LIMIT - $usedMonth), 2) : null,
        ];
    }
}