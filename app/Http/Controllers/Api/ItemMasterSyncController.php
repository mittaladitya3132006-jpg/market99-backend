<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ItemMasterSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

class ItemMasterSyncController extends Controller
{
    public function sync(Request $request)
    {
        $request->validate([
            'item_code' => 'nullable|string',
        ]);

        $itemCode = $request->item_code;

        // Response pehle bhejo, command baad mein chalegi
        app()->terminating(function () use ($itemCode) {
            $args = $itemCode ? ['item_code' => $itemCode] : [];
            Artisan::call('sync:item-master', $args);
        });

        return response()->json([
            'success' => true,
            'message' => 'Item master sync started in background...',
        ]);
    }
}