<?php

namespace App\Services\Pcm;

use App\Exceptions\PcmException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PeriodService
{
    public function __construct(private SettingService $settings) {}

    public static function periodOf(Carbon|string $date): string
    {
        return Carbon::parse($date)->format('Y-m');
    }

    /** Creates the calendar row for a period with default cut-over days if missing. */
    public function ensure(string $period): object
    {
        $row = DB::table('PCM_CUTOVER_CALENDAR')->where('BILL_PERIOD', $period)->first();
        if ($row) {
            return $row;
        }
        $next = Carbon::createFromFormat('Y-m-d', $period . '-01')->addMonthNoOverflow();
        DB::table('PCM_CUTOVER_CALENDAR')->insert([
            'BILL_PERIOD'      => $period,
            'ENTRY_END_DATE'   => $next->copy()->day($this->settings->int('CUTOVER_ENTRY_DAY', 2))->toDateString(),
            'POSTING_END_DATE' => $next->copy()->day($this->settings->int('CUTOVER_POSTING_DAY', 4))->toDateString(),
            'IS_CLOSED'        => 0,
        ]);

        return DB::table('PCM_CUTOVER_CALENDAR')->where('BILL_PERIOD', $period)->first();
    }

    /** Periods in which a store may enter bills today. */
    public function allowedEntryPeriods(?Carbon $today = null): array
    {
        $today ??= Carbon::today();
        $current = self::periodOf($today);
        $periods = [$current];
        $prev = $this->ensure(self::periodOf($today->copy()->subMonthNoOverflow()));
        if (! $prev->IS_CLOSED && $today->lte(Carbon::parse($prev->ENTRY_END_DATE))) {
            $periods[] = $prev->BILL_PERIOD;
        }
        $this->ensure($current);

        return $periods;
    }

    /** Validates the date range of an expense line; returns its bill period. */
    public function validateRange(string $from, string $to, ?Carbon $today = null): string
    {
        $today ??= Carbon::today();
        $f = Carbon::parse($from);
        $t = Carbon::parse($to);
        if ($t->lt($f)) {
            throw new PcmException('DATE_RANGE', 'Date To cannot be before Date From');
        }
        if ($t->gt($today)) {
            throw new PcmException('FUTURE_DATE', 'Future dates are not allowed');
        }
        if (self::periodOf($f) !== self::periodOf($t)) {
            throw new PcmException('RANGE_MONTH', 'Date range must stay within one month');
        }
        $period = self::periodOf($f);
        if (! in_array($period, $this->allowedEntryPeriods($today), true)) {
            throw new PcmException('PERIOD_CLOSED', "Bills of {$period} can no longer be entered");
        }

        return $period;
    }

    /** True once the posting cut-over date of the period has passed (month-end handled by Finance). */
    public function isPastPostingCutover(string $period, ?Carbon $today = null): bool
    {
        $today ??= Carbon::today();
        $row = $this->ensure($period);

        return (bool) $row->IS_CLOSED || $today->gt(Carbon::parse($row->POSTING_END_DATE));
    }
}
