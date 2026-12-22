<?php

namespace App\Services\Pcm;

use App\Exceptions\PcmException;
use Illuminate\Support\Facades\DB;

class AccessService
{
    public function line(int $lineId, bool $lock = false): object
    {
        $q = DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $lineId);
        if ($lock) {
            $q->lockForUpdate();
        }

        return $q->first() ?? throw PcmException::notFound('Expense line not found');
    }

    /** User ka role (roles.name) diye gaye naamo mein se hai ya nahi. Upper/lower ka farq nahi padta. */
    public function hasRole(object $user, string ...$roles): bool
    {
        $mine = strtolower(trim((string) $user->ROLE));

        return in_array($mine, array_map(fn ($r) => strtolower(trim($r)), $roles), true);
    }

    public function assertOwnStore(object $user, int $storeId): void
    {
        if (! $this->hasRole($user, 'Store Manager') || (int) $user->STORE_ID !== $storeId) {
            throw PcmException::forbidden('This entry belongs to another store');
        }
    }

    /** Store ka Store Manager, store ka mapped approver, ya Super Admin / Admin. */
    public function canView(object $user, int $storeId): bool
    {
        if ($this->hasRole($user, 'Super Admin', 'Admin')) {
            return true;
        }
        if ($this->hasRole($user, 'Store Manager')) {
            return (int) $user->STORE_ID === $storeId;
        }

        return DB::table('PCM_APPROVER_MAP')->where('STORE_ID', $storeId)->where('APPROVER_USER_ID', $user->USER_ID)->exists();
    }

    public function assertCanView(object $user, int $storeId): void
    {
        if (! $this->canView($user, $storeId)) {
            throw PcmException::forbidden();
        }
    }

    public function log(int $lineId, ?int $level, string $action, ?int $by, ?float $before, ?float $after, ?string $reason = null): void
    {
        DB::table('PCM_APPROVAL_LOG')->insert([
            'LINE_ID' => $lineId, 'LEVEL_NO' => $level, 'ACTION' => $action, 'ACTION_BY' => $by,
            'AMOUNT_BEFORE' => $before, 'AMOUNT_AFTER' => $after, 'REASON' => $reason,
        ]);
    }
}