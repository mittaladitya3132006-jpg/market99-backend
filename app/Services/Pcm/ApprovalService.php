<?php

namespace App\Services\Pcm;

use App\Exceptions\PcmException;
use Illuminate\Support\Facades\DB;

class ApprovalService
{
    public const ACTIONS = ['APPROVE', 'PARTIAL', 'QUERY', 'REJECT'];

    public function __construct(
        private AccessService $access,
        private LimitService $limits,
        private NotificationService $notify,
        private PeriodService $periods,
        private EntryService $entries,
    ) {}

    /** Lines waiting for this user at the level they are mapped to. */
    public function inbox(object $user, array $filters = []): array
    {
        $sla = DB::table('PCM_APPROVAL_SETTING')->pluck('SLA_DAYS', 'LEVEL_NO')->all();

        $rows = DB::table('PCM_EXPENSE_LINE as l')
            ->join('PCM_APPROVER_MAP as m', function ($j) use ($user) {
                $j->on('m.STORE_ID', '=', 'l.STORE_ID')->on('m.LEVEL_NO', '=', 'l.CURRENT_LEVEL')
                  ->where('m.APPROVER_USER_ID', '=', $user->USER_ID);
            })
            ->join('branches as s', 's.id', '=', 'l.STORE_ID')
            ->join('PCM_EXPENSE_TYPE as t', 't.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')
            ->where('l.LINE_STATUS', LineStatus::PENDING)
            ->when($filters['store_id'] ?? null, fn ($q, $v) => $q->where('l.STORE_ID', $v))
            ->when($filters['expense_type_id'] ?? null, fn ($q, $v) => $q->where('l.EXPENSE_TYPE_ID', $v))
            ->when($filters['period'] ?? null, fn ($q, $v) => $q->where('l.BILL_PERIOD', $v))
            ->orderBy('l.LEVEL_ASSIGNED_AT')
            ->select('l.LINE_ID', 'l.LINE_REF', 'l.STORE_ID', 's.branch_code as STORE_CODE', 's.branch_name as STORE_NAME', 't.TYPE_NAME',
                'l.DATE_FROM', 'l.DATE_TO', 'l.AMOUNT', 'l.CLAIM_AMOUNT', 'l.REMARKS', 'l.CURRENT_LEVEL',
                'l.LEVEL_ASSIGNED_AT', 'l.LIMIT_WARNING', 'l.SAME_DAY_CONFIRMED',
                DB::raw('(SELECT COUNT(*) FROM PCM_ATTACHMENT a WHERE a.LINE_ID = l.LINE_ID AND a.IS_DELETED = 0) AS ATTACHMENTS'))
            ->get();

        return $rows->map(function ($r) use ($sla) {
            $due = \Carbon\Carbon::parse($r->LEVEL_ASSIGNED_AT)->addDays((int) ($sla[$r->CURRENT_LEVEL] ?? 2));
            $r->SLA_DUE_AT = $due->toDateTimeString();
            $r->SLA_STATE = now()->gt($due) ? 'OVERDUE' : (now()->diffInHours($due) <= 24 ? 'DUE_SOON' : 'ON_TIME');

            return $r;
        })->all();
    }

    public function act(object $user, int $lineId, string $action, ?float $amount = null, ?string $reason = null): object
    {
        $action = strtoupper($action);
        if (! in_array($action, self::ACTIONS, true)) {
            throw new PcmException('ACTION', 'Unknown action');
        }
        if ($action !== 'APPROVE' && trim((string) $reason) === '') {
            throw new PcmException('REASON_REQUIRED', 'Reason is mandatory for partial, query and reject');
        }

        return DB::transaction(function () use ($user, $lineId, $action, $amount, $reason) {
            $line = $this->access->line($lineId, true);
            if ($line->LINE_STATUS !== LineStatus::PENDING) {
                throw new PcmException('NOT_PENDING', 'This line is not waiting for approval');
            }
            $level = (int) $line->CURRENT_LEVEL;
            $mapped = $this->notify->approverFor((int) $line->STORE_ID, $level);
            if ((int) $mapped !== (int) $user->USER_ID) {
                throw PcmException::forbidden('You are not the approver for this store at level ' . $level);
            }
            if ($this->periods->isPastPostingCutover($line->BILL_PERIOD)) {
                throw new PcmException('CUTOVER', 'Cut-over has passed for ' . $line->BILL_PERIOD . '; Finance decides from Month-end Pending');
            }

            $claim = (float) $line->CLAIM_AMOUNT;
            $levelName = DB::table('PCM_APPROVAL_SETTING')->where('LEVEL_NO', $level)->value('LEVEL_NAME');

            switch ($action) {
                case 'PARTIAL':
                    $partialOn = (bool) DB::table('PCM_APPROVAL_SETTING')->where('LEVEL_NO', $level)->value('PARTIAL_ALLOWED');
                    if (! $partialOn) {
                        throw new PcmException('PARTIAL_OFF', 'Partial approval is not enabled at this level');
                    }
                    $amount = round((float) $amount, 2);
                    if ($amount <= 0 || $amount >= $claim) {
                        throw new PcmException('PARTIAL_AMOUNT', 'Partial amount must be more than 0 and less than Rs ' . number_format($claim, 2));
                    }
                    $cut = round($claim - $amount, 2);
                    $this->addRecoverable($line, $cut, 'PARTIAL', $level, $user->USER_ID, $reason);
                    DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update(['CLAIM_AMOUNT' => $amount]);
                    $line->CLAIM_AMOUNT = $amount;
                    $this->limits->reallocate($line);
                    $this->access->log($lineId, $level, 'PARTIAL', $user->USER_ID, $claim, $amount, $reason);
                    $this->notify->notifyStore((int) $line->STORE_ID, 'PARTIAL', 'Partially approved: ' . $line->LINE_REF,
                        sprintf('Rs %.2f of Rs %.2f approved by %s. Rs %.2f moved to Recoverable: %s', $amount, $claim, $levelName, $cut, $reason), $lineId);
                    $this->moveForward($line, $level, $lineId);
                    break;

                case 'APPROVE':
                    $this->access->log($lineId, $level, 'APPROVE', $user->USER_ID, $claim, $claim, $reason);
                    $this->moveForward($line, $level, $lineId);
                    break;

                case 'QUERY':
                    DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                        'LINE_STATUS' => LineStatus::QUERY, 'QUERY_LEVEL' => $level, 'CURRENT_LEVEL' => null,
                        'FIRST_ACTION_DONE' => 1, 'UPDATED_AT' => now(),
                    ]);
                    $this->access->log($lineId, $level, 'QUERY', $user->USER_ID, $claim, $claim, $reason);
                    $this->notify->notifyStore((int) $line->STORE_ID, 'QUERY', 'Clarification needed: ' . $line->LINE_REF,
                        "{$levelName} asked: {$reason}", $lineId);
                    break;

                case 'REJECT':
                    $this->addRecoverable($line, $claim, 'REJECT', $level, $user->USER_ID, $reason);
                    DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                        'LINE_STATUS' => LineStatus::REJECTED, 'CURRENT_LEVEL' => null, 'FIRST_ACTION_DONE' => 1, 'UPDATED_AT' => now(),
                    ]);
                    $this->limits->clearUsage($lineId);
                    $this->access->log($lineId, $level, 'REJECT', $user->USER_ID, $claim, 0, $reason);
                    $this->notify->notifyStore((int) $line->STORE_ID, 'REJECTED', 'Rejected: ' . $line->LINE_REF,
                        sprintf('Rs %.2f rejected by %s: %s. Amount moved to Recoverable.', $claim, $levelName, $reason), $lineId);
                    break;
            }

            return $this->access->line($lineId);
        });
    }

    public function bulkApprove(object $user, array $lineIds): array
    {
        $done = [];
        $failed = [];
        foreach (array_unique(array_map('intval', $lineIds)) as $id) {
            try {
                $this->act($user, $id, 'APPROVE');
                $done[] = $id;
            } catch (PcmException $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        return ['approved' => $done, 'failed' => $failed];
    }

    private function moveForward(object $line, int $level, int $lineId): void
    {
        if ($level < 4) {
            $next = $level + 1;
            DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                'CURRENT_LEVEL' => $next, 'LEVEL_ASSIGNED_AT' => now(), 'FIRST_ACTION_DONE' => 1, 'UPDATED_AT' => now(),
            ]);
            if ($approver = $this->notify->approverFor((int) $line->STORE_ID, $next)) {
                $this->notify->notify($approver, 'PENDING_APPROVAL', 'PCM line pending: ' . $line->LINE_REF,
                    sprintf('Rs %.2f waiting for your approval', $line->CLAIM_AMOUNT), $lineId);
            }
        } else {
            // Final portal approval; SendApprovedToFusion picks it up.
            DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                'LINE_STATUS' => LineStatus::APPROVED, 'CURRENT_LEVEL' => null, 'FIRST_ACTION_DONE' => 1, 'UPDATED_AT' => now(),
            ]);
        }
    }

    public function addRecoverable(object $line, float $amount, string $source, ?int $level, int $by, string $reason): void
    {
        DB::table('PCM_RECOVERABLE')->insert([
            'LINE_ID' => $line->LINE_ID, 'STORE_ID' => $line->STORE_ID, 'AMOUNT' => round($amount, 2),
            'SOURCE' => $source, 'LEVEL_NO' => $level, 'ACTION_BY' => $by, 'REASON' => $reason, 'STATUS' => 'OPEN',
        ]);
    }

    /* ------------------------------------------------------ month-end (Finance) */

    public function monthEndPending(): array
    {
        $periods = DB::table('PCM_CUTOVER_CALENDAR')->where('IS_CLOSED', 0)
            ->where('POSTING_END_DATE', '<', now()->toDateString())->pluck('BILL_PERIOD')->all();

        return DB::table('PCM_EXPENSE_LINE as l')
            ->join('branches as s', 's.id', '=', 'l.STORE_ID')
            ->join('PCM_EXPENSE_TYPE as t', 't.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')
            ->whereIn('l.BILL_PERIOD', $periods ?: ['-'])
            ->whereIn('l.LINE_STATUS', LineStatus::MONTH_END_OPEN)
            ->select('l.LINE_ID', 'l.LINE_REF', 'l.BILL_PERIOD', 's.branch_code as STORE_CODE', 's.branch_name as STORE_NAME', 't.TYPE_NAME',
                'l.DATE_FROM', 'l.DATE_TO', 'l.CLAIM_AMOUNT', 'l.LINE_STATUS', 'l.CURRENT_LEVEL', 'l.QUERY_LEVEL')
            ->orderBy('l.BILL_PERIOD')->orderBy('s.branch_code')->get()->all();
    }

    /** Finance accepts (straight to final approval) or rejects (to Recoverable) a line left open after cut-over. */
    public function monthEndDecide(object $user, int $lineId, string $decision, string $reason): object
    {
        return DB::transaction(function () use ($user, $lineId, $decision, $reason) {
            $line = $this->access->line($lineId, true);
            if (! in_array($line->LINE_STATUS, LineStatus::MONTH_END_OPEN, true) || ! $this->periods->isPastPostingCutover($line->BILL_PERIOD)) {
                throw new PcmException('NOT_MONTH_END', 'Line is not in month-end pending list');
            }
            $claim = (float) $line->CLAIM_AMOUNT;
            if (strtoupper($decision) === 'ACCEPT') {
                DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                    'LINE_STATUS' => LineStatus::APPROVED, 'CURRENT_LEVEL' => null, 'QUERY_LEVEL' => null,
                    'FIRST_ACTION_DONE' => 1, 'UPDATED_AT' => now(),
                ]);
                $this->access->log($lineId, 4, 'MONTHEND_ACCEPT', $user->USER_ID, $claim, $claim, $reason);
            } else {
                if (trim($reason) === '') {
                    throw new PcmException('REASON_REQUIRED', 'Reason is mandatory');
                }
                $this->addRecoverable($line, $claim, 'REJECT', 4, $user->USER_ID, $reason);
                DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                    'LINE_STATUS' => LineStatus::REJECTED, 'CURRENT_LEVEL' => null, 'QUERY_LEVEL' => null,
                    'FIRST_ACTION_DONE' => 1, 'UPDATED_AT' => now(),
                ]);
                $this->limits->clearUsage($lineId);
                $this->access->log($lineId, 4, 'MONTHEND_REJECT', $user->USER_ID, $claim, 0, $reason);
                $this->notify->notifyStore((int) $line->STORE_ID, 'REJECTED', 'Rejected at month-end: ' . $line->LINE_REF,
                    sprintf('Rs %.2f rejected by Finance: %s', $claim, $reason), $lineId);
            }

            return $this->access->line($lineId);
        });
    }

    /** Close a period only when nothing is left open or unposted. */
    public function closePeriod(object $user, string $period): void
    {
        $open = DB::table('PCM_EXPENSE_LINE')->where('BILL_PERIOD', $period)
            ->whereIn('LINE_STATUS', LineStatus::UNDER_APPROVAL)->pluck('LINE_REF')->all();
        if ($open) {
            throw new PcmException('PERIOD_OPEN_LINES', count($open) . ' line(s) still open or unposted', 422, ['lines' => $open]);
        }
        $this->periods->ensure($period);
        DB::table('PCM_CUTOVER_CALENDAR')->where('BILL_PERIOD', $period)
            ->update(['IS_CLOSED' => 1, 'CLOSED_BY' => $user->USER_ID, 'CLOSED_AT' => now()]);
    }
}