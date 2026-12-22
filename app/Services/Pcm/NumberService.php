<?php

namespace App\Services\Pcm;

use Illuminate\Support\Facades\DB;

class NumberService
{
    /** PCM-2026-000001 / TUP-2026-000001 / RET-2026-000001 */
    public function next(string $sequence, string $prefix): string
    {
        $n = DB::selectOne("SELECT NEXT VALUE FOR dbo.{$sequence} AS N")->N;

        return sprintf('%s-%s-%06d', $prefix, now()->format('Y'), $n);
    }

    public function submission(): string { return $this->next('PCM_SEQ_SUBMISSION', 'PCM'); }
    public function topup(): string      { return $this->next('PCM_SEQ_TOPUP', 'TUP'); }
    public function balanceReturn(): string { return $this->next('PCM_SEQ_RETURN', 'RET'); }
}
