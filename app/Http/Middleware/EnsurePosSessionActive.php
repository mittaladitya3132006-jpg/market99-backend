<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EnsurePosSessionActive
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (!$user) return $next($request);

        $deviceUid = $request->header('X-Device-UID') ?? $request->input('device_uid');
        if (!$deviceUid) return $next($request);

        // latest session row for this device/user
        $session = DB::table('pos_user_sessions')
            ->where('user_id', $user->id)
            ->where('device_uid', $deviceUid)
            ->orderByDesc('id')
            ->first();

        if (!$session) {
            return response()->json([
                'code' => 'SESSION_NOT_FOUND',
                'message' => 'Session not found for this device. Please login again.'
            ], 401);
        }

        if ((int)($session->active ?? 0) !== 1) {

            $byName = null;
            if (!empty($session->terminated_by_user_id)) {
                $by = DB::table('users')
                    ->select('name')
                    ->where('id', $session->terminated_by_user_id)
                    ->first();
                $byName = $by?->name;
            }

            return response()->json([
                'code' => 'SESSION_TERMINATED',
                'message' => 'Your session has been terminated from another terminal.',
                'terminated' => [
                    'by_user_id' => $session->terminated_by_user_id,
                    'by_user_name' => $byName,
                    'from_terminal' => $session->terminated_from_terminal_code,
                    'at' => $session->terminated_at,
                    'branch_code' => $session->branch_code,
                ],
            ], 401);
        }

        // heartbeat update
        DB::table('pos_user_sessions')
            ->where('id', $session->id)
            ->update([
                'last_seen_at' => now(),
                'updated_at' => now(),
            ]);

        return $next($request);
    }
}