<?php

namespace App\Jobs\Pcm;

use App\Services\Pcm\FusionSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** I2 + I4: portal-approved lines and store balance returns to Fusion as unposted journals. */
class SendApprovedToFusion implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = 900;

    public function handle(FusionSyncService $sync): void
    {
        $sync->sendApproved();
    }
}
