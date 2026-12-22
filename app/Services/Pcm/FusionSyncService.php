<?php

namespace App\Services\Pcm;

use App\Services\Pcm\Fusion\FusionClient;
use Illuminate\Support\Facades\DB;
use Throwable;

class FusionSyncService
{
    public function __construct(
        private FusionClient $fusion,
        private SettingService $settings,
        private AccessService $access,
        private NotificationService $notify,
        private EntryService $entries,
    ) {}

    private function startLog(string $code, ?int $by = null): int
    {
        return DB::table('PCM_SYNC_LOG')->insertGetId(['INTERFACE_CODE' => $code, 'STATUS' => 'RUNNING', 'TRIGGERED_BY' => $by]);
    }

    private function endLog(int $id, string $status, int $count, ?string $error = null): void
    {
        DB::table('PCM_SYNC_LOG')->where('SYNC_ID', $id)->update([
            'ENDED_AT' => now(), 'STATUS' => $status, 'RECORD_COUNT' => $count, 'ERROR_TEXT' => $error,
        ]);
    }

    /**
     * I3 + I1 together: posting status first, then balances, committed in ONE transaction,
     * so a line never leaves "Under Approval" before its amount is in the Fusion balance.
     */
    public function syncStatusAndBalances(?int $by = null): array
    {
        $log3 = $this->startLog('I3', $by);
        $log1 = $this->startLog('I1', $by);
        try {
            $lineRefs = DB::table('PCM_EXPENSE_LINE')->where('LINE_STATUS', LineStatus::SENT_TO_FUSION)->pluck('LINE_REF')->all();
            $retRefs = DB::table('PCM_BALANCE_RETURN')->where('STATUS', 'SENT_TO_FUSION')->pluck('RETURN_NO')->all();
            $statuses = $this->fusion->fetchStatuses(array_merge($lineRefs, $retRefs));
            $balances = $this->fusion->fetchBalances();
        } catch (Throwable $e) {
            $this->endLog($log3, 'FAILED', 0, $e->getMessage());
            $this->endLog($log1, 'FAILED', 0, $e->getMessage());
            $this->notifyIt('Fusion sync failed', $e->getMessage());

            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $counts = DB::transaction(function () use ($statuses, $balances) {
            $n3 = 0;
            foreach ($statuses as $ref => $st) {
                $line = DB::table('PCM_EXPENSE_LINE')->where('LINE_REF', $ref)->where('LINE_STATUS', LineStatus::SENT_TO_FUSION)->first();
                if ($line) {
                    if ($st['status'] === 'POSTED') {
                        DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $line->LINE_ID)->update([
                            'LINE_STATUS' => LineStatus::POSTED, 'FUSION_DOC_NO' => $st['doc_no'], 'FUSION_STATUS_AT' => now(), 'UPDATED_AT' => now(),
                        ]);
                        $this->access->log((int) $line->LINE_ID, null, 'FUSION_POSTED', null, (float) $line->CLAIM_AMOUNT, (float) $line->CLAIM_AMOUNT, $st['doc_no']);
                        $this->entries->closeHeaderIfDone((int) $line->HDR_ID);
                        $n3++;
                    } elseif ($st['status'] === 'REJECTED') {
                        DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $line->LINE_ID)->update([
                            'LINE_STATUS' => LineStatus::FUSION_REJECTED, 'FUSION_MESSAGE' => $st['message'], 'FUSION_STATUS_AT' => now(), 'UPDATED_AT' => now(),
                        ]);
                        $this->access->log((int) $line->LINE_ID, null, 'FUSION_REJECTED', null, (float) $line->CLAIM_AMOUNT, (float) $line->CLAIM_AMOUNT, $st['message']);
                        $this->notify->notifyFinance('FUSION_REJECTED', 'Rejected in Fusion: ' . $ref, (string) $st['message']);
                        $n3++;
                    }
                    continue;
                }
                $ret = DB::table('PCM_BALANCE_RETURN')->where('RETURN_NO', $ref)->where('STATUS', 'SENT_TO_FUSION')->first();
                if ($ret && in_array($st['status'], ['POSTED', 'REJECTED'], true)) {
                    $posted = $st['status'] === 'POSTED';
                    DB::table('PCM_BALANCE_RETURN')->where('RETURN_ID', $ret->RETURN_ID)->update([
                        'STATUS' => $posted ? 'POSTED' : 'FUSION_REJECTED', 'FUSION_DOC_NO' => $st['doc_no'],
                        'FUSION_MESSAGE' => $st['message'], 'UPDATED_AT' => now(),
                    ]);
                    $n3++;
                }
            }

            $n1 = 0;
            // Cost center (Fin_Act_Code) => branches.id. Blank ya 0 wali branches store nahi maani jaati.
            $stores = DB::table('branches')->get(['id', 'Fin_Act_Code'])
                ->mapWithKeys(fn ($b) => [trim((string) $b->Fin_Act_Code) => (int) $b->id])
                ->reject(fn ($id, $cc) => (string) $cc === '' || (string) $cc === '0')
                ->all();
            foreach ($balances as $b) {
                $storeId = $stores[$b['cost_center']] ?? null;
                if (! $storeId) {
                    continue;
                }
                DB::table('PCM_STORE_BALANCE')->updateOrInsert(['STORE_ID' => $storeId], [
                    'APPROVED_BALANCE' => round($b['balance'], 2), 'AS_OF_DATE' => $b['as_of'], 'LAST_SYNC_AT' => now(),
                ]);
                $n1++;
            }

            return [$n3, $n1];
        });

        $this->endLog($log3, 'SUCCESS', $counts[0]);
        $this->endLog($log1, 'SUCCESS', $counts[1]);

        return ['ok' => true, 'status_updates' => $counts[0], 'balances' => $counts[1]];
    }

    /** I2: every portal-approved line goes expense-wise to its ledger under the store cost center. */
    public function sendApproved(?int $by = null): array
    {
        $log = $this->startLog('I2', $by);
        $pettyCash = $this->settings->get('FUSION_PETTY_CASH_ACCOUNT', 'TBD');
        $sent = 0;
        $errors = [];

        $lines = DB::table('PCM_EXPENSE_LINE as l')
            ->join('branches as s', 's.id', '=', 'l.STORE_ID')
            ->join('PCM_EXPENSE_TYPE as t', 't.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')
            ->leftJoin('PCM_LEDGER_MAP as m', function ($j) {
                $j->on('m.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')->where('m.IS_ACTIVE', '=', 1);
            })
            ->where('l.LINE_STATUS', LineStatus::APPROVED)
            ->select('l.*', DB::raw('LTRIM(RTRIM(CAST(s.Fin_Act_Code AS NVARCHAR(50)))) AS FUSION_COST_CENTER'),
                's.branch_code AS STORE_CODE', 't.TYPE_NAME', 'm.FUSION_ACCOUNT')
            ->orderBy('l.STORE_ID')->get();

        foreach ($lines as $l) {
            if ($l->FUSION_COST_CENTER === '' || $l->FUSION_COST_CENTER === '0') {
                $errors[$l->LINE_REF] = 'Store has no Fusion cost center (Fin_Act_Code is blank/0 in branches)';
                continue;
            }
            if (! $l->FUSION_ACCOUNT) {
                $errors[$l->LINE_REF] = 'No ledger mapping for ' . $l->TYPE_NAME;
                continue;
            }
            $desc = mb_substr("PCM {$l->STORE_CODE} {$l->TYPE_NAME} {$l->LINE_REF}", 0, 240);
            $journal = [
                'batch_ref'       => $l->LINE_REF,
                'accounting_date' => substr((string) $l->DATE_TO, 0, 10),
                'source'          => $this->settings->get('FUSION_JOURNAL_SOURCE', 'PCM'),
                'category'        => $this->settings->get('FUSION_JOURNAL_CATEGORY', 'Petty Cash'),
                'lines' => [
                    ['reference' => $l->LINE_REF, 'side' => 'EXPENSE', 'cost_center' => $l->FUSION_COST_CENTER, 'account' => $l->FUSION_ACCOUNT,
                     'debit' => (float) $l->CLAIM_AMOUNT, 'credit' => 0, 'description' => $desc],
                    ['reference' => $l->LINE_REF, 'side' => 'PETTY_CASH', 'cost_center' => $l->FUSION_COST_CENTER, 'account' => $pettyCash,
                     'debit' => 0, 'credit' => (float) $l->CLAIM_AMOUNT, 'description' => $desc],
                ],
            ];
            try {
                $res = $this->fusion->postJournal($journal);
            } catch (Throwable $e) {
                $res = ['accepted' => false, 'message' => $e->getMessage()];
            }
            if ($res['accepted']) {
                DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $l->LINE_ID)->where('LINE_STATUS', LineStatus::APPROVED)->update([
                    'LINE_STATUS' => LineStatus::SENT_TO_FUSION, 'FUSION_SENT_AT' => now(), 'FUSION_MESSAGE' => null, 'UPDATED_AT' => now(),
                ]);
                $this->access->log((int) $l->LINE_ID, null, 'FUSION_SENT', $by, (float) $l->CLAIM_AMOUNT, (float) $l->CLAIM_AMOUNT);
                $sent++;
            } else {
                DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $l->LINE_ID)->update(['FUSION_MESSAGE' => $res['message']]);
                $errors[$l->LINE_REF] = $res['message'];
            }
        }

        $sent += $this->sendReturns($errors);
        $this->endLog($log, $errors ? 'FAILED' : 'SUCCESS', $sent, $errors ? json_encode($errors) : null);
        if ($errors) {
            $this->notifyIt('Fusion posting errors', json_encode($errors));
        }

        return ['sent' => $sent, 'errors' => $errors];
    }

    /** I4: store closure - Dr cash deposit account, Cr petty cash. */
    private function sendReturns(array &$errors): int
    {
        $pettyCash = $this->settings->get('FUSION_PETTY_CASH_ACCOUNT', 'TBD');
        $cashAcc = $this->settings->get('FUSION_CASH_DEPOSIT_ACCOUNT', 'TBD');
        $n = 0;
        $rows = DB::table('PCM_BALANCE_RETURN as r')->join('branches as s', 's.id', '=', 'r.STORE_ID')
            ->where('r.STATUS', 'APPROVED')->where('r.AMOUNT', '>', 0)
            ->select('r.*', DB::raw('LTRIM(RTRIM(CAST(s.Fin_Act_Code AS NVARCHAR(50)))) AS FUSION_COST_CENTER'), 's.branch_code AS STORE_CODE')
            ->get();
        foreach ($rows as $r) {
            if ($r->FUSION_COST_CENTER === '' || $r->FUSION_COST_CENTER === '0') {
                $errors[$r->RETURN_NO] = 'Store has no Fusion cost center (Fin_Act_Code is blank/0 in branches)';
                continue;
            }
            $desc = "PCM balance return {$r->STORE_CODE} {$r->DEPOSIT_REF}";
            try {
                $res = $this->fusion->postJournal([
                    'batch_ref' => $r->RETURN_NO, 'accounting_date' => substr((string) $r->DEPOSIT_DATE, 0, 10),
                    'source' => $this->settings->get('FUSION_JOURNAL_SOURCE', 'PCM'), 'category' => $this->settings->get('FUSION_JOURNAL_CATEGORY', 'Petty Cash'),
                    'lines' => [
                        ['reference' => $r->RETURN_NO, 'side' => 'CASH', 'cost_center' => $r->FUSION_COST_CENTER, 'account' => $cashAcc, 'debit' => (float) $r->AMOUNT, 'credit' => 0, 'description' => $desc],
                        ['reference' => $r->RETURN_NO, 'side' => 'PETTY_CASH', 'cost_center' => $r->FUSION_COST_CENTER, 'account' => $pettyCash, 'debit' => 0, 'credit' => (float) $r->AMOUNT, 'description' => $desc],
                    ],
                ]);
            } catch (Throwable $e) {
                $res = ['accepted' => false, 'message' => $e->getMessage()];
            }
            if ($res['accepted']) {
                DB::table('PCM_BALANCE_RETURN')->where('RETURN_ID', $r->RETURN_ID)->update(['STATUS' => 'SENT_TO_FUSION', 'UPDATED_AT' => now()]);
                $n++;
            } else {
                $errors[$r->RETURN_NO] = $res['message'];
            }
        }

        return $n;
    }

    private function notifyIt(string $title, string $message): void
    {
        // IT role POS ke roles mein nahi hai, sync/posting ke alerts Finance/Admin group ko jaate hain.
        $this->notify->notifyFinance('SYNC_FAILED', $title, $message);
    }
}