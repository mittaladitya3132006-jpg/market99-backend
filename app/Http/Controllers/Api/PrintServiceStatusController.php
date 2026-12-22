<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
/**
 * Print Service Status — for the IT/Sync dashboard UI.
 *
 * GET /api/print-service-status/summary   -> counts (running / offline / update_pending)
 * GET /api/print-service-status/detailed  -> full list, every terminal, with branch name
 * GET /api/print-service-status/offline   -> only offline/stale terminals (needs attention)
 */
class PrintServiceStatusController extends Controller
{
    private const DB_CONN = 'sqlsrv'; // cpdb
    private const STALE_MINUTES = 40; // heartbeat every 30 min + 10 min buffer

    public function summary(): JsonResponse
    {
        $row = DB::connection(self::DB_CONN)
            ->table('print_service_status')
            ->selectRaw("
                COUNT(*) AS total_stores_tracked,
                SUM(CASE WHEN status = 'running' AND last_seen_at >= DATEADD(MINUTE, ?, GETDATE()) THEN 1 ELSE 0 END) AS stores_running_now,
                SUM(CASE WHEN last_seen_at < DATEADD(MINUTE, ?, GETDATE()) OR last_seen_at IS NULL THEN 1 ELSE 0 END) AS stores_offline_or_stale,
                SUM(CASE WHEN status = 'update_pending' THEN 1 ELSE 0 END) AS stores_update_pending
            ", [-self::STALE_MINUTES, -self::STALE_MINUTES])
            ->first();

        return response()->json([
            'success' => true,
            'data'    => $row,
        ]);
    }

    public function detailed(): JsonResponse
    {
        $rows = $this->baseQuery()
            ->orderByRaw("
                CASE
                    WHEN ps.last_seen_at IS NULL THEN 1
                    WHEN ps.last_seen_at < DATEADD(MINUTE, ?, GETDATE()) THEN 2
                    ELSE 3
                END
            ", [-self::STALE_MINUTES])
            ->orderBy('bm.branch_name')
            ->get();

        return response()->json([
            'success' => true,
            'count'   => $rows->count(),
            'data'    => $rows,
        ]);
    }

    public function offline(): JsonResponse
    {
        $rows = $this->baseQuery()
            ->where(function ($q) {
                $q->whereRaw("ps.last_seen_at < DATEADD(MINUTE, ?, GETDATE())", [-self::STALE_MINUTES])
                  ->orWhereNull('ps.last_seen_at');
            })
            ->orderBy('ps.last_seen_at', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'count'   => $rows->count(),
            'data'    => $rows,
        ]);
    }

    /**
     * Shared join + select used by detailed() and offline().
     * Chain: print_service_status.terminal_id -> user_sessions.terminal_fingerprint
     *        -> user_id -> pos_terminals.user_id -> branch_code
     *        -> branches.branch_code -> branch_name
     */
private function baseQuery()
{
    $latestSessions = DB::connection(self::DB_CONN)
        ->table('user_sessions')
        ->select('terminal_fingerprint', DB::raw('MAX(id) as latest_session_id')) // ya MAX(created_at) if id sequential nahi
        ->groupBy('terminal_fingerprint');

    return DB::connection(self::DB_CONN)
        ->table('print_service_status as ps')
        ->leftJoinSub($latestSessions, 'ls', function ($join) {
            $join->on('ps.terminal_id', '=', 'ls.terminal_fingerprint');
        })
        ->leftJoin('user_sessions as us', 'us.id', '=', 'ls.latest_session_id')
        ->leftJoin('pos_terminals as pt', 'pt.user_id', '=', 'us.user_id')
        ->leftJoin('branches as bm', 'bm.branch_code', '=', 'pt.branch_code')
        ->select([
            'ps.terminal_id',
            'ps.version',
            'ps.status',
            'ps.last_seen_at',
            'us.user_id',
            'bm.branch_name',
            DB::raw('DATEDIFF(MINUTE, ps.last_seen_at, GETDATE()) AS minutes_since_last_seen'),
            DB::raw("
                CASE
                    WHEN ps.last_seen_at IS NULL THEN 'NEVER CONNECTED'
                    WHEN ps.status = 'running' AND ps.last_seen_at >= DATEADD(MINUTE, -" . self::STALE_MINUTES . ", GETDATE()) THEN 'RUNNING'
                    WHEN ps.status = 'update_pending' THEN 'UPDATE PENDING'
                    ELSE 'OFFLINE'
                END AS live_status
            "),
        ]);
}
    public function heartbeat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'terminal_id' => 'required|string|max:100',
            'status'      => 'required|string|in:running,update_pending,stopped',
            'version'     => 'nullable|string|max:50',
        ]);

        DB::connection(self::DB_CONN)
            ->table('print_service_status')
            ->updateOrInsert(
                ['terminal_id' => $validated['terminal_id']],
                [
                    'status'       => $validated['status'],
                    'version'      => $validated['version'] ?? null,
                    'last_seen_at' => now(),
                ]
            );

        return response()->json([
            'success' => true,
            'message' => 'Heartbeat recorded',
        ]);
    }
}