<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;

class SyncMonitorController extends Controller
{

    /*
    ==========================================
     SYNC STATUS LIST (FROM api_configs)
    ==========================================
    */

    public function status()
    {

        $apis = DB::table('api_configs')
            ->where('is_active', 1)
            ->select('api_code', 'api_name')
            ->get();

        $result = [];

        foreach ($apis as $api) {

            $lastLog = DB::table('sync_logs')
                ->where('sync_type', $api->api_code)
                ->orderByDesc('finished_at')
                ->first();

            $result[] = [

                'api_code' => $api->api_code,
                'api_name' => $api->api_name,

                'last_sync_at' => $lastLog->finished_at ?? null,

                'rows_synced' => $lastLog->total_rows ?? 0,

                'success' => $lastLog->success ?? null,

                'message' => $lastLog->message ?? null,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $result
        ]);
    }


    /*
    ==========================================
    📜 SYNC HISTORY
    ==========================================
    */

    public function history()
    {

        $logs = DB::table('sync_logs')
            ->orderByDesc('started_at')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $logs
        ]);
    }
}