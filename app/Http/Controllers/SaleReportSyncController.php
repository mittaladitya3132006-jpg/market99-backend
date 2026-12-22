<?php

namespace App\Http\Controllers;

use App\Services\SaleReportSyncService;
use Illuminate\Http\Request;

class SaleReportSyncController extends Controller
{
    /**
     * POST /api/sale-report/sync
     * Body: { "branch_code": "5003", "date": "2026-09-01" }
     */
    public function sync(Request $request, SaleReportSyncService $service)
    {
        $request->validate([
            'branch_code' => 'required|string',
            'date'        => 'required|date_format:Y-m-d',
        ]);

        $inserted = $service->sync(
            $request->input('branch_code'),
            $request->input('date')
        );

        return response()->json([
            'branch_code' => $request->input('branch_code'),
            'date'        => $request->input('date'),
            'inserted'    => $inserted,
        ]);
    }
}