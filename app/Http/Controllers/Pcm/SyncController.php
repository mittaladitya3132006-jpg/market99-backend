<?php

namespace App\Http\Controllers\Pcm;

use App\Exceptions\PcmException;
use App\Services\Pcm\FusionSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SyncController extends PcmController
{
    /** S14 */
    public function logs(Request $request)
    {
        return $this->ok(DB::table('PCM_SYNC_LOG')->when($request->query('interface'), fn ($q, $v) => $q->where('INTERFACE_CODE', $v))
            ->orderByDesc('SYNC_ID')->limit(200)->get());
    }

    /** Manual re-run: 'balance' (I3+I1) or 'post' (I2+I4). */
    public function run(Request $request, string $interface, FusionSyncService $sync)
    {
        $by = $this->user($request)->USER_ID;

        return $this->ok(match ($interface) {
            'balance' => $sync->syncStatusAndBalances($by),
            'post'    => $sync->sendApproved($by),
            default   => throw new PcmException('INTERFACE', 'Use balance or post'),
        });
    }
}
