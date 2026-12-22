<?php

namespace App\Http\Controllers;

use App\Services\OracleArSyncService;
use Illuminate\Http\Request;

class OracleArSyncController extends Controller
{
    /**
     * POST /api/oracle-ar/sync
     * Body: { "branch_code": "5003", "date": "2026-09-01" }
     */
    public function sync(Request $request, OracleArSyncService $service)
    {
        $request->validate([
            'branch_code' => 'required|string',
            'date'        => 'required|date_format:Y-m-d',
        ]);

        $result = $service->sync(
            $request->input('branch_code'),
            $request->input('date')
        );

        return response()->json($result);
    }
}