<?php

namespace App\Services\Pcm;

use App\Mail\PcmMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class NotificationService
{
    /** POS bell notification; e-mail is sent by SendPendingEmails job. */
    public function notify(int $userId, string $type, string $title, string $message, ?int $lineId = null, bool $email = true): void
    {
        DB::table('PCM_NOTIFICATION')->insert([
            'USER_ID'       => $userId,
            'NOTIF_TYPE'    => $type,
            'TITLE'         => mb_substr($title, 0, 150),
            'MESSAGE'       => mb_substr($message, 0, 1000),
            'LINE_ID'       => $lineId,
            'EMAIL_SENT_AT' => $email ? null : now(),  // non-null = no e-mail needed
        ]);
    }

    /** Is store ke is level ka mapped approver (PCM_APPROVER_MAP), agar uska POS user active ho. */
    public function approverFor(int $storeId, int $level): ?int
    {
        $id = DB::table('PCM_APPROVER_MAP as m')
            ->join('users as u', 'u.id', '=', 'm.APPROVER_USER_ID')
            ->where('m.STORE_ID', $storeId)->where('m.LEVEL_NO', $level)->where('u.is_active', 1)
            ->value('m.APPROVER_USER_ID');

        return $id ? (int) $id : null;
    }

    /** Store (branches.id) ka Store Manager: user_branch_roles mein us branch pe assigned active 'Store Manager'. */
    public function storeManager(int $storeId): ?int
    {
        $id = DB::table('user_branch_roles as ubr')
            ->join('roles as r', 'r.id', '=', 'ubr.role_id')
            ->join('branches as b', 'b.branch_code', '=', 'ubr.branch_code')
            ->join('users as u', 'u.id', '=', 'ubr.user_id')
            ->where('b.id', $storeId)->where('r.name', 'Store Manager')
            ->where('ubr.is_active', 1)->where('u.is_active', 1)
            ->value('u.id');

        return $id ? (int) $id : null;
    }

    /** Finance / Admin group: active users jinka role 'Super Admin' ya 'Admin' hai. */
    public function financeUsers(): array
    {
        return array_map('intval', DB::table('users as u')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->whereIn('r.name', ['Super Admin', 'Admin'])->where('u.is_active', 1)
            ->pluck('u.id')->all());
    }

    public function notifyStore(int $storeId, string $type, string $title, string $message, ?int $lineId = null): void
    {
        if ($sm = $this->storeManager($storeId)) {
            $this->notify($sm, $type, $title, $message, $lineId);
        }
    }

    public function notifyFinance(string $type, string $title, string $message): void
    {
        foreach ($this->financeUsers() as $uid) {
            $this->notify($uid, $type, $title, $message);
        }
    }

    public function emailDirect(string $to, string $title, string $message): void
    {
        if ($to !== '') {
            Mail::to($to)->send(new PcmMail($title, $message));
        }
    }
}