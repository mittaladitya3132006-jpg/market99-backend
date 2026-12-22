<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EnsureActivePosSession
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated'
            ], 401);
        }

        // Device UID header se lo (frontend ko bhejna hoga)
        $deviceUid = $request->header('X-Device-UID') ?? $request->input('device_uid');

        if (!$deviceUid) {
            return response()->json([
                'message' => 'Device UID missing',
                'code' => 'DEVICE_UID_REQUIRED'
            ], 401);
        }

        // FY code header se lo (frontend ko bhejna hoga)
        $fyCode = $request->header('X-FY-CODE') ?? $request->input('fy_code');

        if (!$fyCode) {
            return response()->json([
                'message' => 'FY Code missing',
                'code' => 'FY_REQUIRED'
            ], 401);
        }

        // user ka current active session check
        $session = DB::table('pos_user_sessions')
            ->where('user_id', $user->id)
            ->where('device_uid', $deviceUid)
            ->where('fy_code', $fyCode)
            ->where('active', 1)
            ->first();

        if (!$session) {
            return response()->json([
                'message' => 'Your POS session was terminated. Please login again.',
                'code' => 'SESSION_TERMINATED'
            ], 401);
        }

        DB::table('pos_user_sessions')
            ->where('id', $session->id)
            ->update([
                'last_seen_at' => now(),
                'updated_at' => now()
            ]);

        return $next($request);
    }
}