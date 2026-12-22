<?php

namespace App\Http\Controllers\Pcm;

use App\Exceptions\PcmException;
use App\Services\Pcm\AccessService;
use App\Services\Pcm\EntryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EntryController extends PcmController
{
    public function __construct(private EntryService $entries, private AccessService $access) {}

    private function lineRules(): array
    {
        return [
            'lines'                   => 'required|array|min:1|max:100',
            'lines.*.line_id'         => 'nullable|integer',
            'lines.*.expense_type_id' => 'required|integer',
            'lines.*.date_from'       => 'required|date',
            'lines.*.date_to'         => 'nullable|date',
            'lines.*.amount'          => 'required|numeric|min:0.01|max:9999999',
            'lines.*.remarks'         => 'nullable|string|max:500',
        ];
    }

    /** S3: My Entries (line level). */
    public function index(Request $request)
    {
        $u = $this->user($request);
        $rows = DB::table('PCM_EXPENSE_LINE as l')
            ->join('PCM_EXPENSE_HDR as h', 'h.HDR_ID', '=', 'l.HDR_ID')
            ->join('PCM_EXPENSE_TYPE as t', 't.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')
            ->leftJoin('PCM_APPROVAL_SETTING as a', 'a.LEVEL_NO', '=', 'l.CURRENT_LEVEL')
            ->where('l.STORE_ID', $u->STORE_ID)
            ->when($request->query('period'), fn ($q, $v) => $q->where('l.BILL_PERIOD', $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('l.LINE_STATUS', $v))
            ->when($request->query('expense_type_id'), fn ($q, $v) => $q->where('l.EXPENSE_TYPE_ID', $v))
            ->orderByDesc('l.LINE_ID')
            ->select('h.HDR_ID', 'h.SUBMISSION_NO', 'h.STATUS as HDR_STATUS', 'l.LINE_ID', 'l.LINE_REF', 't.TYPE_NAME', 'l.DATE_FROM', 'l.DATE_TO',
                'l.AMOUNT', 'l.CLAIM_AMOUNT', 'l.LINE_STATUS', 'a.LEVEL_NAME as PENDING_WITH', 'l.FIRST_ACTION_DONE', 'l.LIMIT_WARNING')
            ->paginate((int) $request->query('per_page', 50));

        return $this->ok($rows);
    }

    public function createDraft(Request $request)
    {
        $d = $request->validate($this->lineRules());
        $hdrId = $this->entries->createDraft($this->user($request), $d['lines']);

        return $this->ok($this->header($hdrId), 201);
    }

    public function show(Request $request, int $hdr)
    {
        $h = DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdr)->first() ?? throw PcmException::notFound();
        $this->access->assertOwnStore($this->user($request), (int) $h->STORE_ID);

        return $this->ok($this->header($hdr));
    }

    public function updateDraft(Request $request, int $hdr)
    {
        $d = $request->validate($this->lineRules());
        $this->entries->updateDraft($this->user($request), $hdr, $d['lines']);

        return $this->ok($this->header($hdr));
    }

    public function deleteDraft(Request $request, int $hdr)
    {
        $this->entries->deleteDraft($this->user($request), $hdr);

        return $this->ok(true);
    }

    /** Dry run: errors, warnings, same-day confirmations and balance check per line. */
    public function validateDraft(Request $request, int $hdr)
    {
        $d = $request->validate(['confirmed_line_ids' => 'array', 'confirmed_line_ids.*' => 'integer']);

        return $this->ok($this->entries->validate($this->user($request), $hdr, array_map('intval', $d['confirmed_line_ids'] ?? [])));
    }

    public function submit(Request $request, int $hdr)
    {
        $d = $request->validate(['confirmed_line_ids' => 'array', 'confirmed_line_ids.*' => 'integer']);

        return $this->ok($this->entries->submit($this->user($request), $hdr, array_map('intval', $d['confirmed_line_ids'] ?? [])));
    }

    /** S4 / S8: line detail with attachments and approval timeline. */
    public function showLine(Request $request, int $id)
    {
        $line = $this->access->line($id);
        $this->access->assertCanView($this->user($request), (int) $line->STORE_ID);

        return $this->ok([
            'line' => DB::table('PCM_EXPENSE_LINE as l')
                ->join('PCM_EXPENSE_TYPE as t', 't.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')
                ->join('branches as s', 's.id', '=', 'l.STORE_ID')
                ->where('l.LINE_ID', $id)->select('l.*', 't.TYPE_NAME', 's.branch_code as STORE_CODE', 's.branch_name as STORE_NAME')->first(),
            'attachments' => DB::table('PCM_ATTACHMENT')->where('LINE_ID', $id)->where('IS_DELETED', 0)
                ->get(['ATTACHMENT_ID', 'FILE_NAME', 'MIME_TYPE', 'FILE_SIZE_KB', 'CONTEXT', 'UPLOADED_AT']),
            'timeline' => DB::table('PCM_APPROVAL_LOG as g')
                ->leftJoin('users as u', 'u.id', '=', 'g.ACTION_BY')
                ->leftJoin('PCM_APPROVAL_SETTING as a', 'a.LEVEL_NO', '=', 'g.LEVEL_NO')
                ->where('g.LINE_ID', $id)->orderBy('g.ACTION_AT')->orderBy('g.LOG_ID')
                ->get(['g.ACTION', 'g.LEVEL_NO', 'a.LEVEL_NAME', 'u.name as USER_NAME', 'g.AMOUNT_BEFORE', 'g.AMOUNT_AFTER', 'g.REASON', 'g.ACTION_AT']),
            'recoverables' => DB::table('PCM_RECOVERABLE')->where('LINE_ID', $id)
                ->get(['RECOVERABLE_ID', 'AMOUNT', 'SOURCE', 'REASON', 'STATUS', 'CREATED_AT']),
        ]);
    }

    public function editLine(Request $request, int $id)
    {
        $d = $request->validate([
            'expense_type_id' => 'required|integer', 'date_from' => 'required|date', 'date_to' => 'nullable|date',
            'amount' => 'required|numeric|min:0.01', 'remarks' => 'nullable|string|max:500',
        ]);

        return $this->ok($this->entries->editLine($this->user($request), $id, $d));
    }

    public function withdrawLine(Request $request, int $id)
    {
        $this->entries->withdrawLine($this->user($request), $id);

        return $this->ok(true);
    }

    /** Reply to a query; attach new files first via POST lines/{id}/attachments with context=QUERY_REPLY. */
    public function resubmit(Request $request, int $id)
    {
        $d = $request->validate(['reply' => 'required|string|max:500']);
        $this->entries->resubmit($this->user($request), $id, $d['reply']);

        return $this->ok(true);
    }

    private function header(int $hdrId): array
    {
        return [
            'header' => DB::table('PCM_EXPENSE_HDR')->where('HDR_ID', $hdrId)->first(),
            'lines'  => DB::table('PCM_EXPENSE_LINE as l')->join('PCM_EXPENSE_TYPE as t', 't.EXPENSE_TYPE_ID', '=', 'l.EXPENSE_TYPE_ID')
                ->where('l.HDR_ID', $hdrId)->orderBy('l.LINE_NO')
                ->select('l.*', 't.TYPE_NAME', 't.ATTACHMENT_MANDATORY',
                    DB::raw('(SELECT COUNT(*) FROM PCM_ATTACHMENT a WHERE a.LINE_ID = l.LINE_ID AND a.IS_DELETED = 0) AS ATTACHMENTS'))
                ->get(),
        ];
    }
}