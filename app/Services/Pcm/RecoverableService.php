<?php

namespace App\Services\Pcm;

use App\Exceptions\PcmException;
use Illuminate\Support\Facades\DB;

class RecoverableService
{
    public function __construct(private AccessService $access, private EntryService $entries) {}

    public function forStore(int $storeId, bool $openOnly = true): array
    {
        return DB::table('PCM_RECOVERABLE as r')
            ->join('PCM_EXPENSE_LINE as l', 'l.LINE_ID', '=', 'r.LINE_ID')
            ->join('PCM_EXPENSE_TYPE as t', 't.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')
            ->join('users as u', 'u.id', '=', 'r.ACTION_BY')
            ->leftJoin('PCM_APPROVAL_SETTING as a', 'a.LEVEL_NO', '=', 'r.LEVEL_NO')
            ->where('r.STORE_ID', $storeId)
            ->when($openOnly, fn ($q) => $q->where('r.STATUS', 'OPEN'))
            ->orderByDesc('r.CREATED_AT')
            ->select('r.RECOVERABLE_ID', 'l.LINE_ID', 'l.LINE_REF', 't.TYPE_NAME', 'l.DATE_FROM', 'l.DATE_TO', 'l.AMOUNT AS BILL_AMOUNT',
                'r.AMOUNT', 'r.SOURCE', 'a.LEVEL_NAME', 'u.name AS ACTION_BY_NAME', 'r.REASON', 'r.STATUS', 'r.CREATED_AT', 'r.ACCEPTED_AT')
            ->get()->all();
    }

    /** "Accept Rejection": the store manager bears the amount; it leaves the expense and Available Balance goes up. */
    public function accept(object $user, int $recoverableId): void
    {
        DB::transaction(function () use ($user, $recoverableId) {
            $rec = DB::table('PCM_RECOVERABLE')->where('RECOVERABLE_ID', $recoverableId)->lockForUpdate()->first()
                ?? throw PcmException::notFound();
            $this->access->assertOwnStore($user, (int) $rec->STORE_ID);
            if ($rec->STATUS !== 'OPEN') {
                throw new PcmException('ALREADY_ACCEPTED', 'Already accepted');
            }
            DB::table('PCM_RECOVERABLE')->where('RECOVERABLE_ID', $recoverableId)->update([
                'STATUS' => 'ACCEPTED', 'ACCEPTED_BY' => $user->USER_ID, 'ACCEPTED_AT' => now(),
            ]);
            $line = $this->access->line((int) $rec->LINE_ID, true);
            if ($line->LINE_STATUS === LineStatus::REJECTED) {
                DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $line->LINE_ID)
                    ->update(['LINE_STATUS' => LineStatus::REJECT_ACCEPTED, 'UPDATED_AT' => now()]);
            }
            $this->access->log((int) $line->LINE_ID, null, 'ACCEPT_REJECTION', $user->USER_ID, (float) $rec->AMOUNT, 0);
            $this->entries->closeHeaderIfDone((int) $line->HDR_ID);
        });
    }
}