<?php

namespace App\Services\Pcm;

use Illuminate\Support\Facades\DB;

class BalanceService
{
    /**
     * Store screen balances.
     * Available = Approved (Fusion) - Under Approval - Recoverable (open)
     */
    public function forStore(int $storeId, bool $lock = false): array
    {
        $balQ = DB::table('PCM_STORE_BALANCE')->where('STORE_ID', $storeId);
        if ($lock) {
            $balQ->lockForUpdate();   // serialises submissions of the same store
        }
        $bal = $balQ->first();

        $under = (float) DB::table('PCM_EXPENSE_LINE')
            ->where('STORE_ID', $storeId)
            ->whereIn('LINE_STATUS', LineStatus::UNDER_APPROVAL)
            ->sum('CLAIM_AMOUNT');

        $recoverable = (float) DB::table('PCM_RECOVERABLE')
            ->where('STORE_ID', $storeId)->where('STATUS', 'OPEN')
            ->sum('AMOUNT');

        $approved = (float) ($bal->APPROVED_BALANCE ?? 0);

        return [
            'approved_balance'  => round($approved, 2),
            'under_approval'    => round($under, 2),
            'recoverable'       => round($recoverable, 2),
            'available_balance' => round($approved - $under - $recoverable, 2),
            'as_of_date'        => $bal->AS_OF_DATE ?? null,
            'last_sync_at'      => $bal->LAST_SYNC_AT ?? null,
        ];
    }

    /** Make sure a balance row exists so it can be locked. */
    public function ensureRow(int $storeId): void
    {
        if (! DB::table('PCM_STORE_BALANCE')->where('STORE_ID', $storeId)->exists()) {
            DB::table('PCM_STORE_BALANCE')->insert(['STORE_ID' => $storeId, 'APPROVED_BALANCE' => 0]);
        }
    }
}
