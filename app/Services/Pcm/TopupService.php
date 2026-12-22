<?php

namespace App\Services\Pcm;

use App\Exceptions\PcmException;
use Illuminate\Support\Facades\DB;

class TopupService
{
    public function __construct(private NumberService $numbers, private NotificationService $notify) {}

    public function request(object $user, float $amount, ?string $remarks): string
    {
        if ($amount <= 0) {
            throw new PcmException('AMOUNT', 'Amount must be greater than zero');
        }
        if (DB::table('PCM_TOPUP_REQUEST')->where('STORE_ID', $user->STORE_ID)->where('STATUS', 'REQUESTED')->exists()) {
            throw new PcmException('TOPUP_OPEN', 'A top-up request is already pending with Finance');
        }
        $no = $this->numbers->topup();
        DB::table('PCM_TOPUP_REQUEST')->insert([
            'REQUEST_NO' => $no, 'STORE_ID' => $user->STORE_ID, 'REQUESTED_BY' => $user->USER_ID,
            'REQUESTED_AMOUNT' => round($amount, 2), 'REMARKS' => $remarks, 'STATUS' => 'REQUESTED',
        ]);
        $store = DB::table('branches')->where('id', $user->STORE_ID)->first(['branch_name', 'branch_code']);
        $this->notify->notifyFinance('TOPUP_REQUEST', 'Top-up requested: ' . $no,
            sprintf('%s (%s) requested Rs %.2f. %s', $store->branch_name, $store->branch_code, $amount, (string) $remarks));

        return $no;
    }

    /** Finance approves (and issues in Fusion) or rejects. Balance changes only after the Fusion entry syncs. */
    public function decide(object $user, int $topupId, string $decision, ?float $issued, ?string $remarks): void
    {
        DB::transaction(function () use ($user, $topupId, $decision, $issued, $remarks) {
            $t = DB::table('PCM_TOPUP_REQUEST')->where('TOPUP_ID', $topupId)->lockForUpdate()->first() ?? throw PcmException::notFound();
            if ($t->STATUS !== 'REQUESTED') {
                throw new PcmException('TOPUP_DONE', 'Request already actioned');
            }
            $approve = strtoupper($decision) === 'APPROVE';
            if ($approve && (! $issued || $issued <= 0)) {
                throw new PcmException('ISSUED_AMOUNT', 'Issued amount is required');
            }
            DB::table('PCM_TOPUP_REQUEST')->where('TOPUP_ID', $topupId)->update([
                'STATUS' => $approve ? 'APPROVED' : 'REJECTED', 'ISSUED_AMOUNT' => $approve ? round($issued, 2) : null,
                'FINANCE_REMARKS' => $remarks, 'ACTION_BY' => $user->USER_ID, 'ACTION_AT' => now(),
            ]);
            $this->notify->notifyStore((int) $t->STORE_ID, 'TOPUP_' . ($approve ? 'APPROVED' : 'REJECTED'),
                'Top-up ' . ($approve ? 'approved' : 'rejected') . ': ' . $t->REQUEST_NO,
                $approve ? sprintf('Rs %.2f issued. Balance updates after the next morning sync.', $issued) : (string) $remarks);
        });
    }
}