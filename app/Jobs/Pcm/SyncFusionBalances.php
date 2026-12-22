<?php

namespace App\Jobs\Pcm;

use App\Services\Pcm\FusionSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** I3 + I1: posting status and approved balances from Fusion (daily, early morning). */
class SyncFusionBalances implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = 900;

    public function handle(FusionSyncService $sync): void
    {
        $sync->syncStatusAndBalances();
    }
}
