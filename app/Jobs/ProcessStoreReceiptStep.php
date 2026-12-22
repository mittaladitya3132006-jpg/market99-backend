<?php

namespace App\Jobs;

use App\Exceptions\ReceiptNeedsReview;
use App\Services\Oracle\StoreReceivingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runs one Oracle step; with wms.auto_chain=true it continues to the next step in the same job.
 * Current setup (auto_chain=false): Start Receiving runs RECEIVE only.
 *   RECEIVE : scanned qty → Oracle RECEIVE (Direct routing auto-delivers)
 *   INSPECT : accepted qty → ACCEPT, rejected qty → REJECT (parent = RECEIVE txn)
 *   DELIVER : accepted / received qty → DELIVER to subinventory (store on-hand goes up here)
 *
 * Each step posts all its transactions first, then polls them. That is faster than
 * post+poll one by one, and the UI progress moves as each Oracle id is saved.
 *
 * Resumable: every Oracle id is stored on the line; a retry skips whatever is already done.
 * Duplicate guard: *_posted_at set but no interface id → NEEDS_REVIEW (never re-posts blindly).
 */
class ProcessStoreReceiptStep implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries     = 1;      // no auto retry — could create duplicate Oracle transactions
    public int $timeout   = 1800;
    public int $uniqueFor = 2400;

    public const RECEIVE = 'RECEIVE';
    public const INSPECT = 'INSPECT';
    public const DELIVER = 'DELIVER';

    public const RUNNING_STATUS = [self::RECEIVE => 'RECEIVING', self::INSPECT => 'INSPECTING', self::DELIVER => 'DELIVERING'];

    private const STANDARD   = 1;
    private const INSPECTION = 2;
    private const DIRECT     = 3;

    private ?string $current = null;

    public function __construct(public int $receiptId, public string $step = self::RECEIVE) {}

    public function uniqueId(): string
    {
        return (string) $this->receiptId;   // one job per session at a time
    }

    public function handle(StoreReceivingService $oracle): void
    {
        $r = $this->header();
        if (!$r) return;

        if ($r->status !== self::RUNNING_STATUS[$this->step]) {
            Log::warning("Store receipt {$this->receiptId}: step {$this->step} skipped, status is {$r->status}");
            return;
        }

        $this->updateHeader([
            'attempts'      => DB::raw('attempts + 1'),
            'started_at'    => $r->started_at ?? now(),
            'error_message' => null,
            'failed_step'   => null,
        ]);

        $this->current = $this->step;

        try {
            while (true) {
                $this->updateHeader(['status' => self::RUNNING_STATUS[$this->current], 'current_step' => $this->current]);
                $r = $this->header();

                match ($this->current) {
                    self::RECEIVE => $this->receive($r, $oracle),
                    self::INSPECT => $this->inspect($r, $oracle),
                    self::DELIVER => $this->deliver($r, $oracle),
                };

                // Receiving-only mode: stop after RECEIVE. Inspection / Deliver run after physical verification.
                if (!config('wms.auto_chain', false)) break;

                // Chain to the next step based on the status the step left behind
                $next = match ($this->header()->status) {
                    'RECEIVED'  => self::INSPECT,
                    'INSPECTED' => self::DELIVER,
                    default     => null,
                };
                if (!$next) break;
                $this->current = $next;
            }
        } catch (ReceiptNeedsReview $e) {
            $this->updateHeader(['status' => 'NEEDS_REVIEW', 'failed_step' => $this->current, 'error_message' => mb_substr($e->getMessage(), 0, 2000)]);
            Log::warning("Store receipt {$this->receiptId} needs review", ['step' => $this->current, 'e' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->updateHeader(['status' => 'FAILED', 'failed_step' => $this->current, 'error_message' => mb_substr($e->getMessage(), 0, 2000)]);
            Log::error("Store receipt {$this->receiptId} {$this->current} failed", ['e' => $e->getMessage()]);
        }
    }

    /* ================================================================== */
    /*  RECEIVE — one request for all lines                                */
    /* ================================================================== */

    private function receive(object $r, StoreReceivingService $oracle): void
    {
        $lines = $this->lines()->where('received_qty', '>', 0)->whereNull('receive_txn_id')->get();

        if ($lines->isNotEmpty()) {
            if (!$r->header_interface_id) {
                if ($r->receive_posted_at) {
                    throw new ReceiptNeedsReview(
                        "RECEIVE was sent earlier but Oracle's response was not saved. Check shipment {$r->shipment_number} in Oracle: "
                        . 'if a receipt exists, set header_interface_id and retry; if not, clear receive_posted_at and retry.'
                    );
                }

                $this->updateHeader(['receive_posted_at' => now()]);

                try {
                    $res = $oracle->postReceipt($this->receiptId, $this->receivePayload($r, $lines));
                } catch (RequestException $e) {
                    // 4xx = Oracle clearly rejected it and created nothing → safe to send again
                    if ($e->response->clientError()) $this->updateHeader(['receive_posted_at' => null]);
                    throw new \RuntimeException('RECEIVE rejected by Oracle: ' . mb_substr($e->response->body(), 0, 1500));
                }

                $this->updateHeader([
                    'header_interface_id' => $res['HeaderInterfaceId'] ?? null,
                    'receipt_number'      => $res['ReceiptNumber'] ?? null,
                    'receipt_header_id'   => $res['ReceiptHeaderId'] ?? null,
                ]);

                if (($res['ReturnStatus'] ?? '') !== 'SUCCESS') {
                    throw new \RuntimeException('RECEIVE failed: ' . (implode(' | ', $oracle->collectErrors($res)) ?: ($res['ReturnStatus'] ?? 'unknown status')));
                }

                $r = $this->header();
            }

            $txnIds = $oracle->receiveTransactionIds($this->receiptId, (int) $r->header_interface_id, $lines->count());

            foreach ($lines as $l) {
                $txn = $txnIds[$l->shipment_line_number] ?? null;
                if (!$txn) {
                    $this->failLine($l->id, "Line {$l->shipment_line_number}: RECEIVE transaction id not returned by Oracle");
                }

                $this->updateLine($l->id, [
                    'receive_txn_id' => $txn,
                    'status'         => (int) $l->routing_header_id === self::DIRECT ? 'DELIVERED' : 'RECEIVED',
                    'error_message'  => null,
                ]);
            }
        }

        $all             = $this->lines()->where('received_qty', '>', 0)->get();
        $needsInspection = $all->contains(fn ($l) => (int) $l->routing_header_id === self::INSPECTION && $l->status === 'RECEIVED');
        $needsDeliver    = $all->contains(fn ($l) => (int) $l->routing_header_id === self::STANDARD && $l->status === 'RECEIVED');

        $this->updateHeader([
            'status'       => $needsInspection ? 'RECEIVED' : ($needsDeliver ? 'INSPECTED' : 'COMPLETED'),
            'current_step' => null,
            'received_at'  => now(),
            'completed_at' => (!$needsInspection && !$needsDeliver) ? now() : null,
        ]);
    }

    private function receivePayload(object $r, $lines): array
    {
        $lots = $this->db()->table('store_receipt_line_lots')
            ->whereIn('store_receipt_line_id', $lines->pluck('id'))
            ->get()
            ->groupBy('store_receipt_line_id');

        return [
            'ReceiptSourceCode'  => $lines->first()->receipt_source_code,
            'OrganizationId'     => (int) $r->organization_id,
            'FromOrganizationId' => (int) $r->from_organization_id,
            'ShipmentNumber'     => $r->shipment_number,
            'EmployeeId'         => (int) $r->employee_id,
            'lines'              => $lines->map(function ($l) use ($r, $lots) {
                $row = [
                    'ReceiptSourceCode'     => $l->receipt_source_code,
                    'SourceDocumentCode'    => $l->source_document_code,
                    'TransactionType'       => 'RECEIVE',
                    'OrganizationId'        => (int) $r->organization_id,
                    'FromOrganizationId'    => (int) $r->from_organization_id,
                    'DocumentNumber'        => $r->shipment_number,              // shipment number, not TO number
                    'DocumentLineNumber'    => (int) $l->shipment_line_number,   // shipment line number
                    'TransferOrderHeaderId' => (int) $l->transfer_order_header_id,
                    'TransferOrderLineId'   => (int) $l->transfer_order_line_id,
                    'ItemNumber'            => $l->item_number,
                    'Quantity'              => (float) $l->received_qty,
                    'UOMCode'               => $l->uom_code,
                ];

                if ((int) $l->routing_header_id === self::DIRECT) {
                    $row['AutoTransactCode'] = 'DELIVER';
                    $row['Subinventory']     = $r->subinventory ?: config('wms.default_subinventory');
                    if ($r->locator) $row['Locator'] = $r->locator;
                }

                if ($l->lot_controlled) {
                    $row['lotItemLots'] = ($lots[$l->id] ?? collect())->map(fn ($lot) => [
                        'LotNumber'           => $lot->lot_number,
                        'TransactionQuantity' => (float) $lot->qty,
                    ])->values()->all();
                }

                return $row;
            })->values()->all(),
        ];
    }

    /* ================================================================== */
    /*  INSPECT — ACCEPT + REJECT                                          */
    /* ================================================================== */

    private function inspect(object $r, StoreReceivingService $oracle): void
    {
        $lines = $this->lines()
            ->where('routing_header_id', self::INSPECTION)
            ->whereNotNull('receive_txn_id')
            ->whereIn('status', ['RECEIVED', 'FAILED'])
            ->orderBy('shipment_line_number')
            ->get();

        // ACCEPT and REJECT both hang off the RECEIVE txn, so they are posted together
        $jobs = [];
        foreach ($lines as $l) {
            if ((float) $l->accepted_qty > 0 && !$l->accept_txn_id) {
                $jobs[] = ['ACCEPT', $l->id, 'accept_iface_id', 'accept_posted_at', 'accept_txn_id',
                    $this->txnPayload('ACCEPT', $r, $l, (int) $l->receive_txn_id, (float) $l->accepted_qty)];
            }
            if ((float) $l->rejected_qty > 0 && !$l->reject_txn_id) {
                $jobs[] = ['REJECT', $l->id, 'reject_iface_id', 'reject_posted_at', 'reject_txn_id',
                    $this->txnPayload('REJECT', $r, $l, (int) $l->receive_txn_id, (float) $l->rejected_qty)];
            }
        }

        $this->runBatch($oracle, $jobs);

        foreach ($lines as $l) {
            $this->updateLine($l->id, [
                'status'        => (float) $l->accepted_qty > 0 ? 'INSPECTED' : 'REJECTED',
                'error_message' => null,
            ]);
        }

        $needsDeliver = $this->lines()->where(function ($q) {
            $q->where(fn ($q) => $q->where('routing_header_id', self::INSPECTION)->where('status', 'INSPECTED'))
              ->orWhere(fn ($q) => $q->where('routing_header_id', self::STANDARD)->where('status', 'RECEIVED'));
        })->exists();

        $this->updateHeader([
            'status'       => $needsDeliver ? 'INSPECTED' : 'COMPLETED',
            'current_step' => null,
            'inspected_at' => now(),
            'completed_at' => $needsDeliver ? null : now(),
        ]);
    }

    /* ================================================================== */
    /*  DELIVER — store on-hand increases here                             */
    /* ================================================================== */

    private function deliver(object $r, StoreReceivingService $oracle): void
    {
        $lines = $this->lines()
            ->whereNull('deliver_txn_id')
            ->where(function ($q) {
                $q->where(fn ($q) => $q->where('routing_header_id', self::INSPECTION)->where('accepted_qty', '>', 0)->whereNotNull('accept_txn_id'))
                  ->orWhere(fn ($q) => $q->where('routing_header_id', self::STANDARD)->whereNotNull('receive_txn_id'));
            })
            ->whereIn('status', ['INSPECTED', 'RECEIVED', 'FAILED'])
            ->orderBy('shipment_line_number')
            ->get();

        $jobs = [];
        foreach ($lines as $l) {
            $inspection = (int) $l->routing_header_id === self::INSPECTION;
            $parent     = (int) ($inspection ? $l->accept_txn_id : $l->receive_txn_id);
            $qty        = (float) ($inspection ? $l->accepted_qty : $l->received_qty);

            $jobs[] = ['DELIVER', $l->id, 'deliver_iface_id', 'deliver_posted_at', 'deliver_txn_id',
                $this->txnPayload('DELIVER', $r, $l, $parent, $qty)];
        }

        $this->runBatch($oracle, $jobs);

        foreach ($lines as $l) {
            $this->updateLine($l->id, ['status' => 'DELIVERED', 'error_message' => null]);
        }

        $this->updateHeader([
            'status'       => 'COMPLETED',
            'current_step' => null,
            'delivered_at' => now(),
            'completed_at' => now(),
        ]);
    }

    /* ================================================================== */
    /*  Shared                                                             */
    /* ================================================================== */

    /**
     * $jobs = [[type, lineId, ifaceCol, postedCol, txnCol, payload], ...]
     * Phase 1: post every transaction that has no interface id yet.
     * Phase 2: poll each one until Oracle returns the real TransactionId.
     */
    private function runBatch(StoreReceivingService $oracle, array $jobs): void
    {
        foreach ($jobs as [$type, $lineId, $ifaceCol, $postedCol, , $payload]) {
            $l = $this->lineRow($lineId);
            if ($l->{$ifaceCol}) continue;

            if ($l->{$postedCol}) {
                throw new ReceiptNeedsReview(
                    "Line {$l->shipment_line_number}: {$type} was sent earlier but Oracle's response was not saved. "
                    . "Check Oracle, then set {$ifaceCol} (or clear {$postedCol} if nothing was created) and retry."
                );
            }

            $this->updateLine($lineId, [$postedCol => now()]);

            try {
                $res = $oracle->postTransaction($this->receiptId, $lineId, $type, $payload);
            } catch (RequestException $e) {
                if ($e->response->clientError()) $this->updateLine($lineId, [$postedCol => null]);
                $this->failLine($lineId, "Line {$l->shipment_line_number}: {$type} rejected by Oracle: " . mb_substr($e->response->body(), 0, 1500));
            }

            $iface = $res['InterfaceTransactionId'] ?? null;
            if (!$iface || ($res['ReturnStatus'] ?? '') !== 'SUCCESS') {
                $this->failLine($lineId, "Line {$l->shipment_line_number}: {$type} failed: " . (implode(' | ', $oracle->collectErrors($res)) ?: json_encode($res)));
            }
            $this->updateLine($lineId, [$ifaceCol => $iface]);
        }

        foreach ($jobs as [$type, $lineId, $ifaceCol, , $txnCol]) {
            $l = $this->lineRow($lineId);
            if ($l->{$txnCol}) continue;

            try {
                $txn = $oracle->waitForTransactionId($this->receiptId, $lineId, $type, (int) $l->{$ifaceCol});
            } catch (\Throwable $e) {
                $this->failLine($lineId, "Line {$l->shipment_line_number}: " . $e->getMessage());
            }
            $this->updateLine($lineId, [$txnCol => $txn]);
        }
    }

    /** Marks the line failed and stops the step (receipt goes FAILED; retry resumes from here) */
    private function failLine(int $lineId, string $message): never
    {
        $this->updateLine($lineId, ['status' => 'FAILED', 'error_message' => mb_substr($message, 0, 2000)]);
        throw new \RuntimeException($message);
    }

    private function txnPayload(string $type, object $r, object $l, int $parent, float $qty): array
    {
        $p = [
            'TransactionType'     => $type,
            'ParentTransactionId' => $parent,
            'ReceiptSourceCode'   => $l->receipt_source_code,
            'SourceDocumentCode'  => $l->source_document_code,
            'OrganizationId'      => (int) $r->organization_id,
            'DocumentNumber'      => $r->shipment_number,
            'DocumentLineNumber'  => (int) $l->shipment_line_number,
            'ItemNumber'          => $l->item_number,
            'Quantity'            => $qty,
            'UOMCode'             => $l->uom_code,
            'EmployeeId'          => (int) $r->employee_id,
            'CopyLotsAndSerialNumbersFromParentTransactionFlag' => true,
        ];

        if ($type === 'DELIVER') {
            $p['Subinventory'] = $r->subinventory;
            if ($r->locator) $p['Locator'] = $r->locator;
        }

        return $p;
    }

    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection(config('wms.receipt_connection', 'sqlsrv'));
    }

    private function header(): ?object
    {
        return $this->db()->table('store_receipts')->where('id', $this->receiptId)->first();
    }

    private function lines()
    {
        return $this->db()->table('store_receipt_lines')->where('store_receipt_id', $this->receiptId);
    }

    private function lineRow(int $id): object
    {
        return $this->db()->table('store_receipt_lines')->where('id', $id)->first();
    }

    private function updateHeader(array $data): void
    {
        $this->db()->table('store_receipts')->where('id', $this->receiptId)->update($data + ['updated_at' => now()]);
    }

    private function updateLine(int $id, array $data): void
    {
        $this->db()->table('store_receipt_lines')->where('id', $id)->update($data + ['updated_at' => now()]);
    }

    public function failed(\Throwable $e): void
    {
        // Worker timeout / crash — current step unknown in this fresh instance, fall back to the start step
        $r = $this->header();
        $this->updateHeader([
            'status'        => 'FAILED',
            'failed_step'   => $r?->current_step ?: $this->step,
            'error_message' => 'Background job stopped unexpectedly: ' . mb_substr($e->getMessage(), 0, 1900),
        ]);
    }
}