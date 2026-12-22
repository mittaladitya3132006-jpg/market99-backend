<?php

namespace App\Jobs\Pcm;

use App\Mail\PcmMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendPendingEmails implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        $rows = DB::table('PCM_NOTIFICATION as n')->join('users as u', 'u.id', '=', 'n.USER_ID')
            ->whereNull('n.EMAIL_SENT_AT')->orderBy('n.NOTIFICATION_ID')->limit(200)
            ->select('n.NOTIFICATION_ID', 'n.TITLE', 'n.MESSAGE', 'u.email as EMAIL')->get();

        foreach ($rows as $r) {
            try {
                if ($r->EMAIL) {
                    Mail::to($r->EMAIL)->send(new PcmMail($r->TITLE, $r->MESSAGE));
                }
                DB::table('PCM_NOTIFICATION')->where('NOTIFICATION_ID', $r->NOTIFICATION_ID)->update(['EMAIL_SENT_AT' => now()]);
            } catch (Throwable $e) {
                Log::warning('PCM mail failed', ['id' => $r->NOTIFICATION_ID, 'error' => $e->getMessage()]);
            }
        }
    }
}