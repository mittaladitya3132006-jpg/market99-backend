<?php

namespace App\Http\Controllers\Pcm;

use App\Services\Pcm\ApprovalService;
use Illuminate\Http\Request;

class ApprovalController extends PcmController
{
    public function __construct(private ApprovalService $approvals) {}

    /** S7 */
    public function inbox(Request $request)
    {
        return $this->ok($this->approvals->inbox($this->user($request), $request->only('store_id', 'expense_type_id', 'period')));
    }

    /** S8: action = APPROVE | PARTIAL | QUERY | REJECT */
    public function act(Request $request, int $id)
    {
        $d = $request->validate([
            'action' => 'required|in:APPROVE,PARTIAL,QUERY,REJECT',
            'amount' => 'required_if:action,PARTIAL|nullable|numeric|min:0.01',
            'reason' => 'required_unless:action,APPROVE|nullable|string|max:500',
        ]);

        return $this->ok($this->approvals->act($this->user($request), $id, $d['action'], isset($d['amount']) ? (float) $d['amount'] : null, $d['reason'] ?? null));
    }

    public function bulkApprove(Request $request)
    {
        $d = $request->validate(['line_ids' => 'required|array|min:1|max:200', 'line_ids.*' => 'integer']);

        return $this->ok($this->approvals->bulkApprove($this->user($request), $d['line_ids']));
    }
}
