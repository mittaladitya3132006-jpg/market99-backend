<?php
// app/Http/Controllers/Api/SyncAuditController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class SyncAuditController extends Controller
{
    // ── Frontend se log insert ──
    public function store(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'sync_type'     => 'required|string|max:50',
            'status'        => 'required|in:success,failed,partial',
            'synced_count'  => 'nullable|integer|min:0',
            'backend_total' => 'nullable|integer|min:0',
            'count_mismatch'=> 'nullable|boolean',
            'error_message' => 'nullable|string|max:500',
            'triggered_by'  => 'nullable|in:auto,manual',
        ]);

        $branchCode = $user->activeBranchRole->branch->branch_code ?? null;

        if (!$branchCode) {
            return response()->json(['ok' => false, 'msg' => 'No branch mapping'], 400);
        }

        DB::table('sync_audit_logs')->insert([
            'user_id'        => $user->id,
            'branch_code'    => $branchCode,
            'sync_type'      => $validated['sync_type'],
            'status'         => $validated['status'],
            'synced_count'   => $validated['synced_count']  ?? 0,
            'backend_total'  => $validated['backend_total'] ?? 0,
            'count_mismatch' => !empty($validated['count_mismatch']) ? 1 : 0, // BIT-safe
            'error_message'  => $validated['error_message'] ?? null,
            'triggered_by'   => $validated['triggered_by']  ?? 'auto',
            'synced_at'      => now(),
        ]);

        return response()->json(['ok' => true]);
    }

    // ── Admin dashboard ke liye logs fetch ──
    public function index(Request $request)
    {
        $query = DB::table('sync_audit_logs as s')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->select([
                's.id',
                's.branch_code',
                's.sync_type',
                's.status',
                's.synced_count',
                's.backend_total',
                's.count_mismatch',
                's.error_message',
                's.triggered_by',
                's.synced_at',
                'u.name as user_name',
                'u.email as user_email',
            ])
            ->orderByDesc('s.synced_at');

        // ── Filters ──
        if ($request->filled('branch_code')) {
            $query->where('s.branch_code', $request->branch_code);
        }
        if ($request->filled('sync_type')) {
            $query->where('s.sync_type', $request->sync_type);
        }
        if ($request->filled('status')) {
            $query->where('s.status', $request->status);
        }

        // MSSQL-friendly date filter (avoid whereDate / DATE() function)
        if ($request->filled('date')) {
            $dayStart = Carbon::parse($request->date)->startOfDay()->format('Y-m-d H:i:s');
            $dayEnd   = Carbon::parse($request->date)->endOfDay()->format('Y-m-d H:i:s');
            $query->whereBetween('s.synced_at', [$dayStart, $dayEnd]);
        }

        if ($request->filled('mismatch_only')) {
            $query->where('s.count_mismatch', 1); // BIT-safe
        }

        $logs = $query->paginate($request->get('per_page', 50));

        return response()->json([
            'ok'   => true,
            'data' => $logs,
        ]);
    }
}