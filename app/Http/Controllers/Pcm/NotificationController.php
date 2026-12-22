<?php

namespace App\Http\Controllers\Pcm;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends PcmController
{
    /** POS bell */
    public function index(Request $request)
    {
        $u = $this->user($request);

        return $this->ok([
            'unread' => DB::table('PCM_NOTIFICATION')->where('USER_ID', $u->USER_ID)->where('IS_READ', 0)->count(),
            'items'  => DB::table('PCM_NOTIFICATION')->where('USER_ID', $u->USER_ID)->orderByDesc('NOTIFICATION_ID')->limit(50)
                ->get(['NOTIFICATION_ID', 'NOTIF_TYPE', 'TITLE', 'MESSAGE', 'LINE_ID', 'IS_READ', 'CREATED_AT']),
        ]);
    }

    public function markRead(Request $request, int $id)
    {
        DB::table('PCM_NOTIFICATION')->where('NOTIFICATION_ID', $id)->where('USER_ID', $this->user($request)->USER_ID)->update(['IS_READ' => 1]);

        return $this->ok(true);
    }
}
