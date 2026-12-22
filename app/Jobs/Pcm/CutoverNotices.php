<?php

namespace App\Jobs\Pcm;

use App\Services\Pcm\LineStatus;
use App\Services\Pcm\NotificationService;
use App\Services\Pcm\PeriodService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

/** Daily: keep calendar rows ready and send cut-over notices. */
class CutoverNotices implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(PeriodService $periods, NotificationService $notify): void
    {
        $today = now()->startOfDay();
        $periods->ensure($today->format('Y-m'));
        $periods->ensure($today->copy()->addMonthNoOverflow()->format('Y-m'));
        $prev = $periods->ensure($today->copy()->subMonthNoOverflow()->format('Y-m'));
        if ($prev->IS_CLOSED) {
            return;
        }

        // Last day to submit previous-month bills
        if ($today->toDateString() === substr((string) $prev->ENTRY_END_DATE, 0, 10)) {
            // Saare active Store Managers (user_branch_roles mein kisi branch pe assigned, role 'Store Manager').
            $storeManagers = DB::table('user_branch_roles as ubr')
                ->join('roles as r', 'r.id', '=', 'ubr.role_id')
                ->join('users as u', 'u.id', '=', 'ubr.user_id')
                ->where('r.name', 'Store Manager')->where('ubr.is_active', 1)->where('u.is_active', 1)
                ->distinct()->pluck('u.id');
            foreach ($storeManagers as $uid) {
                $notify->notify((int) $uid, 'CUTOVER_ENTRY', "Last day for {$prev->BILL_PERIOD} bills",
                    "Submit all {$prev->BILL_PERIOD} petty cash bills today. From tomorrow they will not be accepted.");
            }
        }

        // Last day to clear approvals: tell each approver what is pending with them
        if ($today->toDateString() === substr((string) $prev->POSTING_END_DATE, 0, 10)) {
            $rows = DB::table('PCM_EXPENSE_LINE as l')
                ->join('PCM_APPROVER_MAP as m', function ($j) {
                    $j->on('m.STORE_ID', '=', 'l.STORE_ID')->on('m.LEVEL_NO', '=', 'l.CURRENT_LEVEL');
                })
                ->where('l.BILL_PERIOD', $prev->BILL_PERIOD)->where('l.LINE_STATUS', LineStatus::PENDING)
                ->groupBy('m.APPROVER_USER_ID')->selectRaw('m.APPROVER_USER_ID AS U, COUNT(*) AS N')->get();
            foreach ($rows as $r) {
                $notify->notify((int) $r->U, 'CUTOVER_POSTING', "Clear {$prev->BILL_PERIOD} approvals today",
                    "{$r->N} line(s) of {$prev->BILL_PERIOD} are pending with you. After today Finance will decide them.");
            }
        }

        // After cut-over: Finance gets the pending list daily until the period is closed
        if ($today->gt(\Carbon\Carbon::parse($prev->POSTING_END_DATE))) {
            $n = DB::table('PCM_EXPENSE_LINE')->where('BILL_PERIOD', $prev->BILL_PERIOD)
                ->whereIn('LINE_STATUS', LineStatus::UNDER_APPROVAL)->count();
            $notify->notifyFinance('MONTH_END_PENDING', "{$prev->BILL_PERIOD} not closed",
                $n ? "{$n} line(s) of {$prev->BILL_PERIOD} are still open or unposted. Decide them in Month-end Pending, then close the period."
                   : "All {$prev->BILL_PERIOD} lines are posted. Close the period.");
        }
    }
}