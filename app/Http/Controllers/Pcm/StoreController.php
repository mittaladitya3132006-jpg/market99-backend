<?php

namespace App\Http\Controllers\Pcm;

use App\Services\Pcm\BalanceService;
use App\Services\Pcm\LimitService;
use App\Services\Pcm\PeriodService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreController extends PcmController
{
    /** S1: the four balance cards. */
    public function dashboard(Request $request, BalanceService $balance, PeriodService $periods)
    {
        $u = $this->user($request);

        return $this->ok([
            'store'           => DB::table('branches')->where('id', $u->STORE_ID)->first(['branch_code as STORE_CODE', 'branch_name as STORE_NAME']),
            'balance'         => $balance->forStore((int) $u->STORE_ID),
            'allowed_periods' => $periods->allowedEntryPeriods(),
            'open_queries'    => DB::table('PCM_EXPENSE_LINE')->where('STORE_ID', $u->STORE_ID)->where('LINE_STATUS', 'QUERY')->count(),
            'pending_topup'   => DB::table('PCM_TOPUP_REQUEST')->where('STORE_ID', $u->STORE_ID)->where('STATUS', 'REQUESTED')
                                    ->first(['REQUEST_NO', 'REQUESTED_AMOUNT', 'CREATED_AT']),
        ]);
    }

    public function expenseTypes()
    {
        return $this->ok(DB::table('PCM_EXPENSE_TYPE')->where('IS_ACTIVE', 1)->orderBy('TYPE_NAME')
            ->get(['EXPENSE_TYPE_ID', 'TYPE_CODE', 'TYPE_NAME', 'ATTACHMENT_MANDATORY']));
    }

    /** Live hint on S2: limit left for a type on selected dates. */
    public function limitHint(Request $request, LimitService $limits)
    {
        $d = $request->validate(['expense_type_id' => 'required|integer', 'date_from' => 'required|date', 'date_to' => 'nullable|date|after_or_equal:date_from']);

        return $this->ok($limits->hint((int) $this->user($request)->STORE_ID, (int) $d['expense_type_id'], $d['date_from'], $d['date_to'] ?? $d['date_from']));
    }
}