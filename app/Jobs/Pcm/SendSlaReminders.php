<?php

namespace App\Jobs\Pcm;

use App\Services\Pcm\LineStatus;
use App\Services\Pcm\NotificationService;
use App\Services\Pcm\SettingService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * Daily: reminder to the approver when SLA is near, and when overdue a reminder to the approver
 * plus an escalation to the next level (level 4 -> ESCALATION_L4_EMAIL). Repeats daily until acted on.
 */
class SendSlaReminders implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(NotificationService $notify, SettingService $settings): void
    {
        $sla = DB::table('PCM_APPROVAL_SETTING')->get()->keyBy('LEVEL_NO');
        $before = $settings->int('SLA_REMINDER_BEFORE_DAYS', 1);
        $now = now();
        $buckets = [];   // [approverId][type][] = text

        $lines = DB::table('PCM_EXPENSE_LINE as l')->join('branches as s', 's.id', '=', 'l.STORE_ID')
            ->where('l.LINE_STATUS', LineStatus::PENDING)
            ->select('l.LINE_ID', 'l.LINE_REF', 'l.STORE_ID', 'l.CURRENT_LEVEL', 'l.LEVEL_ASSIGNED_AT', 'l.CLAIM_AMOUNT', 's.branch_name as STORE_NAME')->get();

        foreach ($lines as $l) {
            $level = (int) $l->CURRENT_LEVEL;
            $due = Carbon::parse($l->LEVEL_ASSIGNED_AT)->addDays((int) ($sla[$level]->SLA_DAYS ?? 2));
            $approver = $notify->approverFor((int) $l->STORE_ID, $level);
            $text = sprintf('%s %s Rs %.2f (due %s)', $l->LINE_REF, $l->STORE_NAME, $l->CLAIM_AMOUNT, $due->format('d-M'));

            if ($now->gte($due)) {
                if ($approver) {
                    $buckets[$approver]['OVERDUE'][] = $text;
                }
                if ($level < 4) {
                    if ($senior = $notify->approverFor((int) $l->STORE_ID, $level + 1)) {
                        $buckets[$senior]['ESCALATION'][] = $text . ' - pending with ' . ($sla[$level]->LEVEL_NAME ?? 'L' . $level);
                    }
                } else {
                    $buckets['L4']['ESCALATION'][] = $text . ' - pending with Finance';
                }
            } elseif ($approver && $now->copy()->addDays($before)->gte($due)) {
                $buckets[$approver]['REMINDER'][] = $text;
            }
        }

        $titles = ['REMINDER' => 'PCM approvals due soon', 'OVERDUE' => 'PCM approvals overdue', 'ESCALATION' => 'PCM escalation: overdue at lower level'];
        foreach ($buckets as $userId => $types) {
            foreach ($types as $type => $items) {
                $msg = count($items) . " line(s):\n" . implode("\n", array_slice($items, 0, 50));
                if ($userId === 'L4') {
                    $notify->emailDirect((string) $settings->get('ESCALATION_L4_EMAIL', ''), $titles[$type], $msg);
                } else {
                    $notify->notify((int) $userId, 'SLA_' . $type, $titles[$type], $msg);
                }
            }
        }
    }
}