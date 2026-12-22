<?php

namespace App\Services\Pcm;

use App\Exceptions\PcmException;
use Illuminate\Support\Facades\DB;

class EntryService
{
    public function __construct(
        private PeriodService $periods,
        private LimitService $limits,
        private BalanceService $balance,
        private NotificationService $notify,
        private AccessService $access,
        private NumberService $numbers,
        private SettingService $settings,
    ) {}

    /* ------------------------------------------------------------------ drafts */

    public function createDraft(object $user, array $lines): int
    {
        return DB::transaction(function () use ($user, $lines) {
            $no = $this->numbers->submission();
            $hdrId = DB::table('PCM_EXPENSE_HDR')->insertGetId([
                'SUBMISSION_NO' => $no, 'STORE_ID' => $user->STORE_ID, 'CREATED_BY' => $user->USER_ID, 'STATUS' => 'DRAFT',
            ]);
            $this->writeDraftLines($hdrId, $no, (int) $user->STORE_ID, $lines);

            return $hdrId;
        });
    }

    public function updateDraft(object $user, int $hdrId, array $lines): void
    {
        DB::transaction(function () use ($user, $hdrId, $lines) {
            $hdr = $this->draftHeader($user, $hdrId, true);
            $keep = array_filter(array_map(fn ($l) => $l['line_id'] ?? null, $lines));
            $remove = DB::table('PCM_EXPENSE_LINE')->where('HDR_ID', $hdrId)
                ->when($keep, fn ($q) => $q->whereNotIn('LINE_ID', $keep))->pluck('LINE_ID')->all();
            if ($remove) {
                DB::table('PCM_ATTACHMENT')->whereIn('LINE_ID', $remove)->delete();
                DB::table('PCM_EXPENSE_LINE')->whereIn('LINE_ID', $remove)->delete();
            }
            $this->writeDraftLines($hdrId, $hdr->SUBMISSION_NO, (int) $hdr->STORE_ID, $lines);
        });
    }

    public function deleteDraft(object $user, int $hdrId): void
    {
        DB::transaction(function () use ($user, $hdrId) {
            $this->draftHeader($user, $hdrId, true);
            $ids = DB::table('PCM_EXPENSE_LINE')->where('HDR_ID', $hdrId)->pluck('LINE_ID')->all();
            if ($ids) {
                DB::table('PCM_ATTACHMENT')->whereIn('LINE_ID', $ids)->delete();
                DB::table('PCM_EXPENSE_LINE')->whereIn('LINE_ID', $ids)->delete();
            }
            DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdrId)->delete();
        });
    }

    private function writeDraftLines(int $hdrId, string $no, int $storeId, array $lines): void
    {
        $nextNo = (int) DB::table('PCM_EXPENSE_LINE')->where('HDR_ID', $hdrId)->max('LINE_NO');
        foreach ($lines as $l) {
            $data = [
                'EXPENSE_TYPE_ID' => (int) $l['expense_type_id'],
                'DATE_FROM'       => $l['date_from'],
                'DATE_TO'         => $l['date_to'] ?? $l['date_from'],
                'BILL_PERIOD'     => substr($l['date_from'], 0, 7),
                'AMOUNT'          => round((float) $l['amount'], 2),
                'CLAIM_AMOUNT'    => round((float) $l['amount'], 2),
                'REMARKS'         => $l['remarks'] ?? null,
                'UPDATED_AT'      => now(),
            ];
            if (! empty($l['line_id'])) {
                DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $l['line_id'])->where('HDR_ID', $hdrId)
                    ->where('LINE_STATUS', LineStatus::DRAFT)->update($data);
            } else {
                $nextNo++;
                DB::table('PCM_EXPENSE_LINE')->insert($data + [
                    'HDR_ID' => $hdrId, 'LINE_NO' => $nextNo, 'LINE_REF' => sprintf('%s-%02d', $no, $nextNo),
                    'STORE_ID' => $storeId, 'LINE_STATUS' => LineStatus::DRAFT,
                ]);
            }
        }
        DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdrId)->update([
            'TOTAL_AMOUNT' => DB::table('PCM_EXPENSE_LINE')->where('HDR_ID', $hdrId)->sum('AMOUNT'),
            'UPDATED_AT'   => now(),
        ]);
    }

    private function draftHeader(object $user, int $hdrId, bool $lock = false): object
    {
        $q = DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdrId);
        if ($lock) {
            $q->lockForUpdate();
        }
        $hdr = $q->first() ?? throw PcmException::notFound('Submission not found');
        $this->access->assertOwnStore($user, (int) $hdr->STORE_ID);
        if ($hdr->STATUS !== 'DRAFT') {
            throw new PcmException('NOT_DRAFT', 'Submission already sent for approval');
        }

        return $hdr;
    }

    /* ------------------------------------------------------------- validation */

    /**
     * Validates all draft lines of a submission.
     * Returns ['ok' => bool, 'lines' => [line_id => [errors[], warnings[], confirm_required, allocation]], 'balance' => [...]]
     */
    public function validate(object $user, int $hdrId, array $confirmedLineIds = [], bool $lock = false): array
    {
        $hdr = $this->draftHeader($user, $hdrId, $lock);
        $lines = DB::table('PCM_EXPENSE_LINE')->where('HDR_ID', $hdrId)->orderBy('LINE_NO')->get();
        if ($lines->isEmpty()) {
            throw new PcmException('NO_LINES', 'Add at least one expense line');
        }
        $storeId = (int) $hdr->STORE_ID;
        $this->balance->ensureRow($storeId);
        $bal = $this->balance->forStore($storeId, $lock);

        $pendingUsage = [];  // [typeId][date] => amount (earlier lines of this batch)
        $pendingMonth = [];  // [typeId][period] => amount
        $out = [];
        $ok = true;
        $total = 0;

        foreach ($lines as $line) {
            $r = ['errors' => [], 'warnings' => [], 'confirm_required' => null, 'allocation' => []];
            $from = substr((string) $line->DATE_FROM, 0, 10);
            $to   = substr((string) $line->DATE_TO, 0, 10);
            $type = DB::table('PCM_EXPENSE_TYPE')->where('EXPENSE_TYPE_ID', $line->EXPENSE_TYPE_ID)->first();

            if (! $type || ! $type->IS_ACTIVE) {
                $r['errors'][] = 'Expense type is not active';
            }
            if ($line->AMOUNT <= 0) {
                $r['errors'][] = 'Amount must be greater than zero';
            }
            try {
                $this->periods->validateRange($from, $to);
            } catch (PcmException $e) {
                $r['errors'][] = $e->getMessage();
            }
            if ($type && $type->ATTACHMENT_MANDATORY) {
                $att = DB::table('PCM_ATTACHMENT')->where('LINE_ID', $line->LINE_ID)->where('IS_DELETED', 0)->count();
                if ($att === 0) {
                    $r['errors'][] = 'Attachment is mandatory for ' . $type->TYPE_NAME;
                }
            }

            if (! $r['errors']) {
                $t = (int) $line->EXPENSE_TYPE_ID;
                $chk = $this->limits->check($storeId, $t, $from, $to, (float) $line->CLAIM_AMOUNT, null,
                    $pendingUsage[$t] ?? [], $pendingMonth[$t][$line->BILL_PERIOD] ?? 0);
                if ($chk['error']) {
                    $r['errors'][] = $chk['error'];
                }
                if ($chk['warning']) {
                    $r['warnings'][] = $chk['warning'];
                }
                $r['allocation'] = $chk['allocation'];
                foreach ($chk['allocation'] as $d => $a) {
                    $pendingUsage[$t][$d] = ($pendingUsage[$t][$d] ?? 0) + $a;
                }
                $pendingMonth[$t][$line->BILL_PERIOD] = ($pendingMonth[$t][$line->BILL_PERIOD] ?? 0) + (float) $line->CLAIM_AMOUNT;

                // Same type already entered on any of these dates: confirm, do not block.
                $dup = DB::table('PCM_EXPENSE_LINE')
                    ->where('STORE_ID', $storeId)->where('EXPENSE_TYPE_ID', $t)
                    ->whereIn('LINE_STATUS', LineStatus::LIMIT_ACTIVE)
                    ->where('DATE_FROM', '<=', $to)->where('DATE_TO', '>=', $from)
                    ->value('LINE_REF');
                if ($dup && ! in_array((int) $line->LINE_ID, $confirmedLineIds, true)) {
                    $r['confirm_required'] = "{$type->TYPE_NAME} is already entered for these date(s) ({$dup}). Is this entry correct?";
                }
            }

            $ok = $ok && ! $r['errors'] && ! $r['confirm_required'];
            $total += (float) $line->CLAIM_AMOUNT;
            $out[$line->LINE_ID] = $r;
        }

        $balanceError = null;
        if ($total > $bal['available_balance'] + 0.001) {
            $ok = false;
            $balanceError = sprintf('Total Rs %.2f is more than Available Balance Rs %.2f', $total, $bal['available_balance']);
        }

        return ['ok' => $ok, 'total' => round($total, 2), 'balance_error' => $balanceError, 'balance' => $bal, 'lines' => $out];
    }

    /* ----------------------------------------------------------------- submit */

    public function submit(object $user, int $hdrId, array $confirmedLineIds = []): array
    {
        return DB::transaction(function () use ($user, $hdrId, $confirmedLineIds) {
            $v = $this->validate($user, $hdrId, $confirmedLineIds, true);
            if (! $v['ok']) {
                throw new PcmException('VALIDATION_FAILED', 'Please fix the highlighted lines', 422, $v);
            }
            $now = now();
            foreach ($v['lines'] as $lineId => $r) {
                $line = DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->first();
                DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                    'LINE_STATUS'        => LineStatus::PENDING,
                    'CURRENT_LEVEL'      => 1,
                    'LEVEL_ASSIGNED_AT'  => $now,
                    'LIMIT_WARNING'      => $r['warnings'] ? implode('; ', $r['warnings']) : null,
                    'SAME_DAY_CONFIRMED' => in_array((int) $lineId, $confirmedLineIds, true) ? 1 : 0,
                    'UPDATED_AT'         => $now,
                ]);
                $this->limits->saveUsage($line, $r['allocation']);
                $this->access->log($lineId, null, 'SUBMIT', $user->USER_ID, null, (float) $line->AMOUNT);
            }
            $hdr = DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdrId)->first();
            DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdrId)->update(['STATUS' => 'SUBMITTED', 'SUBMITTED_AT' => $now, 'UPDATED_AT' => $now]);

            if ($approver = $this->notify->approverFor((int) $hdr->STORE_ID, 1)) {
                $store = DB::table('branches')->where('id', $hdr->STORE_ID)->first(['branch_name', 'branch_code']);
                $this->notify->notify($approver, 'PENDING_APPROVAL', count($v['lines']) . ' PCM line(s) pending',
                    sprintf('%s (%s) submitted %s for Rs %.2f', $store->branch_name, $store->branch_code, $hdr->SUBMISSION_NO, $v['total']));
            }

            return ['submission_no' => $hdr->SUBMISSION_NO, 'total' => $v['total'], 'balance' => $this->balance->forStore((int) $hdr->STORE_ID)];
        });
    }

    /* ------------------------------------------------- edit / withdraw / query */

    private function assertEditable(object $line): void
    {
        if ($line->LINE_STATUS !== LineStatus::PENDING || $line->FIRST_ACTION_DONE) {
            throw new PcmException('NOT_EDITABLE', 'Entry can be changed only before the first approval action');
        }
    }

    public function editLine(object $user, int $lineId, array $data): object
    {
        return DB::transaction(function () use ($user, $lineId, $data) {
            $line = $this->access->line($lineId, true);
            $this->access->assertOwnStore($user, (int) $line->STORE_ID);
            $this->assertEditable($line);
            $this->balance->forStore((int) $line->STORE_ID, true); // lock

            $from = $data['date_from'];
            $to = $data['date_to'] ?? $from;
            $amount = round((float) $data['amount'], 2);
            $typeId = (int) $data['expense_type_id'];
            $period = $this->periods->validateRange($from, $to);

            $chk = $this->limits->check((int) $line->STORE_ID, $typeId, $from, $to, $amount, $lineId);
            if ($chk['error']) {
                throw new PcmException('LIMIT', $chk['error'], 422, ['allowed' => $chk['allowed']]);
            }
            $bal = $this->balance->forStore((int) $line->STORE_ID);
            $extra = $amount - (float) $line->CLAIM_AMOUNT;
            if ($extra > $bal['available_balance'] + 0.001) {
                throw new PcmException('BALANCE', sprintf('Available Balance is only Rs %.2f', $bal['available_balance']));
            }
            $type = DB::table('PCM_EXPENSE_TYPE')->where('EXPENSE_TYPE_ID', $typeId)->first();
            if (! $type || ! $type->IS_ACTIVE) {
                throw new PcmException('TYPE', 'Expense type is not active');
            }
            if ($type->ATTACHMENT_MANDATORY && ! DB::table('PCM_ATTACHMENT')->where('LINE_ID', $lineId)->where('IS_DELETED', 0)->exists()) {
                throw new PcmException('ATTACHMENT', 'Attachment is mandatory for ' . $type->TYPE_NAME);
            }

            DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                'EXPENSE_TYPE_ID' => $typeId, 'DATE_FROM' => $from, 'DATE_TO' => $to, 'BILL_PERIOD' => $period,
                'AMOUNT' => $amount, 'CLAIM_AMOUNT' => $amount, 'REMARKS' => $data['remarks'] ?? $line->REMARKS,
                'LIMIT_WARNING' => $chk['warning'], 'UPDATED_AT' => now(),
            ]);
            $updated = $this->access->line($lineId);
            $this->limits->saveUsage($updated, $chk['allocation']);
            $this->access->log($lineId, null, 'EDIT', $user->USER_ID, (float) $line->AMOUNT, $amount);
            $this->recalcHeader((int) $line->HDR_ID);

            return $updated;
        });
    }

    public function withdrawLine(object $user, int $lineId): void
    {
        DB::transaction(function () use ($user, $lineId) {
            $line = $this->access->line($lineId, true);
            $this->access->assertOwnStore($user, (int) $line->STORE_ID);
            $this->assertEditable($line);
            DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                'LINE_STATUS' => LineStatus::WITHDRAWN, 'CURRENT_LEVEL' => null, 'UPDATED_AT' => now(),
            ]);
            $this->limits->clearUsage($lineId);
            $this->access->log($lineId, null, 'WITHDRAW', $user->USER_ID, (float) $line->CLAIM_AMOUNT, 0);
            $this->closeHeaderIfDone((int) $line->HDR_ID);
        });
    }

    public function resubmit(object $user, int $lineId, string $reply): void
    {
        DB::transaction(function () use ($user, $lineId, $reply) {
            $line = $this->access->line($lineId, true);
            $this->access->assertOwnStore($user, (int) $line->STORE_ID);
            if ($line->LINE_STATUS !== LineStatus::QUERY) {
                throw new PcmException('NOT_QUERY', 'Only queried lines can be resubmitted');
            }
            $level = $this->settings->get('QUERY_RETURN_TO', 'SAME_LEVEL') === 'L1' ? 1 : (int) ($line->QUERY_LEVEL ?: 1);
            DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId)->update([
                'LINE_STATUS' => LineStatus::PENDING, 'CURRENT_LEVEL' => $level, 'LEVEL_ASSIGNED_AT' => now(),
                'QUERY_LEVEL' => null, 'UPDATED_AT' => now(),
            ]);
            $this->access->log($lineId, $level, 'RESUBMIT', $user->USER_ID, (float) $line->CLAIM_AMOUNT, (float) $line->CLAIM_AMOUNT, $reply);
            if ($approver = $this->notify->approverFor((int) $line->STORE_ID, $level)) {
                $this->notify->notify($approver, 'QUERY_REPLIED', 'Query answered: ' . $line->LINE_REF, $reply, $lineId);
            }
        });
    }

    public function recalcHeader(int $hdrId): void
    {
        DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdrId)->update([
            'TOTAL_AMOUNT' => DB::table('PCM_EXPENSE_LINE')->where('HDR_ID', $hdrId)->where('LINE_STATUS', '<>', LineStatus::WITHDRAWN)->sum('AMOUNT'),
            'UPDATED_AT' => now(),
        ]);
    }

    /** Header is CLOSED when every line reached a final state. */
    public function closeHeaderIfDone(int $hdrId): void
    {
        $open = DB::table('PCM_EXPENSE_LINE')->where('HDR_ID', $hdrId)
            ->whereNotIn('LINE_STATUS', [LineStatus::POSTED, LineStatus::REJECT_ACCEPTED, LineStatus::WITHDRAWN])->exists();
        $openRec = DB::table('PCM_RECOVERABLE as r')->join('PCM_EXPENSE_LINE as l', 'l.LINE_ID', '=', 'r.LINE_ID')
            ->where('l.HDR_ID', $hdrId)->where('r.STATUS', 'OPEN')->exists();
        if (! $open && ! $openRec) {
            DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdrId)->update(['STATUS' => 'CLOSED', 'UPDATED_AT' => now()]);
        }
    }
}