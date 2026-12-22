<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PosSyncHealthStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class PosSyncHealthController extends Controller
{
    public function heartbeat(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'device_uid'              => 'required|string|max:64',
            'branch_code'             => 'nullable|string|max:32',
            'counts'                  => 'required|array',
            'counts.pending'          => 'nullable|integer|min:0',
            'counts.processing'       => 'nullable|integer|min:0',
            'counts.failed'           => 'nullable|integer|min:0',
            'counts.dead'             => 'nullable|integer|min:0',
            'stuck_count'             => 'nullable|integer|min:0',
            'oldest_stuck_at'         => 'nullable|date',
            'stuck_rows'              => 'nullable|array',
            'reported_at'             => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $data   = $validator->validated();
        $counts = $data['counts'] ?? [];

        PosSyncHealthStatus::updateOrCreate(
            ['device_uid' => $data['device_uid']],
            [
                'branch_code'       => $data['branch_code'] ?? null,
                'pending_count'     => $counts['pending'] ?? 0,
                'processing_count'  => $counts['processing'] ?? 0,
                'failed_count'      => $counts['failed'] ?? 0,
                'dead_count'        => $counts['dead'] ?? 0,
                'stuck_count'       => $data['stuck_count'] ?? 0,
                'oldest_stuck_at'   => $data['oldest_stuck_at'] ?? null,
                'stuck_rows'        => $data['stuck_rows'] ?? [],
                'reported_at'       => $data['reported_at'] ?? null,
                // Server clock, not the terminal's — a terminal with a
                // wrong system clock shouldn't be able to fake freshness.
                'last_heartbeat_at' => now(),
            ]
        );

        return response()->json(['success' => true, 'message' => 'Heartbeat recorded']);
    }

    /**
     * GET /pos/central/sync-health/summary
     * GET /pos/central/sync-health/summary?device_uid=xxxx
     * Powers src/pages/admin/SyncHealthMonitor.jsx — global "Refresh Now"
     * calls this with no filter, the per-row "Refresh" button calls it
     * with ?device_uid= to update just that one terminal.
     */
    public function summary(Request $request)
    {
        $query = PosSyncHealthStatus::query();

        if ($request->filled('device_uid')) {
            $query->where('device_uid', $request->input('device_uid'));
        }

        $rows = $query->orderByDesc('updated_at')->get()->map(function ($row) {
            return [
                'device_uid'        => $row->device_uid,
                'branch_code'       => $row->branch_code,
                // TODO: join to your branches table on branch_code if you
                // want a human-readable name here — frontend already falls
                // back to branch_code when branch_name is null.
                'branch_name'       => null,
                'counts'            => [
                    'pending'    => $row->pending_count,
                    'processing' => $row->processing_count,
                    'failed'     => $row->failed_count,
                    'dead'       => $row->dead_count,
                ],
                'stuck_count'       => $row->stuck_count,
                'oldest_stuck_at'   => optional($row->oldest_stuck_at)->toIso8601String(),
                'last_heartbeat_at' => optional($row->last_heartbeat_at)->toIso8601String(),
                'stuck_rows'        => $row->stuck_rows ?? [],
            ];
        });

        return response()->json(['success' => true, 'data' => $rows]);
    }
}
