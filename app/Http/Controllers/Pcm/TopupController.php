<?php

namespace App\Http\Controllers\Pcm;

use App\Services\Pcm\TopupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TopupController extends PcmController
{
    /** S6 */
    public function index(Request $request)
    {
        return $this->ok(DB::table('PCM_TOPUP_REQUEST')->where('STORE_ID', $this->user($request)->STORE_ID)
            ->orderByDesc('TOPUP_ID')->limit(50)->get());
    }

    public function store(Request $request, TopupService $topups)
    {
        $d = $request->validate(['amount' => 'required|numeric|min:1|max:9999999', 'remarks' => 'nullable|string|max:500']);

        return $this->ok(['request_no' => $topups->request($this->user($request), (float) $d['amount'], $d['remarks'] ?? null)], 201);
    }
}
