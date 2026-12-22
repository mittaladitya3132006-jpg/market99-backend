<?php

namespace App\Services\Oracle;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Inspection + Deliver — receiving page aur scanning page dono yahi use karte hain.
 *
 *   inspect(): RECEIVED → INSPECTED     accepted qty → ACCEPT, rejected qty → REJECT   (parent = RECEIVE txn)
 *   deliver(): INSPECTED → COMPLETED    accepted qty → DELIVER to subinventory/locator (parent = ACCEPT txn)
 *                                       Standard routing line: received qty → DELIVER (parent = RECEIVE txn)
 *
 * Har step ke baad Receiving Transaction Processor (ESS RcvTxnProcessorJob) submit hota hai,
 * uske complete hone ke baad TransactionIds line ke saamne save hoti hain.
 *
 * Retry safe: jo transaction Oracle ko ja chuka (interface id saved) wo dobara nahi jaata.
 * Response na aaye (timeout) → NEEDS_REVIEW, dobara auto nahi bhejta (duplicate se bachne ke liye).
 */
class StoreReceiptStepService
{
    private const EPS        = 0.0001;
    private const STANDARD   = 1;
    private const INSPECTION = 2;

    public function __construct(private StoreReceivingService $oracle) {}
        /* ================================================================== */
        /*  RECEIVE ke baad (background job)                                   */
        /* ================================================================== */

        /**
         * RECEIVE POST controller me ho chuka (status RECEIVING). Yahan: ESS → 60 sec → history se RECEIVE ids → RECEIVED.
         * Receipt Oracle me ban chuki hai, isliye IDs na milein to bhi RECEIVED (Inspection ke time dobara try hota hai).
         * Line Oracle me ERROR me atki ho to NEEDS_REVIEW (receipt dobara bhejna duplicate bana sakta hai).
         */
        public function afterReceive(int $id): void
        {
            $this->runProcessor($id, 'RECEIVE');

            $lineIds = $this->lines($id)->pluck('id');
            $missing = fn () => $this->db()->table('store_receipt_lines')->whereIn('id', $lineIds)
                ->where(fn ($q) => $q->whereNull('receive_txn_id')->orWhere('receive_txn_id', '>=', 300000000000000))->get();

            $this->waitSync($id, 'RECEIVE', fn () => $missing()->isEmpty(), 3);

            $errors = [];
            foreach ($missing() as $l) {
                if ($l->receive_iface_id && ($err = $this->oracle->interfaceError($id, $l->id, 'RECEIVE', (int) $l->receive_iface_id))) {
                    $errors[] = "Line {$l->shipment_line_number}: {$err}";
                    $this->updateLine($l->id, ['status' => 'FAILED', 'error_message' => mb_substr($err, 0, 2000)]);
                }
            }
            if ($errors) {
                $this->fail($id, 'RECEIVE', 'RECEIVE failed in Oracle — ' . implode(' | ', $errors), null, 'NEEDS_REVIEW');
            }

            $this->progress($id, null);
            $this->updateHeader($id, ['status' => 'RECEIVED', 'current_step' => null, 'failed_step' => null]);
        }

        /**
         * Job ke andar error. fail() ne status likh diya ho (FAILED / NEEDS_REVIEW) to sirf progress clear.
         * Warna: running status (step beech me mara) → FAILED; RECEIVE → RECEIVED (receipt Oracle me hai).
         */
        public function jobError(int $id, string $step, string $message): void
        {
            $r = $this->header($id);
            $this->progress($id, null);
            if (in_array($r->status, ['FAILED', 'NEEDS_REVIEW'], true)) return;

            $msg = mb_substr($message, 0, 2000);
            if ($step === 'RECEIVE') {
                $this->updateHeader($id, ['status' => 'RECEIVED', 'current_step' => null, 'error_message' => $msg]);
            } elseif (in_array($r->status, ['INSPECTING', 'DELIVERING'], true)) {
                $this->updateHeader($id, ['status' => 'FAILED', 'failed_step' => $step, 'current_step' => null, 'error_message' => $msg]);
            } else {
                // Lock se pehle ka error (status / validation) — status waisa hi, sirf message
                $this->updateHeader($id, ['error_message' => $msg]);
            }
            Log::error("Store receipt {$id} {$step} job: {$message}");
        }
    /* ================================================================== */
    /*  INSPECTION                                                         */
    /* ================================================================== */

    /**
     * @param array $input [line_id => ['accepted_qty' => 8, 'rejected_qty' => 1, 'reject_reason' => 'damaged']]
     *                     null = har inspection line poori received qty accept
     */
    public function inspect(int $id, ?array $input, ?int $user): array
    {
        $r = $this->header($id);
        $this->assertStatus($r, 'RECEIVED', 'INSPECT');
        if (!$r->header_interface_id) throw new StoreStepException('Oracle receipt reference (header_interface_id) is missing', 409);

        set_time_limit(600);

        $lines = $this->lines($id)->where('routing_header_id', self::INSPECTION)->get()->keyBy('id');

        // Koi inspection line nahi (sab Standard routing) → seedha INSPECTED
        if ($lines->isEmpty()) {
            $this->finishInspect($r);
            return ['message' => 'No lines need inspection'];
        }

        $input ??= $lines->mapWithKeys(fn ($l) => [$l->id => [
            'accepted_qty'  => $l->accept_iface_id ? $l->accepted_qty : $l->received_qty,
            'rejected_qty'  => $l->reject_iface_id ? $l->rejected_qty : 0,
            'reject_reason' => $l->reject_reason,
        ]])->all();

        $errors = [];
        foreach ($lines as $l) {
            $in = $input[$l->id] ?? null;
            if (!$in) { $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): accept / reject qty missing"; continue; }

            $acc = round((float) $in['accepted_qty'], 4);
            $rej = round((float) $in['rejected_qty'], 4);
            if (abs($acc + $rej - $l->received_qty) > self::EPS) {
                $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): accepted ({$acc}) + rejected ({$rej}) must equal received ({$l->received_qty})";
            }
            if ($rej > self::EPS && !trim((string) ($in['reject_reason'] ?? ''))) {
                $errors[] = "Line {$l->shipment_line_number} ({$l->item_number}): reject reason is required";
            }
            if ($l->accept_iface_id && abs($acc - (float) $l->accepted_qty) > self::EPS) {
                $errors[] = "Line {$l->shipment_line_number}: ACCEPT already sent to Oracle with qty {$l->accepted_qty}, cannot change it";
            }
            if ($l->reject_iface_id && abs($rej - (float) $l->rejected_qty) > self::EPS) {
                $errors[] = "Line {$l->shipment_line_number}: REJECT already sent to Oracle with qty {$l->rejected_qty}, cannot change it";
            }
        }
        if ($errors) throw new StoreStepException('Inspection data is not valid', 422, $errors);

        $this->lock($id, 'RECEIVED', 'INSPECT', 'INSPECTING', ['inspected_by' => $user]);

        foreach ($lines as $l) {
            $in = $input[$l->id];
            $this->updateLine($l->id, [
                'accepted_qty'  => round((float) $in['accepted_qty'], 4),
                'rejected_qty'  => round((float) $in['rejected_qty'], 4) ?: null,
                'reject_reason' => (float) $in['rejected_qty'] > 0 ? mb_substr(trim((string) $in['reject_reason']), 0, 240) : null,
                'error_message' => null,
            ]);
        }

        // 1. RECEIVE transaction ids (parent). Oracle RECEIVE async process karta hai → thoda wait
        $this->ensureReceiveTxnIds($r, $lines->filter(fn ($l) => !$l->receive_txn_id || (int) $l->receive_txn_id >= 300000000000000), 'INSPECT');

        // 2. ACCEPT / REJECT post
        $posted = [];
        foreach ($lines as $l) {
            $l = $this->lineRow($l->id);
            foreach ([['ACCEPT', 'accepted_qty', 'accept_iface_id', 'accept_posted_at'],
                      ['REJECT', 'rejected_qty', 'reject_iface_id', 'reject_posted_at']] as [$type, $qtyCol, $ifaceCol, $postedCol]) {
                $qty = (float) $l->{$qtyCol};
                if ($qty <= self::EPS || $l->{$ifaceCol}) continue;

                $iface    = $this->post($r, $l, $type, $ifaceCol, $postedCol, $this->txnPayload($type, $r, $l, (int) $l->receive_txn_id, $qty), 'INSPECT');
                $posted[] = [$type, $l->id, $l->shipment_line_number, $iface];
            }
        }

        // 3. Receiving Transaction Processor (ESS) → ACCEPT / REJECT process
        if ($posted) $this->runProcessor($id, 'INSPECT');

        // 4. ACCEPT / REJECT TransactionId (DELIVER ka parent) — receivingTransactionsHistory se.
        //    Abhi na mile to theek — deliver() me dobara try hoga. Oracle error ho to yahin fail.
        if ($posted) {
            $colOf = fn ($type) => $type === 'ACCEPT' ? 'accept_txn_id' : 'reject_txn_id';
            $this->waitSync($id, 'INSPECT', fn () => collect($posted)->every(
                fn ($p) => $this->lineRow($p[1])->{$colOf($p[0])}
            ));
            foreach ($posted as [$type, $lineId, $lineNo, $iface]) {
                if ($this->lineRow($lineId)->{$colOf($type)}) continue;
                if ($err = $this->oracle->interfaceError($id, $lineId, 'INSPECT', $iface)) {
                    $this->fail($id, 'INSPECT', "Line {$lineNo}: {$type} failed in Oracle: {$err}", $lineId);
                }
            }
        }

        foreach ($this->lines($id)->where('routing_header_id', self::INSPECTION)->get() as $l) {
            $this->updateLine($l->id, ['status' => (float) $l->accepted_qty > self::EPS ? 'INSPECTED' : 'REJECTED']);
        }

        $this->finishInspect($r);
        return ['message' => "Inspection done for shipment {$r->shipment_number}"];
    }

    private function finishInspect(object $r): void
    {
        $this->progress($r->id, null);
        $this->updateHeader($r->id, [
            'status'       => 'INSPECTED',
            'current_step' => null,
            'failed_step'  => null,
            'inspected_at' => now(),
            // DELIVER ke liye store default (B2C stock reduction wala)
            'subinventory' => $r->subinventory ?: config('wms.default_subinventory'),
            'locator'      => $r->locator ?: config('wms.default_locator'),
        ]);
    }

    /* ================================================================== */
    /*  DELIVER (putaway → store on-hand)                                  */
    /* ================================================================== */

    public function deliver(int $id, ?int $user, ?string $subinventory = null, ?string $locator = null): array
    {
        $r = $this->header($id);
        $this->assertStatus($r, 'INSPECTED', 'DELIVER');

        $subinv  = $subinventory ?: $r->subinventory ?: config('wms.default_subinventory');
        $locator = $locator ?: $r->locator ?: config('wms.default_locator');
        if (!$subinv) throw new StoreStepException('Subinventory is not configured (WMS_DEFAULT_SUBINVENTORY)', 422);

        set_time_limit(600);

        $lines = $this->lines($id)->whereNull('deliver_txn_id')->where(function ($q) {
            $q->where(fn ($q) => $q->where('routing_header_id', self::INSPECTION)->where('accepted_qty', '>', 0))
              ->orWhere('routing_header_id', self::STANDARD);
        })->get();

        $this->lock($id, 'INSPECTED', 'DELIVER', 'DELIVERING', [
            'delivered_by' => $user, 'subinventory' => $subinv, 'locator' => $locator,
        ]);
        $r = $this->header($id);

        // Parent ids: Inspection → ACCEPT txn, Standard → RECEIVE txn
        $this->ensureReceiveTxnIds($r, $lines->filter(fn ($l) => (int) $l->routing_header_id === self::STANDARD && (!$l->receive_txn_id || (int) $l->receive_txn_id >= 300000000000000)), 'DELIVER');
        $needAccept = $lines->filter(fn ($l) => (int) $l->routing_header_id === self::INSPECTION && !$l->accept_txn_id);
        foreach ($needAccept as $l) {
            if (!$l->accept_iface_id) $this->fail($id, 'DELIVER', "Line {$l->shipment_line_number}: ACCEPT was never sent — run inspection first", $l->id);
        }
        if ($needAccept->isNotEmpty()) {
            $ok = fn () => $needAccept->every(fn ($l) => $this->lineRow($l->id)->accept_txn_id);
            if (!$this->waitSync($id, 'DELIVER', $ok, 2)) {
                // ACCEPT abhi interface me pada hai → processor ek baar aur chalao
                $this->runProcessor($id, 'INSPECT');
                $this->waitSync($id, 'DELIVER', $ok);
            }
            foreach ($needAccept as $l) {
                if ($this->lineRow($l->id)->accept_txn_id) continue;
                $err = $this->oracle->interfaceError($id, $l->id, 'DELIVER', (int) $l->accept_iface_id);
                $this->fail($id, 'DELIVER', $err
                    ? "Line {$l->shipment_line_number}: ACCEPT failed in Oracle: {$err}"
                    : "Line {$l->shipment_line_number}: ACCEPT is still processing in Oracle — retry Deliver in a minute", $l->id);
            }
        }

        $posted = [];
        foreach ($lines as $l) {
            $l = $this->lineRow($l->id);
            if ($l->deliver_iface_id) { $posted[] = [$l->id, $l->shipment_line_number, (int) $l->deliver_iface_id]; continue; }

            $insp   = (int) $l->routing_header_id === self::INSPECTION;
            $parent = (int) ($insp ? $l->accept_txn_id : $l->receive_txn_id);
            $qty    = (float) ($insp ? $l->accepted_qty : $l->received_qty);

            $payload = $this->txnPayload('DELIVER', $r, $l, $parent, $qty) + array_filter([
                'Subinventory' => $r->subinventory,
                'Locator'      => $r->locator,
            ]);

            $iface    = $this->post($r, $l, 'DELIVER', 'deliver_iface_id', 'deliver_posted_at', $payload, 'DELIVER');
            $posted[] = [$l->id, $l->shipment_line_number, $iface];
        }

        // Receiving Transaction Processor (ESS) → DELIVER process (yahin store on-hand badhta hai)
        if ($posted) $this->runProcessor($id, 'DELIVER');

        if ($posted) {
            $this->waitSync($id, 'DELIVER', fn () => collect($posted)->every(fn ($p) => $this->lineRow($p[0])->deliver_txn_id));
        }
        foreach ($posted as [$lineId, $lineNo, $iface]) {
            if (!$this->lineRow($lineId)->deliver_txn_id
                && ($err = $this->oracle->interfaceError($id, $lineId, 'DELIVER', $iface))) {
                $this->fail($id, 'DELIVER', "Line {$lineNo}: DELIVER failed in Oracle: {$err}", $lineId);
            }
            $this->updateLine($lineId, ['status' => 'DELIVERED']);
        }

        $this->progress($id, null);
        $this->updateHeader($id, [
            'status' => 'COMPLETED', 'current_step' => null, 'failed_step' => null,
            'delivered_at' => now(), 'completed_at' => now(),
        ]);

        return ['message' => "Delivered to {$r->subinventory}" . ($r->locator ? " / {$r->locator}" : '') . " for shipment {$r->shipment_number}"];
    }

    /* ================================================================== */
    /*  Shared                                                             */
    /* ================================================================== */

    /**
     * RECEIVE TransactionId (ACCEPT / Standard DELIVER ka parent) — receivingTransactionsHistory se.
     * Na mile to RECEIVE processor ek baar aur chala ke dobara try.
     */
    private function ensureReceiveTxnIds(object $r, $missing, string $step): void
    {
        if ($missing->isEmpty()) return;

        $ok = fn () => $missing->every(fn ($l) => $this->lineRow($l->id)->receive_txn_id);
        if ($this->waitSync($r->id, $step, $ok, 2)) return;

        // Lines abhi interface me PENDING ho sakti hain → processor ek baar aur
        $this->runProcessor($r->id, 'RECEIVE');
        if ($this->waitSync($r->id, $step, $ok)) return;

        $still = $missing->filter(fn ($l) => !$this->lineRow($l->id)->receive_txn_id);
        foreach ($still as $l) {
            if ($l->receive_iface_id && ($err = $this->oracle->interfaceError($r->id, $l->id, $step, (int) $l->receive_iface_id))) {
                $this->fail($r->id, $step, "Line {$l->shipment_line_number}: RECEIVE failed in Oracle: {$err}", $l->id);
            }
        }
        $this->fail($r->id, $step, 'RECEIVE transaction id not found in receiving history for line(s) '
            . $still->pluck('shipment_line_number')->implode(', ') . ' — retry in a minute');
    }

    /**
     * receivingTransactionsHistory (shipment number) se har line ki TransactionIds DB me bharo.
     *   RECEIVE  → ShipmentLineId se match (partial receipt ho to latest, jo kisi aur line ko na mila ho)
     *   ACCEPT / REJECT → ParentTransactionId = receive_txn_id
     *   DELIVER  → ParentTransactionId = accept_txn_id (Inspection) / receive_txn_id (Standard)
     * Sirf khaali columns bharta hai. Receipt number / header id bhi (agar khaali).
     */
    public function syncTxnIds(int $id, string $step): void
    {
        $r = $this->header($id);

        try {
            $hist = collect($this->oracle->transactionHistory($id, $r->shipment_number, (int) $r->organization_id, $step));
        } catch (\Throwable $e) {
            Log::warning("Store receipt {$id}: {$step} transaction history failed: {$e->getMessage()}");
            return;
        }
        if ($hist->isEmpty()) return;

        $byType = fn (string $type) => $hist->filter(fn ($t) => strtoupper($t['TransactionTypeCode'] ?? '') === $type);
        $childOf = fn (string $type, int $parent) => $byType($type)
            ->filter(fn ($t) => (int) ($t['ParentTransactionId'] ?? 0) === $parent)
            ->sortByDesc('TransactionId')->first();

        $lines = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)
            ->where('received_qty', '>', 0)->orderBy('shipment_line_number')->get();

        // Doosre receipts / lines ko already mile RECEIVE ids dobara nahi dene
        $used = $this->db()->table('store_receipt_lines')->whereNotNull('receive_txn_id')
            ->whereIn('shipment_line_id', $lines->pluck('shipment_line_id'))
            ->pluck('receive_txn_id')->map(fn ($v) => (int) $v)->all();

        $receiptNo = null;
        foreach ($lines as $l) {
            $upd  = [];
            // Interface-range value (3000000…) asli TransactionId nahi — galat hai, history se dobara bharo
            $valid = fn ($v) => $v && (int) $v < 300000000000000;
            $recv  = $valid($l->receive_txn_id) ? (int) $l->receive_txn_id : null;

            if (!$recv) {
                $t = $byType('RECEIVE')
                    ->filter(fn ($t) => (int) ($t['ShipmentLineId'] ?? 0) === (int) $l->shipment_line_id
                        && !in_array((int) $t['TransactionId'], $used, true))
                    ->sortByDesc('TransactionId')->first();
                if ($t) {
                    $recv = (int) $t['TransactionId'];
                    $upd['receive_txn_id'] = $recv;
                    $used[] = $recv;
                    $receiptNo ??= $t['ReceiptNumber'] ?? null;
                }
            }

            $accept = $valid($l->accept_txn_id) ? (int) $l->accept_txn_id : null;
            if ($recv && !$accept && $l->accept_iface_id && ($t = $childOf('ACCEPT', $recv))) {
                $accept = (int) $t['TransactionId'];
                $upd['accept_txn_id'] = $accept;
            }
            if ($recv && !$l->reject_txn_id && $l->reject_iface_id && ($t = $childOf('REJECT', $recv))) {
                $upd['reject_txn_id'] = (int) $t['TransactionId'];
            }

            $parent = (int) $l->routing_header_id === self::INSPECTION ? $accept : $recv;
            if ($parent && !$l->deliver_txn_id && $l->deliver_iface_id && ($t = $childOf('DELIVER', $parent))) {
                $upd['deliver_txn_id'] = (int) $t['TransactionId'];
            }

            if ($upd) $this->updateLine($l->id, $upd);
        }

        if (!$r->receipt_number && $receiptNo) {
            $this->updateHeader($id, ['receipt_number' => $receiptNo]);
        }
    }

    /** History sync karo jab tak $done() true na ho (ESS ke baad history me aane me kuch second lagte hain) */
    private function waitSync(int $id, string $step, callable $done, int $tries = 4): bool
    {
        for ($i = 0; $i < $tries; $i++) {
            if ($i > 0) sleep(5);
            $this->progress($id, 'SYNC', 'Reading transaction IDs from Oracle' . ($i ? ' (retry ' . $i . ')' : ''));
            $this->syncTxnIds($id, $step);
            if ($done()) return true;
        }
        return false;
    }

    /**
     * Receiving Transaction Processor (ESS) submit + wait. Request id / status header par save.
     * ERROR ho to bhi aage badhte hain — har line ka asli result TransactionId poll se pata chalta hai.
     */
    private function runProcessor(int $id, string $step): string
    {
        $col = strtolower($step);   // receive / inspect / deliver
        try {
            $this->progress($id, 'ESS_SUBMIT', 'Submitting Receiving Transaction Processor');
            $reqId = $this->oracle->submitRcvProcessor($id, $step);
            $this->updateHeader($id, ["{$col}_ess_id" => $reqId, "{$col}_ess_status" => 'SUBMITTED']);

            $status = $this->oracle->waitEssJob($id, $reqId, $step, 20,
                fn ($phase, $note, $secs) => $this->progress($id, $phase, $note, $secs));
        } catch (\Throwable $e) {
            Log::warning("Store receipt {$id}: {$step} ESS job failed: {$e->getMessage()}");
            $status = 'SUBMIT_FAILED';
        }

        $this->updateHeader($id, ["{$col}_ess_status" => $status]);
        $this->progress($id, 'SYNC', 'Reading transaction IDs from Oracle');
        return $status;
    }

    /** POST ek transaction; returns InterfaceTransactionId */
    private function post(object $r, object $l, string $type, string $ifaceCol, string $postedCol, array $payload, string $step): int
    {
        if ($l->{$postedCol}) {
            $this->fail($r->id, $step, "Line {$l->shipment_line_number}: {$type} was sent earlier but no response was saved. Check Oracle before retrying.", $l->id, 'NEEDS_REVIEW');
        }

        $this->updateLine($l->id, [$postedCol => now()]);
        $this->progress($r->id, 'POSTING', "Sending {$type} — line {$l->shipment_line_number}");

        try {
            $res = $this->oracle->postTransaction($r->id, $l->id, $type, $payload);
        } catch (ConnectionException) {
            $this->fail($r->id, $step, "Line {$l->shipment_line_number}: no response from Oracle for {$type}. Check Oracle before retrying.", $l->id, 'NEEDS_REVIEW');
        } catch (RequestException $e) {
            $this->updateLine($l->id, [$postedCol => null]);   // 4xx: Oracle ne kuch nahi banaya
            $this->fail($r->id, $step, "Line {$l->shipment_line_number}: Oracle rejected {$type}: " . mb_substr($e->response->body(), 0, 1200), $l->id);
        }

        $iface = $res['InterfaceTransactionId'] ?? null;
        if (!$iface || ($res['ReturnStatus'] ?? '') !== 'SUCCESS') {
            // Oracle ne turant reject kiya → kuch process nahi hua, retry allowed (posted_at clear)
            $this->updateLine($l->id, [$postedCol => null]);

            // Asli wajah response me nahi, line ke processingErrors me hoti hai
            $msg = implode(' | ', $this->oracle->collectErrors($res))
                ?: ($iface ? $this->oracle->interfaceError($r->id, $l->id, $step, (int) $iface) : null)
                ?: ($res['ReturnMessage'] ?? null)
                ?: ($res['ReturnStatus'] ?? 'unknown status');
            $this->fail($r->id, $step, "Line {$l->shipment_line_number}: {$type} failed: {$msg}", $l->id);
        }

        $this->updateLine($l->id, [$ifaceCol => $iface]);
        return (int) $iface;
    }

    private function txnPayload(string $type, object $r, object $l, int $parent, float $qty): array
    {
        // Interface ids (3000000…) kabhi parent nahi hote — galat data ho to Oracle ko bhejne se pehle hi roko
        if ($parent <= 0 || $parent >= 300000000000000) {
            $this->fail($r->id, $type === 'DELIVER' ? 'DELIVER' : 'INSPECT',
                "Line {$l->shipment_line_number}: invalid parent transaction id {$parent} — retry to re-read it from Oracle history", $l->id);
        }

        return [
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
    }

    private function assertStatus(object $r, string $ready, string $step): void
    {
        $retry = $r->status === 'FAILED' && $r->failed_step === $step;
        if ($r->status !== $ready && !$retry) {
            throw new StoreStepException("Shipment {$r->shipment_number} status is {$r->status}" .
                ($r->status === 'FAILED' ? " (failed at {$r->failed_step})" : '') . " — cannot run {$step} now", 409);
        }
    }

    /** Double submit guard: ready / failed-at-this-step → running */
    private function lock(int $id, string $ready, string $step, string $running, array $extra): void
    {
        $ok = $this->db()->table('store_receipts')->where('id', $id)
            ->where(fn ($q) => $q->where('status', $ready)->orWhere(fn ($q) => $q->where('status', 'FAILED')->where('failed_step', $step)))
            ->update(['status' => $running, 'current_step' => $step, 'error_message' => null, 'updated_at' => now()] + $extra);
        if (!$ok) throw new StoreStepException("{$step} is already running for this shipment", 409);
    }

    private function fail(int $id, string $step, string $message, ?int $lineId = null, string $status = 'FAILED'): never
    {
        Log::error("Store receipt {$id} {$step}: {$message}");
        $this->progress($id, null);
        if ($lineId) $this->updateLine($lineId, ['status' => 'FAILED', 'error_message' => mb_substr($message, 0, 2000)]);
        $this->updateHeader($id, [
            'status' => $status, 'failed_step' => $step, 'current_step' => null, 'error_message' => mb_substr($message, 0, 2000),
        ]);
        throw new StoreStepException($message, $status === 'NEEDS_REVIEW' ? 504 : 502);
    }

    /**
     * UI progress: abhi kya chal raha hai (frontend har 3 sec padhta hai).
     * $seconds diya ho to progress_until = ab + seconds (countdown). $phase null = clear.
     */
    public function progress(int $id, ?string $phase, ?string $note = null, ?int $seconds = null): void
    {
        $this->db()->table('store_receipts')->where('id', $id)->update([
            'progress_phase' => $phase,
            'progress_note'  => $note ? mb_substr($note, 0, 200) : null,
            'progress_until' => $seconds ? now()->addSeconds($seconds) : null,
            'progress_at'    => now(),
        ]);
    }

    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection(config('wms.receipt_connection', 'sqlsrv'));
    }

    private function header(int $id): object
    {
        $r = $this->db()->table('store_receipts')->where('id', $id)->first();
        if (!$r) throw new StoreStepException('Shipment not found', 404);
        return $r;
    }

    private function lines(int $id)
    {
        return $this->db()->table('store_receipt_lines')->where('store_receipt_id', $id)
            ->where('received_qty', '>', 0)->orderBy('shipment_line_number');
    }

    private function lineRow(int $id): object
    {
        return $this->db()->table('store_receipt_lines')->where('id', $id)->first();
    }

    private function updateLine(int $id, array $data): void
    {
        $this->db()->table('store_receipt_lines')->where('id', $id)->update($data + ['updated_at' => now()]);
    }

    private function updateHeader(int $id, array $data): void
    {
        $this->db()->table('store_receipts')->where('id', $id)->update($data + ['updated_at' => now()]);
    }
}