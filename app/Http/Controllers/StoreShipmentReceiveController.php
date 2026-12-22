<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesStoreOrg;
use App\Jobs\RunStoreReceiptStep;
use App\Services\Oracle\StoreIncomingShipmentService;
use App\Services\Oracle\StoreReceiptStepService;
use App\Services\Oracle\StoreReceivingService;
use App\Services\Oracle\StoreStepException;
use App\Services\OracleApiConfigService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * 1. GET  /store-receipt/shipments/{shipment}/lines?org=HYDFSM   → Oracle se lines lao, DB me save, DB rows return
 * 2. POST /store-receipt/shipments/{shipment}/receive  {org}     → Oracle RECEIVE POST (sync), phir ESS + IDs background job me → 202
 * 3. POST /store-receipt/shipments/{shipment}/inspect  {org}     → poori received qty ACCEPT — background job → 202
 * 4. POST /store-receipt/shipments/{shipment}/deliver  {org}     → accepted qty DELIVER (Main-Salea / MAIN) — background job → 202
 * 5. GET  /store-receipt/shipments/{shipment}/progress?org=      → job ka phase / countdown / final status
 *    Frontend: POST → /progress poll jab tak phase khaali na ho → agla step
 *
 * Tables: store_receipts (header, one row per shipment) + store_receipt_lines
 * Header status: DRAFT (lines saved) → RECEIVING → RECEIVED → INSPECTING → INSPECTED → DELIVERING → COMPLETED
 *               kisi bhi step par FAILED (failed_step = RECEIVE / INSPECT / DELIVER) ya NEEDS_REVIEW
 */
class StoreShipmentReceiveController extends Controller
{
    use ResolvesStoreOrg;

    private const EPS = 0.0001;

    public function __construct(
        private StoreIncomingShipmentService $shipments,
        private StoreReceivingService $receiving,
        private StoreReceiptStepService $steps,
    ) {}

    /* ================================================================== */
    /*  1. Lines: Oracle → DB                                              */
    /* ================================================================== */

    public function lines(Request $request, string $shipment): JsonResponse
    {
        $this->validShipment($shipment);
        $org = $this->resolveOrg($request);

        $header = $this->header($org, $shipment);

        // Already received / Oracle tak ja chuka (receipt number mila) → DB wali lines hi dikhao, overwrite mat karo
        if ($header && (in_array($header->status, ['RECEIVED', 'RECEIVING', 'NEEDS_REVIEW'], true) || $this->sentToOracle($header))) {
            return response()->json($this->payload($header->id));
        }

        return StoreReceiptController::oracle(function () use ($org, $shipment, $header, $request) {
            $detail = $this->shipments->shipmentDetail($org, $shipment);
            abort_if(empty($detail['lines']), 404, "Shipment {$shipment} has no open lines for {$org}");

            $id = $this->saveLines($org, $shipment, $detail['lines'], $header, $request);
            return $this->payload($id) + ['warnings' => $detail['warnings'] ?? []];
        });
    }

    /* ================================================================== */
    /*  2. Receive: DB → Oracle RECEIVE                                    */
    /* ================================================================== */

    public function receive(Request $request, string $shipment): JsonResponse
    {
        $this->validShipment($shipment);
        set_time_limit(120);   // sirf RECEIVE POST — ESS background job me
        $org = $this->resolveOrg($request);

        $header = $this->header($org, $shipment);

        // Oracle me receipt pehle hi ban chuki hai (status kuch bhi ho) → dobara kabhi nahi bhejna
        if ($header && $this->sentToOracle($header)) {
            abort(409, "Shipment {$shipment} is already received in Oracle (receipt {$header->receipt_number})");
        }

        // Lines abhi save nahi hui (user ne "View lines" nahi khola) → pehle save
        if (!$header || in_array($header->status, ['DRAFT', 'FAILED'], true)) {
            $res = $this->lines($request, $shipment);
            if ($res->status() !== 200) return $res;
            $header = $this->header($org, $shipment);
        }

        abort_if($header->status === 'RECEIVED', 409, "Shipment {$shipment} is already received (receipt {$header->receipt_number})");
        abort_if($header->status === 'RECEIVING', 409, "Shipment {$shipment} is being received right now");
        abort_if($header->status === 'NEEDS_REVIEW', 409, "Shipment {$shipment} needs a manual check in Oracle before retrying: {$header->error_message}");

        $lines = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $header->id)
            ->where('expected_qty', '>', 0)->orderBy('shipment_line_number')->get();
        abort_if($lines->isEmpty(), 422, 'No lines to receive');

        $missingLot = $lines->filter(fn ($l) => $l->lot_controlled && !$l->shipped_lot)->pluck('shipment_line_number');
        abort_if($missingLot->isNotEmpty(), 422, 'Shipped lot number not found for line(s): ' . $missingLot->implode(', '));

        $employeeId = $request->user()?->oracle_employee_id ?: config('oracle.receiving_employee_id');
        abort_unless($employeeId, 422, 'Oracle EmployeeId is not configured');

        // Double click / do users: sirf ek request aage jaayegi
        $locked = $this->db()->table('store_receipts')->where('id', $header->id)->whereIn('status', ['DRAFT', 'FAILED'])
            ->update(['status' => 'RECEIVING', 'employee_id' => $employeeId, 'received_by' => $this->userLabel($request),
                      'error_message' => null, 'updated_at' => now()]);
        abort_unless($locked, 409, 'Receiving already started');

        $payload = $this->receivePayload($header, $lines, (int) $employeeId);
        $this->steps->progress($header->id, 'POSTING', 'Sending RECEIVE to Oracle (' . $lines->count() . ' lines)');

        try {
            $res = $this->receiving->postReceipt($header->id, $payload);
        } catch (ConnectionException $e) {
            // Response nahi aaya — Oracle me receipt ban bhi sakti hai. Dobara bhejna duplicate bana sakta hai.
            return $this->fail($header->id, 'NEEDS_REVIEW', 'No response from Oracle (timeout). Check in Oracle whether the receipt was created before retrying.', 504);
        } catch (RequestException $e) {
            return $this->fail($header->id, 'FAILED', 'Oracle rejected the receipt: ' . mb_substr($e->response->body(), 0, 1500), 502);
        }

        if (($res['ReturnStatus'] ?? '') !== 'SUCCESS') {
            $msg = implode(' | ', $this->receiving->collectErrors($res)) ?: ($res['ReturnStatus'] ?? 'unknown status');
            return $this->fail($header->id, 'FAILED', "Oracle receipt failed: {$msg}", 502);
        }

        $this->db()->transaction(function () use ($header, $lines, $res) {
            // Status RECEIVING hi rehta hai jab tak background job ESS + IDs na kar le (phir RECEIVED)
            $this->db()->table('store_receipts')->where('id', $header->id)->update([
                'status'              => 'RECEIVING',
                'header_interface_id' => $res['HeaderInterfaceId'] ?? null,
                'receipt_number'      => $res['ReceiptNumber'] ?? null,
                'receipt_header_id'   => $res['ReceiptHeaderId'] ?? null,
                'received_at'         => now(),
                'updated_at'          => now(),
            ]);

            // RECEIVE response ki har line → usi DB line ke saamne (interface id + poora response).
            // receive_txn_id yahan NAHI: response me asli TransactionId aati hi nahi (lotItemLots.ProductTransactionId
            // interface id hai). Wo ESS ke baad receivingTransactionsHistory se aati hai.
            // Response lines usi order me aati hain jisme payload bheja (shipment_line_number order)
            $respLines = array_values($res['lines']['items'] ?? $res['lines'] ?? []);

            foreach ($lines->values() as $i => $l) {
                $rl = collect($respLines)->first(fn ($x) => (int) ($x['DocumentLineNumber'] ?? 0) === (int) $l->shipment_line_number)
                    ?? ($respLines[$i] ?? null);

                $this->db()->table('store_receipt_lines')->where('id', $l->id)->update([
                    'received_qty'     => $l->expected_qty,
                    'receive_iface_id' => (!empty($rl['InterfaceTransactionId']) && is_numeric($rl['InterfaceTransactionId'])) ? (int) $rl['InterfaceTransactionId'] : null,
                    'receive_response' => $rl ? json_encode($rl, JSON_UNESCAPED_SLASHES) : null,
                    'status'           => 'RECEIVED',
                    'updated_at'       => now(),
                ]);
            }
        });

        // ESS + 60 sec wait + history IDs → background (HTTP timeout se bachne ke liye)
        $this->steps->progress($header->id, 'QUEUED', 'Waiting for background worker');
        RunStoreReceiptStep::dispatch($header->id, 'RECEIVE', $this->userLabel($request));

        return response()->json($this->payload($header->id) + ['queued' => true, 'message' => "Shipment {$shipment} sent to Oracle — processing"], 202);
    }

    /* ================================================================== */
    /*  RECEIVE request body preview (Postman me test karne ke liye)       */
    /* ================================================================== */

    /**
     * GET /store-receipt/shipments/{shipment}/payload?org=HYDFSM
     * Wahi body jo "Start receiving" Oracle ko bhejta hai — Oracle ko kuch nahi bhejta.
     */
    public function payloadPreview(Request $request, string $shipment): JsonResponse
    {
        $this->validShipment($shipment);
        $org = $this->resolveOrg($request);

        $header = $this->header($org, $shipment);

        // Lines abhi DB me nahi hain → pehle Oracle se laake save
        if (!$header) {
            $res = $this->lines($request, $shipment);
            if ($res->status() !== 200) return $res;
            $header = $this->header($org, $shipment);
        }

        $lines = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $header->id)
            ->where('expected_qty', '>', 0)->orderBy('shipment_line_number')->get();
        abort_if($lines->isEmpty(), 422, 'No lines to receive');

        $employeeId = (int) ($header->employee_id ?: ($request->user()?->oracle_employee_id ?: config('oracle.receiving_employee_id')));

        $cfg = app(OracleApiConfigService::class);
        $api = $cfg->getConfig('ORACLE_RCV_RECEIPT_CREATE');

        return response()->json([
            'shipment_number' => $shipment,
            'status'          => $header->status,
            'already_sent'    => $this->sentToOracle($header),
            'method'          => strtoupper($api->http_method),
            'url'             => $cfg->fullUrl($api),
            'body'            => $this->receivePayload($header, $lines, $employeeId),
        ]);
    }

    /* ================================================================== */
    /*  3. Inspection (ACCEPT full received qty)                           */
    /* ================================================================== */

    public function inspect(Request $request, string $shipment): JsonResponse
    {
        return $this->queueStep($request, $shipment, 'INSPECT', 'RECEIVED');
    }

    /* ================================================================== */
    /*  4. Deliver (accepted qty → store subinventory / locator)           */
    /* ================================================================== */

    public function deliver(Request $request, string $shipment): JsonResponse
    {
        return $this->queueStep($request, $shipment, 'DELIVER', 'INSPECTED');
    }

    /**
     * Step ko background job me daalo. Double click / do users: progress_phase khaali ho tabhi claim hota hai.
     */
    private function queueStep(Request $request, string $shipment, string $step, string $ready): JsonResponse
    {
        $h = $this->existingHeader($request, $shipment);

        $retry = $h->status === 'FAILED' && $h->failed_step === $step;
        abort_unless($h->status === $ready || $retry, 409,
            "Shipment {$shipment} status is {$h->status}" . ($h->failed_step ? " (failed at {$h->failed_step})" : '') . " — cannot run {$step} now");

        $claimed = $this->db()->table('store_receipts')->where('id', $h->id)
            ->whereNull('progress_phase')
            ->where(fn ($q) => $q->where('status', $ready)->orWhere(fn ($q) => $q->where('status', 'FAILED')->where('failed_step', $step)))
            ->update(['progress_phase' => 'QUEUED', 'progress_note' => 'Waiting for background worker',
                      'progress_until' => null, 'progress_at' => now(), 'error_message' => null, 'updated_at' => now()]);
        abort_unless($claimed, 409, "{$step} is already queued or running for shipment {$shipment}");

        RunStoreReceiptStep::dispatch($h->id, $step, $this->userLabel($request));

        return response()->json($this->payload($h->id) + ['queued' => true], 202);
    }

    /**
     * GET /store-receipt/shipments/{shipment}/progress?org=HYDFSM
     * Job chalte waqt UI har 3 sec padhta hai. phase khaali = job khatam → status se success / fail.
     */
    public function progress(Request $request, string $shipment): JsonResponse
    {
        $h = $this->existingHeader($request, $shipment);
        $r = $this->db()->table('store_receipts')->where('id', $h->id)
            ->first(['status', 'current_step', 'failed_step', 'error_message', 'receipt_number', 'subinventory', 'locator',
                     'progress_phase', 'progress_note', 'progress_until', 'progress_at']);

        return response()->json([
            'status'         => $r->status,
            'current_step'   => $r->current_step,
            'failed_step'    => $r->failed_step,
            'error_message'  => $r->error_message,
            'receipt_number' => $r->receipt_number,
            'subinventory'   => $r->subinventory,
            'locator'        => $r->locator,
            'phase'          => $r->progress_phase,
            'note'           => $r->progress_note,
            // Countdown: seconds baaki (server time se, taaki PC ki ghadi galat ho to bhi sahi)
            'seconds_left'   => $r->progress_until
                ? max(0, \Carbon\Carbon::parse($r->progress_until)->getTimestamp() - now()->getTimestamp())
                : null,
            // QUEUED bahut der se = worker band hai
            'phase_age'      => $r->progress_at ? max(0, now()->getTimestamp() - \Carbon\Carbon::parse($r->progress_at)->getTimestamp()) : null,
        ]);
    }

    private function existingHeader(Request $request, string $shipment): object
    {
        $this->validShipment($shipment);
        $org = $this->resolveOrg($request);
        $h   = $this->header($org, $shipment);
        abort_unless($h, 404, "Shipment {$shipment} has not been received yet");
        return $h;
    }

    /* ================================================================== */

    private function receivePayload(object $h, $lines, int $employeeId): array
    {
        return [
            'ReceiptSourceCode'  => $lines->first()->receipt_source_code,
            'OrganizationId'     => (int) $h->organization_id,
            'FromOrganizationId' => (int) $h->from_organization_id,
            'ShipmentNumber'     => $h->shipment_number,
            'EmployeeId'         => $employeeId,
            // Hamesha "false": lines interface me PENDING rehti hain → response me har line ka InterfaceTransactionId aata hai.
            // Uske baad RcvTxnProcessorJob (ESS) receipt process karta hai. ("true" par lines purge ho jaati hain)
            'InsertAndProcessFlag' => 'false',
            'lines'              => $lines->map(function ($l) use ($h) {
                $row = [
                    'ReceiptSourceCode'     => $l->receipt_source_code,
                    'SourceDocumentCode'    => $l->source_document_code,
                    'TransactionType'       => 'RECEIVE',
                    'OrganizationId'        => (int) $h->organization_id,
                    'FromOrganizationId'    => (int) $h->from_organization_id,
                    'DocumentNumber'        => $h->shipment_number,              // shipment number, not TO number
                    'DocumentLineNumber'    => (int) $l->shipment_line_number,   // shipment line number
                    'TransferOrderHeaderId' => (int) $l->transfer_order_header_id,
                    'TransferOrderLineId'   => (int) $l->transfer_order_line_id,
                    'ItemNumber'            => $l->item_number,
                    'Quantity'              => (float) $l->expected_qty,
                    'UOMCode'               => $l->uom_code,
                    // Subinventory / Locator yahan NAHI — Inspection routing me RECEIVE par dene se Oracle line reject karta hai.
                    // Ye sirf DELIVER me jaate hain (StoreReceiptStepService::deliver).
                ];
                if ($l->lot_controlled) {
                    $row['lotItemLots'] = [['LotNumber' => $l->shipped_lot, 'TransactionQuantity' => (float) $l->expected_qty]];
                }
                return $row;
            })->values()->all(),
        ];
    }

    /** Header upsert + lines replace (sirf DRAFT/FAILED par) */
    private function saveLines(string $org, string $shipment, array $lines, ?object $header, Request $request): int
    {
        $first = $lines[0];

        return $this->db()->transaction(function () use ($org, $shipment, $lines, $first, $header, $request) {
            $head = [
                'organization_code'      => $org,
                'organization_id'        => $first['organization_id'],
                'from_organization_code' => $first['from_organization_code'],
                'from_organization_id'   => $first['from_organization_id'],
                'shipment_number'        => $shipment,
                'shipment_header_id'     => $first['shipment_header_id'],
                'total_lines'            => count($lines),
                'total_qty'              => array_sum(array_column($lines, 'qty')),
                'updated_at'             => now(),
            ];

            if ($header) {
                $id = $header->id;
                $this->db()->table('store_receipts')->where('id', $id)->update($head);
                $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->delete();   // Oracle ki fresh lines
            } else {
                $id = $this->db()->table('store_receipts')->insertGetId($head + [
                    'status'      => 'DRAFT',
                    'employee_id' => $request->user()?->oracle_employee_id ?: (int) config('oracle.receiving_employee_id'),
                    'created_by'  => $this->userLabel($request),
                ]);
            }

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

            return (int) $id;
        });
    }

    private function fail(int $id, string $status, string $message, int $http): JsonResponse
    {
        Log::error("Store receipt {$id}: {$message}");
        $this->steps->progress($id, null);
        $this->db()->table('store_receipts')->where('id', $id)->update([
            'status' => $status, 'failed_step' => 'RECEIVE', 'error_message' => mb_substr($message, 0, 2000), 'updated_at' => now(),
        ]);
        return response()->json(['message' => $message] + $this->payload($id), $http);
    }

    /** Oracle ne receipt accept kar li thi (receipt number / interface id save hai) */
    private function sentToOracle(object $h): bool
    {
        return !empty($h->receipt_number) || !empty($h->header_interface_id);
    }

    /** Latest non-cancelled header for this shipment */
    private function header(string $org, string $shipment): ?object
    {
        return $this->db()->table('store_receipts')
            ->where('organization_code', $org)->where('shipment_number', $shipment)
            ->where('status', '!=', 'CANCELLED')->orderByDesc('id')->first();
    }

    private function payload(int $id): array
    {
        return [
            'receipt' => $this->db()->table('store_receipts')->where('id', $id)
                ->first(['id', 'shipment_number', 'organization_code', 'from_organization_code', 'status', 'failed_step', 'receipt_number',
                         'header_interface_id', 'error_message', 'received_at', 'inspected_at', 'delivered_at', 'subinventory', 'locator']),
            'lines'   => $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)->orderBy('shipment_line_number')
                ->get(['id', 'shipment_line_number', 'shipment_line_id', 'box_number', 'transfer_order_number', 'transfer_order_line_number',
                       'item_number', 'item_description', 'expected_qty', 'received_qty', 'accepted_qty', 'uom_code', 'lot_controlled', 'shipped_lot',
                       'status', 'error_message']),
        ];
    }

    private function validShipment(string $shipment): void
    {
        abort_unless(preg_match('/^[A-Za-z0-9\-_]{1,30}$/', $shipment), 422, 'Invalid shipment number');
    }
}