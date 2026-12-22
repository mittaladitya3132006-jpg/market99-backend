<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RegOfferSyncService;
use Illuminate\Http\Request;

class RegOfferSyncController extends Controller
{
    public function sync(Request $request, RegOfferSyncService $regOfferSyncService)
    {
        $request->validate([
            'itm_code' => 'nullable|string',
        ]);

        $result = $regOfferSyncService->sync($request->itm_code);

        return response()->json($result, $result['status_code'] ?? 200);
    }
}