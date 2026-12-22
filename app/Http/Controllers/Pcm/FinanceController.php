<?php

namespace App\Http\Controllers\Pcm;

use App\Exceptions\PcmException;
use App\Services\Pcm\ApprovalService;
use App\Services\Pcm\BalanceService;
use App\Services\Pcm\LineStatus;
use App\Services\Pcm\NumberService;
use App\Services\Pcm\TopupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FinanceController extends PcmController
{
    /** S9 */
    public function topups(Request $request)
    {
        return $this->ok(DB::table('PCM_TOPUP_REQUEST as t')->join('branches as s', 's.id', '=', 't.STORE_ID')
            ->when($request->query('status', 'REQUESTED'), fn ($q, $v) => $q->where('t.STATUS', $v))
            ->orderBy('t.CREATED_AT')->select('t.*', 's.branch_code as STORE_CODE', 's.branch_name as STORE_NAME')->get());
    }

    public function actTopup(Request $request, int $id, TopupService $topups)
    {
        $d = $request->validate([
            'decision' => 'required|in:APPROVE,REJECT',
            'issued_amount' => 'required_if:decision,APPROVE|nullable|numeric|min:1',
            'remarks' => 'required_if:decision,REJECT|nullable|string|max:500',
        ]);
        $topups->decide($this->user($request), $id, $d['decision'], isset($d['issued_amount']) ? (float) $d['issued_amount'] : null, $d['remarks'] ?? null);

        return $this->ok(true);
    }

    /** S10: lines on their way to / in Fusion. */
    public function fusionMonitor(Request $request)
    {
        $status = $request->query('status');

        return $this->ok(DB::table('PCM_EXPENSE_LINE as l')
            ->join('branches as s', 's.id', '=', 'l.STORE_ID')
            ->join('PCM_EXPENSE_TYPE as t', 't.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')
            ->whereIn('l.LINE_STATUS', $status ? [$status] : [LineStatus::APPROVED, LineStatus::SENT_TO_FUSION, LineStatus::FUSION_REJECTED])
            ->orderBy('l.UPDATED_AT')
            ->select('l.LINE_ID', 'l.LINE_REF', 's.branch_code as STORE_CODE', 's.branch_name as STORE_NAME', 't.TYPE_NAME', 'l.CLAIM_AMOUNT', 'l.LINE_STATUS',
                'l.FUSION_SENT_AT', 'l.FUSION_DOC_NO', 'l.FUSION_MESSAGE')
            ->limit(500)->get());
    }

    /** Re-queue a Fusion-rejected line after Finance has fixed the cause (e.g. mapping). */
    public function resend(Request $request, int $id)
    {
        $n = DB::table('PCM_EXPENSE_LINE')->where('LINE_ID', $id)->where('LINE_STATUS', LineStatus::FUSION_REJECTED)
            ->update(['LINE_STATUS' => LineStatus::APPROVED, 'FUSION_MESSAGE' => null, 'UPDATED_AT' => now()]);
        if (! $n) {
            throw new PcmException('NOT_FUSION_REJECTED', 'Only Fusion-rejected lines can be re-sent');
        }

        return $this->ok(true);
    }

    /** S11 */
    public function monthEndPending(ApprovalService $approvals)
    {
        return $this->ok($approvals->monthEndPending());
    }

    public function monthEndDecide(Request $request, int $id, ApprovalService $approvals)
    {
        $d = $request->validate(['decision' => 'required|in:ACCEPT,REJECT', 'reason' => 'required_if:decision,REJECT|nullable|string|max:500']);

        return $this->ok($approvals->monthEndDecide($this->user($request), $id, $d['decision'], (string) ($d['reason'] ?? '')));
    }

    public function closePeriod(Request $request, string $period, ApprovalService $approvals)
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw new PcmException('PERIOD', 'Period must be YYYY-MM');
        }
        $approvals->closePeriod($this->user($request), $period);

        return $this->ok(true);
    }

    public function balances(BalanceService $balance)
    {
        // Chalu stores: active, band nahi (cls_date 1970 = blank), aur Fin_Act_Code (cost center) bhara hua.
        return $this->ok(DB::table('branches')
            ->where('is_active', 1)
            ->where(fn ($q) => $q->whereNull('cls_date')->orWhere('cls_date', '<=', '1970-01-01')->orWhere('cls_date', '>', now()->toDateString()))
            ->whereRaw("NULLIF(LTRIM(RTRIM(CAST(Fin_Act_Code AS NVARCHAR(50)))), '') IS NOT NULL")
            ->whereRaw("LTRIM(RTRIM(CAST(Fin_Act_Code AS NVARCHAR(50)))) <> '0'")
            ->orderBy('branch_code')
            ->get(['id as STORE_ID', 'branch_code as STORE_CODE', 'branch_name as STORE_NAME'])
            ->map(fn ($s) => (array) $s + $balance->forStore((int) $s->STORE_ID)));
    }

    /** S12: LP team deposited the remaining cash with the cash sale. */
    public function storeClosure(Request $request, NumberService $numbers, BalanceService $balance)
    {
        $d = $request->validate([
            'store_id' => 'required|integer|exists:branches,id', 'amount' => 'required|numeric|min:0',
            'deposit_ref' => 'required|string|max:100', 'deposit_date' => 'required|date|before_or_equal:today',
        ]);
        $open = DB::table('PCM_EXPENSE_LINE')->where('STORE_ID', $d['store_id'])->whereIn('LINE_STATUS', LineStatus::UNDER_APPROVAL)->count()
              + DB::table('PCM_RECOVERABLE')->where('STORE_ID', $d['store_id'])->where('STATUS', 'OPEN')->count();
        if ($open) {
            throw new PcmException('STORE_OPEN_ITEMS', "Store has {$open} open line(s)/recoverable(s); clear them before closure");
        }
        $no = $numbers->balanceReturn();
        DB::table('PCM_BALANCE_RETURN')->insert([
            'RETURN_NO' => $no, 'STORE_ID' => $d['store_id'], 'AMOUNT' => round((float) $d['amount'], 2),
            'DEPOSIT_REF' => $d['deposit_ref'], 'DEPOSIT_DATE' => $d['deposit_date'],
            'STATUS' => (float) $d['amount'] > 0 ? 'APPROVED' : 'POSTED', 'CREATED_BY' => $this->user($request)->USER_ID,
        ]);

        return $this->ok(['return_no' => $no, 'current_balance' => $balance->forStore((int) $d['store_id'])], 201);
    }
}