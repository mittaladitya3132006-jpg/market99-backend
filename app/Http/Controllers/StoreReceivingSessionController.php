<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesStoreOrg;
use App\Jobs\ProcessStoreReceiptStep;
use App\Services\Oracle\StoreIncomingShipmentService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Store receiving session
 *   DRAFT (scan + reject marking) → [Check In] → RECEIVING → INSPECTING → DELIVERING → COMPLETED
 *   Check In runs all three Oracle steps back to back in one background job.
 *   Any step can end in FAILED (retry resumes) or NEEDS_REVIEW (manual check, no auto retry).
 */
class StoreReceivingSessionController extends Controller
{
    use ResolvesStoreOrg;

    private const STANDARD   = 1;
    private const INSPECTION = 2;
    private const DIRECT     = 3;

    private const OPEN    = ['DRAFT', 'RECEIVING', 'RECEIVED', 'INSPECTING', 'INSPECTED', 'DELIVERING', 'FAILED', 'NEEDS_REVIEW'];
    private const RUNNING = ['RECEIVING', 'RECEIVED', 'INSPECTING', 'INSPECTED', 'DELIVERING'];
    private const EPS     = 0.0001;
    private const STALL_MINUTES = 5;   // running status with no update for this long = worker probably died

    public function __construct(private StoreIncomingShipmentService $shipments) {}

    /* ================================================================== */
    /*  Start / resume                                                     */
    /* ================================================================== */

    /** POST /sessions  { org, shipment_number } — returns the open session if one already exists */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shipment_number' => ['required', 'regex:/^[A-Za-z0-9\-_]{1,30}$/'],
        ]);
        $org = $this->resolveOrg($request);

        if ($existing = $this->openSessionId($org, $data['shipment_number'])) {
            return response()->json($this->payload($existing) + ['resumed' => true]);
        }

        $employeeId = $request->user()?->oracle_employee_id ?: config('oracle.receiving_employee_id');
        abort_unless($employeeId, 422, 'Oracle EmployeeId is not configured (user.oracle_employee_id / oracle.receiving_employee_id)');

        $detail = StoreReceiptController::oracle(fn () => $this->shipments->shipmentDetail($org, $data['shipment_number']));
        if ($detail->status() !== 200) return $detail;
        $detail = $detail->getData(true);

        $lines = $detail['lines'] ?? [];
        abort_if(!$lines, 404, "Shipment {$data['shipment_number']} has no open lines for {$org}");

        $serial = collect($lines)->where('serial_controlled', true)->pluck('item_number')->unique();
        abort_if($serial->isNotEmpty(), 422, 'Serial-controlled items are not supported yet: ' . $serial->implode(', '));

        $first = $lines[0];

        try {
            $id = $this->db()->transaction(function () use ($org, $data, $lines, $first, $employeeId, $request) {
                $id = $this->db()->table('store_receipts')->insertGetId([
                    'organization_code'      => $org,
                    'organization_id'        => $first['organization_id'],
                    'from_organization_code' => $first['from_organization_code'],
                    'from_organization_id'   => $first['from_organization_id'],
                    'shipment_number'        => $data['shipment_number'],
                    'shipment_header_id'     => $first['shipment_header_id'],
                    'employee_id'            => $employeeId,
                    'status'                 => 'DRAFT',
                    'total_lines'            => count($lines),
                    'total_qty'              => array_sum(array_column($lines, 'qty')),
                    'created_by'             => $this->userLabel($request),
                ]);

                foreach ($lines as $ol) {
                    $this->db()->table('store_receipt_lines')->insert([
                        'store_receipt_id'           => $id,
                        'shipment_line_number'       => $ol['shipment_line_number'],
                        'shipment_line_id'           => $ol['shipment_line_id'],
                        'outbound_shipment_line'     => $ol['outbound_shipment_line'],
                        'transfer_order_number'      => $ol['transfer_order'],
                        'transfer_order_line_number' => $ol['transfer_order_line'],
                        'transfer_order_header_id'   => $ol['transfer_order_header_id'],
                        'transfer_order_line_id'     => $ol['transfer_order_line_id'],
                        'item_number'                => $ol['item_number'],
                        'item_description'           => mb_substr((string) $ol['item_description'], 0, 240),
                        'uom_code'                   => $ol['uom'],
                        'expected_qty'               => $ol['qty'],
                        'scanned_qty'                => 0,
                        'received_qty'               => null,
                        'box_number'                 => $ol['box_number'],
                        'box_source'                 => $ol['box_source'],
                        'routing_header_id'          => $ol['routing_header_id'],
                        'receipt_source_code'        => $ol['receipt_source_code'],
                        'source_document_code'       => $ol['source_document_code'],
                        'lot_controlled'             => $ol['lot_controlled'],
                        'shipped_lot'                => $ol['shipped_lots'][0] ?? null,
                        'status'                     => 'PENDING',
                    ]);
                }

                return $id;
            });
        } catch (QueryException $e) {
            // Race: someone opened the same shipment at the same moment → return theirs
            if (in_array($e->errorInfo[1] ?? null, [2601, 2627], true)
                && ($existing = $this->openSessionId($org, $data['shipment_number']))) {
                return response()->json($this->payload($existing) + ['resumed' => true]);
            }
            throw $e;
        }

        return response()->json($this->payload($id) + ['resumed' => false, 'warnings' => $detail['warnings'] ?? []], 201);
    }

    /**
     * POST /store-receipt/receive  { org, shipment_number, subinventory? }
     * "Start Receiving" on the shipment row: opens (or reuses) the session and receives the full shipped qty.
     * Only RECEIVE runs; Inspection / Deliver happen after physical verification.
     * subinventory is only needed if some line has Direct routing (Oracle delivers those on RECEIVE).
     */
    public function receiveShipment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shipment_number' => ['required', 'regex:/^[A-Za-z0-9\-_]{1,30}$/'],
            'subinventory'    => ['nullable', 'string', 'max:10'],
        ]);

        // Create or resume the session (same rules as POST /sessions)
        $res = $this->store($request);
        if (!in_array($res->status(), [200, 201], true)) return $res;
        $id = (int) $res->getData(true)['session']['id'];
        $r  = $this->session($request, $id);

        // Already received / running / failed → just show where it is
        if ($r->status !== 'DRAFT') {
            return response()->json($this->payload($id) + ['resumed' => true]);
        }

        $lines  = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->get();
        $subinv = $data['subinventory'] ?? config('wms.default_subinventory');

        $errors = [];
        foreach ($lines as $l) {
            if ($l->lot_controlled && !$l->shipped_lot) {
                $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): shipped lot number not found";
            }
        }
        if (!$subinv && $lines->contains(fn ($l) => (int) $l->routing_header_id === self::DIRECT)) {
            $errors[] = 'This shipment has Direct-routing lines — a subinventory is required';
        }
        if ($errors) return response()->json(['message' => 'Receiving cannot start', 'errors' => $errors], 422);

        // Live Oracle re-check (a resumed draft could be old)
        $detail = StoreReceiptController::oracle(fn () => $this->shipments->shipmentDetail($r->organization_code, $r->shipment_number));
        if ($detail->status() !== 200) return $detail;
        $live = collect($detail->getData(true)['lines'] ?? [])->keyBy('shipment_line_id');

        $conflicts = [];
        foreach ($lines as $l) {
            $avail = (float) ($live[$l->shipment_line_id]['qty'] ?? 0);
            if ($l->expected_qty > $avail + self::EPS) {
                $conflicts[] = "Line {$l->shipment_line_number} ({$l->item_number}): expected {$l->expected_qty}, but Oracle now has only {$avail} open";
            }
        }
        if ($conflicts) return response()->json(['message' => 'Quantity in Oracle has changed — refresh the list and start again', 'errors' => $conflicts], 409);

        $user = $this->userLabel($request);

        $this->db()->transaction(function () use ($id, $lines, $subinv, $user) {
            $updated = $this->db()->table('store_receipts')->where('id', $id)->where('status', 'DRAFT')->update([
                'status'        => 'RECEIVING',
                'current_step'  => ProcessStoreReceiptStep::RECEIVE,
                'subinventory'  => $subinv,
                'received_by'   => $user,
                'total_lines'   => $lines->count(),
                'total_qty'     => round($lines->sum('expected_qty'), 4),
                'error_message' => null,
                'updated_at'    => now(),
            ]);
            abort_unless($updated, 409, 'Receiving was already started');

            $this->db()->table('store_receipt_line_lots')->whereIn('store_receipt_line_id', $lines->pluck('id'))->delete();

            foreach ($lines as $l) {
                $qty = round((float) $l->expected_qty, 4);
                $this->db()->table('store_receipt_lines')->where('id', $l->id)->update([
                    'received_qty' => $qty,
                    'accepted_qty' => null,       // set later by physical verification / inspection
                    'rejected_qty' => null,
                    'status'       => 'PENDING',
                    'updated_at'   => now(),
                ]);

                if ($l->lot_controlled) {
                    $this->db()->table('store_receipt_line_lots')->insert([
                        'store_receipt_line_id' => $l->id,
                        'lot_number'            => $l->shipped_lot,
                        'qty'                   => $qty,
                    ]);
                }
            }
        });

        ProcessStoreReceiptStep::dispatch($id, ProcessStoreReceiptStep::RECEIVE);

        return response()->json($this->payload($id) + ['resumed' => false], 202);
    }

    /** GET /sessions/{id} — UI polls this while Check In is running */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->session($request, $id);
        return response()->json($this->payload($id));
    }

    /* ================================================================== */
    /*  Physical scan (DRAFT only)                                         */
    /* ================================================================== */

    /**
     * POST /sessions/{id}/scan
     *   { mode: "ITEM", code: "<barcode or item>", box_number?: "BOX-01", qty?: 1 }
     *   { mode: "BOX",  code: "BOX-01", full?: true }    full = count the whole box at once (if allowed in config)
     */
    public function scan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'mode'       => ['nullable', 'in:ITEM,BOX'],
            'code'       => ['required', 'string', 'max:100'],
            'box_number' => ['nullable', 'string', 'max:60'],
            'qty'        => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'full'       => ['nullable', 'boolean'],
        ]);
        $this->session($request, $id, ['DRAFT']);

        $mode = $data['mode'] ?? 'ITEM';
        $code = trim($data['code']);
        $user = $this->userLabel($request);

        return $this->db()->transaction(function () use ($id, $mode, $code, $data, $user) {
            // Lock the session so parallel scanners on the same shipment never double count
            $this->db()->table('store_receipts')->where('id', $id)->lockForUpdate()->first();

            $lines = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)
                ->orderBy('shipment_line_number')->get();

            if ($mode === 'BOX') {
                $boxLines = $lines->filter(fn ($l) => strcasecmp((string) $l->box_number, $code) === 0);
                if ($boxLines->isEmpty()) {
                    return response()->json(['message' => "Box {$code} does not belong to this shipment"], 422);
                }

                $filled = [];
                if (!empty($data['full'])) {
                    abort_unless(config('wms.allow_full_box_scan'), 422, 'Full box scan is not allowed — scan the items');
                    foreach ($boxLines as $l) {
                        $room = round($l->expected_qty - $l->scanned_qty, 4);
                        if ($room > self::EPS) {
                            $this->addScan($id, $l, 'BOX', $code, $l->box_number, $room, $user);
                            $filled[] = $l->id;
                        }
                    }
                }

                return response()->json([
                    'box_number' => $boxLines->first()->box_number,
                    'box_lines'  => $boxLines->pluck('id')->values(),
                    'filled'     => $filled,
                    'message'    => $filled ? 'Box counted: ' . count($filled) . ' line(s) complete' : "Box {$code} selected — scan its items",
                ] + $this->payload($id));
            }

            // ITEM scan
            $item = $this->resolveItem($code);
            $box  = $data['box_number'] ?? null;
            $qty  = round((float) ($data['qty'] ?? 1), 4);

            $cands = $lines->filter(fn ($l) => strcasecmp($l->item_number, $item) === 0);
            if ($cands->isEmpty()) {
                return response()->json(['message' => "Item {$item} is not in this shipment"], 422);
            }
            if ($box) {
                $inBox = $cands->filter(fn ($l) => strcasecmp((string) $l->box_number, $box) === 0);
                if ($inBox->isEmpty()) {
                    $other = $cands->pluck('box_number')->filter()->unique()->implode(', ');
                    return response()->json(['message' => "Item {$item} is not in box {$box}" . ($other ? " (expected in: {$other})" : '')], 422);
                }
                $cands = $inBox;
            }

            $room = round($cands->sum(fn ($l) => $l->expected_qty - $l->scanned_qty), 4);
            if ($qty > $room + self::EPS) {
                $exp = round($cands->sum('expected_qty'), 4);
                $scn = round($cands->sum('scanned_qty'), 4);
                return response()->json([
                    'message' => "Excess scan: {$item} expected {$exp}, already scanned {$scn}" . ($box ? " (box {$box})" : ''),
                ], 422);
            }

            // Same item on several lines/boxes → fill in line order
            $need = $qty;
            $hit  = [];
            foreach ($cands as $l) {
                if ($need <= self::EPS) break;
                $take = round(min($need, $l->expected_qty - $l->scanned_qty), 4);
                if ($take <= self::EPS) continue;
                $this->addScan($id, $l, 'ITEM', $code, $box ?: $l->box_number, $take, $user);
                $need  = round($need - $take, 4);
                $hit[] = $l->id;
            }

            return response()->json(['scanned_lines' => $hit, 'item_number' => $item, 'qty' => $qty] + $this->payload($id));
        });
    }

    /** POST /sessions/{id}/lines/{lineId}/count  { qty } — manual count (when the scanner can't read) */
    public function setCount(Request $request, int $id, int $lineId): JsonResponse
    {
        $data = $request->validate(['qty' => ['required', 'numeric', 'min:0']]);
        $this->session($request, $id, ['DRAFT']);
        $user = $this->userLabel($request);

        return $this->db()->transaction(function () use ($id, $lineId, $data, $user) {
            $l = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->where('id', $lineId)->lockForUpdate()->first();
            abort_unless($l, 404, 'Line not found');

            $qty = round((float) $data['qty'], 4);
            abort_if($qty > $l->expected_qty + self::EPS, 422, "Maximum is {$l->expected_qty} {$l->uom_code}");

            $diff = round($qty - $l->scanned_qty, 4);
            if (abs($diff) > self::EPS) {
                $this->addScan($id, $l, 'MANUAL', null, $l->box_number, $diff, $user);
            }

            return response()->json($this->payload($id));
        });
    }

    /** DELETE /sessions/{id}/scans/{scanId} — undo a wrong scan */
    public function voidScan(Request $request, int $id, int $scanId): JsonResponse
    {
        $this->session($request, $id, ['DRAFT']);
        $user = $this->userLabel($request);

        return $this->db()->transaction(function () use ($id, $scanId, $user) {
            $s = $this->db()->table('store_receipt_scans')->where('store_receipt_id', $id)->where('id', $scanId)->lockForUpdate()->first();
            abort_unless($s, 404, 'Scan not found');
            abort_if($s->is_void, 409, 'This scan was already undone');

            $l      = $this->db()->table('store_receipt_lines')->where('id', $s->store_receipt_line_id)->lockForUpdate()->first();
            $newQty = round($l->scanned_qty - $s->qty, 4);
            abort_if($newQty < -self::EPS || $newQty > $l->expected_qty + self::EPS, 409, 'Undoing this scan would make the count invalid — use manual count instead');

            $this->db()->table('store_receipt_lines')->where('id', $l->id)->update(['scanned_qty' => max(0, $newQty), 'updated_at' => now()]);
            $this->db()->table('store_receipt_scans')->where('id', $scanId)->update(['is_void' => 1, 'voided_by' => $user, 'voided_at' => now()]);

            return response()->json($this->payload($id));
        });
    }

    /**
     * POST /sessions/{id}/lines/{lineId}/reject  { qty, reason? }
     * Marks damaged / wrong qty during scanning. Saved on the line so a page refresh keeps it.
     * Only lines with Inspection routing can be rejected in Oracle.
     */
    public function setReject(Request $request, int $id, int $lineId): JsonResponse
    {
        $data = $request->validate([
            'qty'    => ['required', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:240'],
        ]);
        $this->session($request, $id, ['DRAFT']);

        $l = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->where('id', $lineId)->first();
        abort_unless($l, 404, 'Line not found');

        $qty = round((float) $data['qty'], 4);
        abort_if($qty > self::EPS && (int) $l->routing_header_id !== self::INSPECTION, 422,
            "Line {$l->shipment_line_number} has no inspection step in Oracle, so it cannot be rejected");
        $max = $this->receiveQty($l);
        abort_if($qty > $max + self::EPS, 422, "Reject qty cannot be more than the received qty ({$max})");

        $this->db()->table('store_receipt_lines')->where('id', $lineId)->update([
            'rejected_qty'  => $qty > self::EPS ? $qty : null,
            'reject_reason' => $qty > self::EPS ? (trim((string) ($data['reason'] ?? '')) ?: null) : null,
            'updated_at'    => now(),
        ]);

        return response()->json($this->payload($id));
    }

    /* ================================================================== */
    /*  Check In — RECEIVE → INSPECT → DELIVER, one after another          */
    /* ================================================================== */

    /** POST /sessions/{id}/check-in  { subinventory, locator? } */
    public function checkIn(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'subinventory' => ['required', 'string', 'max:10'],
            'locator'      => ['nullable', 'string', 'max:100'],
        ], [
            'subinventory.required' => 'Subinventory is required',
            'subinventory.max'      => 'Subinventory code can be at most 10 characters',
        ]);
        $r = $this->session($request, $id, ['DRAFT']);

        $lines   = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->get();
        $scanned = $lines->filter(fn ($l) => $this->receiveQty($l) > self::EPS);   // lines that will be received
        abort_if($scanned->isEmpty(), 422, $this->scanEnabled()
            ? 'Nothing has been scanned yet — scan at least one item before Check In'
            : 'This shipment has no quantity to receive');

        $errors = [];
        foreach ($lines as $l) {
            $qty = $this->receiveQty($l);
            $rej = (float) $l->rejected_qty;
            if ($qty <= self::EPS && $rej > self::EPS) {
                $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): reject qty set but nothing to receive";
                continue;
            }
            if ($qty <= self::EPS) continue;

            if ($l->lot_controlled && !$l->shipped_lot) {
                $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): shipped lot number not found";
            }
            if ($rej > $qty + self::EPS) {
                $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): reject qty ({$rej}) is more than received qty ({$qty})";
            }
            if ($rej > self::EPS && (int) $l->routing_header_id !== self::INSPECTION) {
                $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): no inspection step in Oracle, cannot reject";
            }
            if ($rej > self::EPS && config('wms.reject_reason_required', true) && !$l->reject_reason) {
                $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): reject reason is required";
            }
        }

        if ($this->scanEnabled() && config('wms.require_box_scan')) {
            $boxScanned = $this->db()->table('store_receipt_scans')->where('store_receipt_id', $id)->where('is_void', 0)
                ->whereNotNull('box_number')->pluck('store_receipt_line_id')->unique()->flip();
            foreach ($scanned as $l) {
                if ($l->box_number && !isset($boxScanned[$l->id])) $errors[] = "Line {$l->shipment_line_number}: box {$l->box_number} was not scanned";
            }
        }
        if ($errors) return response()->json(['message' => 'Check In is not possible yet', 'errors' => $errors], 422);

        // Live Oracle re-check: make sure nobody received this shipment in the meantime
        $detail = StoreReceiptController::oracle(fn () => $this->shipments->shipmentDetail($r->organization_code, $r->shipment_number));
        if ($detail->status() !== 200) return $detail;
        $live = collect($detail->getData(true)['lines'] ?? [])->keyBy('shipment_line_id');

        $conflicts = [];
        foreach ($scanned as $l) {
            $avail = (float) ($live[$l->shipment_line_id]['qty'] ?? 0);
            $qty   = $this->receiveQty($l);
            if ($qty > $avail + self::EPS) {
                $conflicts[] = "Line {$l->shipment_line_number} ({$l->item_number}): receiving {$qty}, but Oracle now has only {$avail} open";
            }
        }
        if ($conflicts) return response()->json(['message' => 'Quantity in Oracle has changed', 'errors' => $conflicts], 409);

        $user = $this->userLabel($request);

        $this->db()->transaction(function () use ($id, $lines, $data, $user) {
            $updated = $this->db()->table('store_receipts')->where('id', $id)->where('status', 'DRAFT')->update([
                'status'        => 'RECEIVING',
                'current_step'  => ProcessStoreReceiptStep::RECEIVE,
                'subinventory'  => $data['subinventory'],
                'locator'       => $data['locator'] ?? null,
                'received_by'   => $user,
                'inspected_by'  => $user,
                'delivered_by'  => $user,
                'total_lines'   => $lines->filter(fn ($l) => $this->receiveQty($l) > self::EPS)->count(),
                'total_qty'     => round($lines->sum(fn ($l) => $this->receiveQty($l)), 4),
                'error_message' => null,
                'updated_at'    => now(),
            ]);
            abort_unless($updated, 409, 'Check In was already submitted');

            $this->db()->table('store_receipt_line_lots')->whereIn('store_receipt_line_id', $lines->pluck('id'))->delete();

            foreach ($lines as $l) {
                $qty = $this->receiveQty($l);
                $rej = round((float) $l->rejected_qty, 4);
                $insp = (int) $l->routing_header_id === self::INSPECTION;

                $this->db()->table('store_receipt_lines')->where('id', $l->id)->update([
                    'received_qty' => $qty > self::EPS ? $qty : null,
                    'accepted_qty' => $qty > self::EPS && $insp ? round($qty - $rej, 4) : null,
                    'rejected_qty' => $qty > self::EPS && $insp && $rej > self::EPS ? $rej : null,
                    'status'       => $qty > self::EPS ? 'PENDING' : 'SKIPPED',
                    'updated_at'   => now(),
                ]);

                if ($qty > self::EPS && $l->lot_controlled) {
                    $this->db()->table('store_receipt_line_lots')->insert([
                        'store_receipt_line_id' => $l->id,
                        'lot_number'            => $l->shipped_lot,
                        'qty'                   => $qty,
                    ]);
                }
            }
        });

        ProcessStoreReceiptStep::dispatch($id, ProcessStoreReceiptStep::RECEIVE);

        return response()->json($this->payload($id), 202);
    }

    /* ================================================================== */
    /*  Retry / Reopen / Cancel                                            */
    /* ================================================================== */

    /**
     * POST /sessions/{id}/retry
     *   FAILED → re-run the failed step and continue the chain (finished Oracle work is skipped)
     *   Stalled (running status, no update for STALL_MINUTES) → restart from the current step
     */
    public function retry(Request $request, int $id): JsonResponse
    {
        $r = $this->session($request, $id);
        abort_if($r->status === 'NEEDS_REVIEW', 409, 'This session needs a manual review: ' . $r->error_message);

        if ($r->status === 'FAILED') {
            $step = $r->failed_step ?: ProcessStoreReceiptStep::RECEIVE;
        } elseif ($this->isStalled($r)) {
            $step = match ($r->status) {
                'RECEIVING'               => ProcessStoreReceiptStep::RECEIVE,
                'RECEIVED', 'INSPECTING'  => ProcessStoreReceiptStep::INSPECT,
                'INSPECTED', 'DELIVERING' => ProcessStoreReceiptStep::DELIVER,
            };
        } else {
            abort(409, "Cannot retry while status is {$r->status}");
        }

        $status = ProcessStoreReceiptStep::RUNNING_STATUS[$step] ?? null;
        abort_unless($status, 409, "Unknown step {$step}");

        $updated = $this->db()->table('store_receipts')->where('id', $id)->where('status', $r->status)
            ->update(['status' => $status, 'current_step' => $step, 'error_message' => null, 'updated_at' => now()]);
        abort_unless($updated, 409, 'This session is already being retried');

        ProcessStoreReceiptStep::dispatch($id, $step);

        return response()->json($this->payload($id), 202);
    }

    /**
     * POST /sessions/{id}/reopen — RECEIVE failed and Oracle created nothing (clear 4xx rejection)
     * → back to DRAFT so counts can be corrected and Check In done again
     */
    public function reopen(Request $request, int $id): JsonResponse
    {
        $r = $this->session($request, $id, ['FAILED']);
        abort_unless($r->failed_step === ProcessStoreReceiptStep::RECEIVE, 409, 'Only a failed RECEIVE can be reopened');
        abort_if($r->header_interface_id || $r->receive_posted_at, 409,
            'RECEIVE may already have reached Oracle — reopening is not safe. Retry instead, or check Oracle first.');

        $this->db()->transaction(function () use ($id) {
            $updated = $this->db()->table('store_receipts')->where('id', $id)->where('status', 'FAILED')
                ->whereNull('header_interface_id')->whereNull('receive_posted_at')
                ->update(['status' => 'DRAFT', 'failed_step' => null, 'current_step' => null, 'updated_at' => now()]);
            abort_unless($updated, 409, 'Session could not be reopened');

            $lineIds = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->pluck('id');
            $this->db()->table('store_receipt_line_lots')->whereIn('store_receipt_line_id', $lineIds)->delete();
            // Keep rejected_qty / reject_reason — user marked them during scanning
            $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)
                ->update(['status' => 'PENDING', 'received_qty' => null, 'accepted_qty' => null, 'error_message' => null, 'updated_at' => now()]);
        });

        return response()->json($this->payload($id));
    }

    /** POST /sessions/{id}/cancel — DRAFT only (nothing has gone to Oracle yet) */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->session($request, $id, ['DRAFT']);

        $this->db()->table('store_receipts')->where('id', $id)->where('status', 'DRAFT')
            ->update(['status' => 'CANCELLED', 'cancelled_at' => now(), 'updated_at' => now()]);

        return response()->json($this->payload($id));
    }

    /* ================================================================== */
    /*  Helpers                                                            */
    /* ================================================================== */

    private function session(Request $request, int $id, ?array $allowed = null): object
    {
        $r = $this->db()->table('store_receipts')->where('id', $id)->first();
        abort_unless($r, 404, 'Session not found');
        abort_if(($locked = $this->lockedOrg($request)) && $r->organization_code !== $locked, 403, 'This session belongs to another branch');
        abort_if($allowed && !in_array($r->status, $allowed, true), 409, "Session status is {$r->status} — this action is not allowed now");
        return $r;
    }

    private function openSessionId(string $org, string $shipment): ?int
    {
        $id = $this->db()->table('store_receipts')
            ->where('organization_code', $org)->where('shipment_number', $shipment)
            ->whereIn('status', self::OPEN)->value('id');
        return $id ? (int) $id : null;
    }

    /** Physical scan before Check In? Off = full document qty is received (scan form comes later) */
    private function scanEnabled(): bool
    {
        return (bool) config('wms.scan_before_check_in', false);
    }

    /** Qty that Check In will receive for this line */
    private function receiveQty(object $l): float
    {
        return round((float) ($this->scanEnabled() ? $l->scanned_qty : $l->expected_qty), 4);
    }

    private function autoChain(): bool
    {
        return (bool) config('wms.auto_chain', false);
    }

    /** Statuses where a background job is (or should be) working */
    private function runningStatuses(): array
    {
        // Receiving-only mode: RECEIVED / INSPECTED are resting states (waiting for physical verification)
        return $this->autoChain() ? self::RUNNING : ['RECEIVING', 'INSPECTING', 'DELIVERING'];
    }

    private function isStalled(object $r): bool
    {
        return in_array($r->status, $this->runningStatuses(), true)
            && now()->diffInMinutes(\Carbon\Carbon::parse($r->updated_at)) >= self::STALL_MINUTES;
    }

    private function addScan(int $sessionId, object $line, string $type, ?string $code, ?string $box, float $qty, ?string $user): void
    {
        $this->db()->table('store_receipt_lines')->where('id', $line->id)->update([
            'scanned_qty' => DB::raw('scanned_qty + ' . number_format($qty, 4, '.', '')),
            'updated_at'  => now(),
        ]);

        $this->db()->table('store_receipt_scans')->insert([
            'store_receipt_id'      => $sessionId,
            'store_receipt_line_id' => $line->id,
            'scan_type'             => $type,
            'scanned_code'          => $code ? mb_substr($code, 0, 100) : null,
            'box_number'            => $box,
            'qty'                   => $qty,
            'scanned_by'            => $user,
        ]);
    }

    /** Barcode → item number via configured lookup table; otherwise the scanned code is the item number */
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

    /**
     * Per-step progress for the Check In chain.
     * Each Oracle transaction counts half when posted (interface id saved) and fully when Oracle confirms it.
     */
    private function progress(object $r, $lines): array
    {
        $received = $lines->filter(fn ($l) => (float) $l->received_qty > self::EPS);
        if ($r->status === 'DRAFT' || $r->status === 'CANCELLED' || $received->isEmpty()) return [];

        $insp    = $received->filter(fn ($l) => (int) $l->routing_header_id === self::INSPECTION);
        $deliver = $received->filter(fn ($l) =>
            ((int) $l->routing_header_id === self::INSPECTION && (float) $l->accepted_qty > self::EPS)
            || (int) $l->routing_header_id === self::STANDARD);

        $half = fn ($iface, $txn) => $txn ? 1.0 : ($iface ? 0.5 : 0.0);

        // RECEIVE: one request for all lines → 30% when posted, remaining 70% as line ids come back
        $recvDone = $received->filter(fn ($l) => $l->receive_txn_id)->count();
        $recvPct  = ($r->header_interface_id ? 30 : 0) + 70 * $recvDone / $received->count();

        $inspTasks = 0; $inspDone = 0.0;
        foreach ($insp as $l) {
            if ((float) $l->accepted_qty > self::EPS) { $inspTasks++; $inspDone += $half($l->accept_iface_id, $l->accept_txn_id); }
            if ((float) $l->rejected_qty > self::EPS) { $inspTasks++; $inspDone += $half($l->reject_iface_id, $l->reject_txn_id); }
        }

        $delTasks = $deliver->count();
        $delDone  = $deliver->sum(fn ($l) => $half($l->deliver_iface_id, $l->deliver_txn_id));

        $steps = [
            ['key' => 'RECEIVE', 'label' => 'Receiving',  'applicable' => true,            'pct' => $recvPct,
             'done_count' => $recvDone, 'total_count' => $received->count()],
            ['key' => 'INSPECT', 'label' => 'Inspection', 'applicable' => $inspTasks > 0, 'pct' => $inspTasks ? 100 * $inspDone / $inspTasks : 100,
             'done_count' => $insp->filter(fn ($l) => in_array($l->status, ['INSPECTED', 'REJECTED', 'DELIVERED'], true))->count(), 'total_count' => $insp->count()],
            ['key' => 'DELIVER',  'label' => 'Deliver',   'applicable' => $delTasks > 0,  'pct' => $delTasks ? 100 * $delDone / $delTasks : 100,
             'done_count' => $deliver->filter(fn ($l) => $l->deliver_txn_id)->count(), 'total_count' => $delTasks],
        ];

        $order   = ['RECEIVE' => 0, 'INSPECT' => 1, 'DELIVER' => 2];
        $running = ['RECEIVING' => 'RECEIVE', 'RECEIVED' => 'INSPECT', 'INSPECTING' => 'INSPECT', 'INSPECTED' => 'DELIVER', 'DELIVERING' => 'DELIVER'][$r->status] ?? null;
        $failed  = in_array($r->status, ['FAILED', 'NEEDS_REVIEW'], true) ? $r->failed_step : null;
        $at      = $running ?? $failed;

        foreach ($steps as &$s) {
            $s['pct'] = (int) floor(min(100, max(0, $s['pct'])));
            if (!$s['applicable'])                                       $s['state'] = 'skipped';
            elseif ($r->status === 'COMPLETED')                          { $s['state'] = 'done'; $s['pct'] = 100; }
            elseif ($failed === $s['key'])                               $s['state'] = $r->status === 'NEEDS_REVIEW' ? 'review' : 'failed';
            elseif ($at && $order[$s['key']] < $order[$at])              { $s['state'] = 'done'; $s['pct'] = 100; }
            elseif ($running === $s['key'])                              $s['state'] = 'running';
            else                                                         $s['state'] = 'pending';
        }
        unset($s);

        if (!$this->autoChain()) {
            // Only Receiving runs now; Inspection / Deliver happen after physical verification
            $steps = array_values(array_filter($steps, fn ($s) => $s['key'] === 'RECEIVE'));
            if (in_array($r->status, ['RECEIVED', 'INSPECTED', 'COMPLETED'], true)) {
                $steps[0]['state'] = 'done';
                $steps[0]['pct']   = 100;
            }
        }

        $applicable = array_filter($steps, fn ($s) => $s['applicable']);
        $overall    = $applicable ? (int) floor(array_sum(array_column($applicable, 'pct')) / count($applicable)) : 0;

        return ['overall_pct' => $overall, 'steps' => $steps];
    }

    private function payload(int $id): array
    {
        $r     = $this->db()->table('store_receipts')->where('id', $id)->first();
        $lines = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->orderBy('shipment_line_number')->get();
        $scans = $this->db()->table('store_receipt_scans')->where('store_receipt_id', $id)->where('is_void', 0)
            ->orderByDesc('id')->limit(100)->get(['id', 'store_receipt_line_id', 'scan_type', 'scanned_code', 'box_number', 'qty', 'scanned_by', 'created_at']);

        $boxes = $lines->groupBy(fn ($l) => $l->box_number ?? '—')->map(fn ($g, $box) => [
            'box_number'   => $box === '—' ? null : $box,
            'lines'        => $g->count(),
            'expected_qty' => round($g->sum('expected_qty'), 4),
            'scanned_qty'  => round($g->sum('scanned_qty'), 4),
            'complete'     => $g->every(fn ($l) => $l->scanned_qty >= $l->expected_qty - self::EPS),
        ])->values();

        $stalled = $this->isStalled($r);
        $next = match (true) {
            $r->status === 'DRAFT'                                   => 'SCAN',
            $r->status === 'FAILED'                                  => 'RETRY',
            $r->status === 'NEEDS_REVIEW'                            => 'REVIEW',
            in_array($r->status, $this->runningStatuses(), true)     => 'WAIT',
            in_array($r->status, ['RECEIVED', 'INSPECTED'], true)    => 'VERIFY',   // received, waiting for physical verification
            default                                                  => null,       // COMPLETED / CANCELLED
        };

        return [
            'session'     => $r,
            'next_action' => $next,
            'scan_enabled' => $this->scanEnabled(),
            'auto_chain'   => $this->autoChain(),
            'processing'  => $next === 'WAIT',
            'stalled'     => $stalled,
            'progress'    => $this->progress($r, $lines),
            'totals'      => [
                'expected_qty' => round($lines->sum('expected_qty'), 4),
                'scanned_qty'  => round($lines->sum('scanned_qty'), 4),
                'received_qty' => round($lines->sum('received_qty'), 4),
                'accepted_qty' => round($lines->sum('accepted_qty'), 4),
                'rejected_qty' => round($lines->sum('rejected_qty'), 4),
                'boxes_total'  => $boxes->whereNotNull('box_number')->count(),
                'boxes_done'   => $boxes->whereNotNull('box_number')->where('complete', true)->count(),
            ],
            'boxes'       => $boxes,
            'lines'       => $lines->map(fn ($l) => (array) $l + [
                'remaining_qty'    => round($l->expected_qty - $l->scanned_qty, 4),
                'needs_inspection' => (int) $l->routing_header_id === self::INSPECTION,
            ])->values(),
            'scans'       => $scans,
        ];
    }
}