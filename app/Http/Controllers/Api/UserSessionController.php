<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class UserSessionController extends Controller
{
    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    public function index()
    {
        $posSessions = DB::table('pos_user_sessions as pus')
            ->leftJoin('users as u', 'u.id', '=', 'pus.user_id')
            ->leftJoin('user_sessions as us', function ($join) {
                $join->on('us.user_id', '=', 'pus.user_id')
                     ->on('us.device_uid', '=', 'pus.device_uid');
            })
            ->leftJoin('branches as b', 'b.branch_code', '=', 'pus.branch_code')
            ->select(
                DB::raw('pus.id as id'),
                DB::raw('NULL as web_session_id'),
                DB::raw('pus.user_id as user_id'),
                DB::raw('u.user_uid as user_uid'),
                DB::raw('pus.branch_code as branch_code'),
                DB::raw('b.branch_name as branch_name'),
                DB::raw('pus.terminal_code as terminal_code'),
                DB::raw('pus.device_uid as device_uid'),
                DB::raw('pus.fy_code as fy_code'),
                DB::raw('pus.fin_year as fin_year'),
                DB::raw('pus.active as active'),
                DB::raw('pus.last_seen_at as last_seen_at'),
                DB::raw('us.session_key as session_key'),
				DB::raw('us.terminal_fingerprint as terminal_fingerprint'),
                DB::raw("'pos' as session_source"),   
                DB::raw('pus.created_at as created_at')
            );

        $webOnlySessions = DB::table('user_sessions as us')
            ->leftJoin('users as u', 'u.id', '=', 'us.user_id')
            ->leftJoin('pos_user_sessions as pus', function ($join) {
                $join->on('pus.user_id', '=', 'us.user_id')
                     ->on('pus.device_uid', '=', 'us.device_uid');
            })
            ->whereNull('pus.id')
            ->select(
                DB::raw('NULL as id'),
                DB::raw('us.id as web_session_id'),
                DB::raw('us.user_id as user_id'),
                DB::raw('u.user_uid as user_uid'),
                DB::raw('NULL as branch_code'),
                DB::raw('NULL as branch_name'),
                DB::raw('NULL as terminal_code'),
                DB::raw('us.device_uid as device_uid'),
                DB::raw('NULL as fy_code'),
                DB::raw('NULL as fin_year'),
                DB::raw('us.active as active'),
                DB::raw('us.last_seen_at as last_seen_at'),
                DB::raw('us.session_key as session_key'),
				DB::raw('us.terminal_fingerprint as terminal_fingerprint'),
                DB::raw("'web' as session_source"),   
                DB::raw('us.created_at as created_at')
            );

        $sessions = $posSessions
            ->unionAll($webOnlySessions)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => true,
            'data'   => $sessions
        ]);
    }

    /**
     * TERMINATE SESSION
     */
    public function terminate(Request $request, $id)
    {
        DB::beginTransaction();

        try {
            $nowStr = $this->nowStr();

            $terminationData = [
                'active'                => 0,
                'terminated_at'         => $nowStr,
                'terminated_by_user_id' => $request->terminated_by_user_id,
                'updated_at'            => $nowStr,
            ];

            $posSession = DB::table('pos_user_sessions')
                ->where('id', $id)
                ->first();

            if ($posSession) {
                DB::table('pos_user_sessions')
                    ->where('id', $id)
                    ->update($terminationData);

                DB::table('user_sessions')
                    ->where('user_id', $posSession->user_id)
                    ->where('device_uid', $posSession->device_uid)
                    ->update($terminationData);

            } else {
                $webSession = DB::table('user_sessions')
                    ->where('id', $id)
                    ->first();

                if (!$webSession) {
                    DB::rollBack();
                    return response()->json([
                        'status'  => false,
                        'message' => 'Session not found'
                    ], 404);
                }

                DB::table('user_sessions')
                    ->where('id', $id)
                    ->update($terminationData);
            }

            DB::commit();

            return response()->json([
                'status'  => true,
                'message' => 'Session terminated successfully'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status'  => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
}