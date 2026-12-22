<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesStoreOrg;
use App\Services\Oracle\StoreReceiptStepService;
use App\Services\Oracle\StoreStepException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Physical stock verification (scanning) — sirf RECEIVED shipments par
 *
 *   GET    /store-receipt/verification/shipments?org=HYDFSM      received shipments jinka scan baaki hai
 *   GET    /store-receipt/verification/{id}                       header + lines + boxes + recent scans
 *   POST   /store-receipt/verification/{id}/box   {box_number}    box select (is shipment ka hona chahiye)
 *   POST   /store-receipt/verification/{id}/scan  {box_number, code, qty?}   usi box ki line me +qty
 *   DELETE /store-receipt/verification/{id}/scans/{scanId}        galat scan undo
 *   POST   /store-receipt/verification/{id}/inspect {lines:[{line_id, accepted_qty, rejected_qty, reject_reason}]}
 *          → Oracle ACCEPT (accepted) + REJECT (rejected), parent = RECEIVE txn. Status RECEIVED → INSPECTED
 *
 * Scan counts: store_receipt_lines.scanned_qty, har scan ki row: store_receipt_scans
 */
class StoreVerificationController extends Controller
{
    use ResolvesStoreOrg;

    private const EPS = 0.0001;

    public function __construct(private StoreReceiptStepService $steps) {}

    /* ================================================================== */

    public function shipments(Request $request): JsonResponse
    {
        $org = $this->resolveOrg($request);

        $rows = $this->db()->table('store_receipts as r')
            ->join('store_receipt_lines as l', 'l.store_receipt_id', '=', 'r.id')
            ->where('r.organization_code', $org)
            ->where(fn ($q) => $q->where('r.status', 'RECEIVED')
                ->orWhere(fn ($q) => $q->where('r.status', 'FAILED')->where('r.failed_step', 'INSPECT')))
            ->where('l.received_qty', '>', 0)
            ->groupBy('r.id', 'r.shipment_number', 'r.receipt_number', 'r.from_organization_code', 'r.received_at', 'r.status')
            ->orderByDesc('r.received_at')
            ->get([
                'r.id', 'r.shipment_number', 'r.receipt_number', 'r.from_organization_code', 'r.received_at', 'r.status',
                DB::raw('COUNT(l.id) as line_count'),
                DB::raw('COUNT(DISTINCT l.box_number) as box_count'),
                DB::raw('SUM(l.received_qty) as received_qty'),
                DB::raw('SUM(l.scanned_qty) as scanned_qty'),
            ]);

        return response()->json(['shipments' => $rows]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->receipt($request, $id, true, true);   // view: koi bhi status (inspection ke baad bhi page khule)
        return response()->json($this->payload($id));
    }

    /** Box select: box isi shipment ka hona chahiye; uski lines return */
    public function box(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['box_number' => ['required', 'string', 'max:60']]);
        $this->receipt($request, $id);

        $box   = trim($data['box_number']);
        $lines = $this->boxLines($id, $box);
        abort_if($lines->isEmpty(), 422, "Box {$box} does not belong to this shipment");

        return response()->json(['box_number' => $lines->first()->box_number] + $this->payload($id));
    }

    /** Item scan: sirf selected box ki lines me count hota hai */
    public function scan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'box_number' => ['required', 'string', 'max:60'],
            'code'       => ['required', 'string', 'max:100'],
            'qty'        => ['nullable', 'numeric', 'gt:0', 'max:100000'],
        ]);
        $this->receipt($request, $id);

        $box  = trim($data['box_number']);
        $code = trim($data['code']);
        $item = $this->resolveItem($code);
        $qty  = round((float) ($data['qty'] ?? 1), 4);
        $user = $this->userLabel($request);

        return $this->db()->transaction(function () use ($id, $box, $code, $item, $qty, $user) {
            // Ek shipment ke scans serialize — do log ek saath scan karein to bhi count sahi
            $this->db()->table('store_receipts')->where('id', $id)->lockForUpdate()->first();

            $boxLines = $this->boxLines($id, $box);
            abort_if($boxLines->isEmpty(), 422, "Box {$box} does not belong to this shipment");

            $cands = $boxLines->filter(fn ($l) => strcasecmp($l->item_number, $item) === 0);
            if ($cands->isEmpty()) {
                // Item shipment me hai par kisi aur box me?
                $elsewhere = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)
                    ->where('item_number', $item)->pluck('box_number')->filter()->unique()->implode(', ');
                abort(422, $elsewhere
                    ? "Item {$item} is not packed in box {$box} (it is in: {$elsewhere})"
                    : "Item {$item} is not in this shipment");
            }

            $room = round($cands->sum(fn ($l) => $l->received_qty - $l->scanned_qty), 4);
            if ($qty > $room + self::EPS) {
                $exp = round($cands->sum('received_qty'), 4);
                $scn = round($cands->sum('scanned_qty'), 4);
                abort(422, "Excess: {$item} in box {$box} — expected {$exp}, already scanned {$scn}");
            }

            // Same item ki box me ek se zyada lines ho to line order me bharo
            $need = $qty;
            foreach ($cands as $l) {
                if ($need <= self::EPS) break;
                $take = round(min($need, $l->received_qty - $l->scanned_qty), 4);
                if ($take <= self::EPS) continue;

                $this->db()->table('store_receipt_lines')->where('id', $l->id)->update([
                    'scanned_qty' => DB::raw('scanned_qty + ' . number_format($take, 4, '.', '')),
                    'updated_at'  => now(),
                ]);
                $this->db()->table('store_receipt_scans')->insert([
                    'store_receipt_id'      => $id,
                    'store_receipt_line_id' => $l->id,
                    'scan_type'             => 'ITEM',
                    'scanned_code'          => mb_substr($code, 0, 100),
                    'box_number'            => $l->box_number,
                    'qty'                   => $take,
                    'scanned_by'            => $user,
                ]);
                $need = round($need - $take, 4);
            }

            return response()->json(['item_number' => $item, 'qty' => $qty, 'box_number' => $box] + $this->payload($id));
        });
    }

    public function undo(Request $request, int $id, int $scanId): JsonResponse
    {
        $this->receipt($request, $id);
        $user = $this->userLabel($request);

        return $this->db()->transaction(function () use ($id, $scanId, $user) {
            $s = $this->db()->table('store_receipt_scans')->where('store_receipt_id', $id)->where('id', $scanId)->lockForUpdate()->first();
            abort_unless($s, 404, 'Scan not found');
            abort_if($s->is_void, 409, 'This scan was already undone');

            $l = $this->db()->table('store_receipt_lines')->where('id', $s->store_receipt_line_id)->lockForUpdate()->first();
            $this->db()->table('store_receipt_lines')->where('id', $l->id)
                ->update(['scanned_qty' => max(0, round($l->scanned_qty - $s->qty, 4)), 'updated_at' => now()]);
            $this->db()->table('store_receipt_scans')->where('id', $scanId)
                ->update(['is_void' => 1, 'voided_by' => $user, 'voided_at' => now()]);

            return response()->json($this->payload($id));
        });
    }

    /* ================================================================== */
    /*  Inspection: ACCEPT + REJECT                                        */
    /* ================================================================== */

    public function inspect(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'lines'                 => ['required', 'array', 'min:1'],
            'lines.*.line_id'       => ['required', 'integer', 'distinct'],
            'lines.*.accepted_qty'  => ['required', 'numeric', 'min:0'],
            'lines.*.rejected_qty'  => ['required', 'numeric', 'min:0'],
            'lines.*.reject_reason' => ['nullable', 'string', 'max:240'],
        ]);
        $this->receipt($request, $id, true);

        try {
            $res = $this->steps->inspect($id, collect($data['lines'])->keyBy('line_id')->all(), $this->userLabel($request));
            return response()->json($this->payload($id) + $res);
        } catch (StoreStepException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors] + $this->payload($id), $e->httpStatus);
        }
    }

    /* ================================================================== */

    /** Receipt check: org lock + status. Scanning sirf RECEIVED par; view + inspection retry FAILED(INSPECT) par bhi */
    private function receipt(Request $request, int $id, bool $allowFailedInspect = false, bool $anyStatus = false): object
    {
        $r = $this->db()->table('store_receipts')->where('id', $id)->first();
        abort_unless($r, 404, 'Shipment not found');
        abort_if(($locked = $this->lockedOrg($request)) && $r->organization_code !== $locked, 403, 'This shipment belongs to another branch');
        if ($anyStatus) return $r;

        $ok = $r->status === 'RECEIVED' || ($allowFailedInspect && $r->status === 'FAILED' && $r->failed_step === 'INSPECT');
        abort_unless($ok, 409, "Shipment status is {$r->status} — this action is only for received shipments");
        return $r;
    }

    private function boxLines(int $id, string $box)
    {
        return $this->db()->table('store_receipt_lines')
            ->where('store_receipt_id', $id)
            ->where('received_qty', '>', 0)
            ->whereRaw('UPPER(box_number) = ?', [strtoupper($box)])
            ->orderBy('shipment_line_number')
            ->get();
    }

    /** Barcode → item number (config lookup table ho to), warna scanned code hi item number */
    private function resolveItem(string $code): string
    {
        $cfg = config('wms.item_barcode');
        if (!empty($cfg['table'])) {
            $item = DB::connection($cfg['connection'] ?? null)->table($cfg['table'])
                ->where($cfg['barcode_column'], $code)->value($cfg['item_column']);
            if ($item) return (string) $item;
        }
        return strtoupper($code);
    }

    private function payload(int $id): array
    {
        $r = $this->db()->table('store_receipts')->where('id', $id)
            ->first(['id', 'shipment_number', 'receipt_number', 'organization_code', 'from_organization_code', 'status', 'failed_step',
                     'error_message', 'received_at', 'inspected_at', 'subinventory', 'locator']);

        $lines = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->where('received_qty', '>', 0)
            ->orderBy('box_number')->orderBy('shipment_line_number')
            ->get(['id', 'shipment_line_number', 'box_number', 'item_number', 'item_description', 'transfer_order_number',
                   'received_qty', 'scanned_qty', 'uom_code', 'shipped_lot', 'routing_header_id',
                   'accepted_qty', 'rejected_qty', 'reject_reason', 'accept_iface_id', 'reject_iface_id', 'status', 'error_message']);

        $boxes = $lines->groupBy(fn ($l) => $l->box_number ?? '—')->map(fn ($g, $box) => [
            'box_number'   => $box === '—' ? null : $box,
            'lines'        => $g->count(),
            'received_qty' => round($g->sum('received_qty'), 4),
            'scanned_qty'  => round($g->sum('scanned_qty'), 4),
            'complete'     => $g->every(fn ($l) => $l->scanned_qty >= $l->received_qty - self::EPS),
        ])->values();

        $scans = $this->db()->table('store_receipt_scans as s')
            ->join('store_receipt_lines as l', 'l.id', '=', 's.store_receipt_line_id')
            ->where('s.store_receipt_id', $id)->where('s.is_void', 0)
            ->orderByDesc('s.id')->limit(30)
            ->get(['s.id', 's.box_number', 's.qty', 's.scanned_by', 's.created_at', 'l.item_number']);

        return [
            'receipt' => $r,
            'lines'   => $lines,
            'boxes'   => $boxes,
            'scans'   => $scans,
            'totals'  => [
                'received_qty' => round($lines->sum('received_qty'), 4),
                'scanned_qty'  => round($lines->sum('scanned_qty'), 4),
                'boxes_total'  => $boxes->whereNotNull('box_number')->count(),
                'boxes_done'   => $boxes->whereNotNull('box_number')->where('complete', true)->count(),
            ],
        ];
    }
}