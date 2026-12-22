<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BranchMasterSyncService;
use Illuminate\Http\Request;

class BranchMasterSyncController extends Controller
{
    public function sync(Request $request, BranchMasterSyncService $service)
    {
        $request->validate([
            'branch_code' => 'nullable|string',
        ]);

        $result = $service->sync($request->branch_code);

        return response()->json($result, $result['status_code'] ?? 200);
    }
}