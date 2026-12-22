<?php

namespace App\Services;

use App\Models\BillModification;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BillModificationService
{
    // If a bill in sync_status 2/3 already holds an ERP order/invoice number, editing + re-sync
    // would create a duplicate document in ERP. Set to false only if you handle that elsewhere.
    private const BLOCK_IF_ERP_DOC_EXISTS = true;

    private const STALE_LOCK_MINUTES = 15;

    // Item master (central DB). Change to 'cpdb.dbo.m99itemmaster' etc. if it lives elsewhere.
    private const ITEM_MASTER_TABLE  = 'm99itemmaster';
    private const ITEM_MASTER_COLUMN = 'itemCode';

    // A payment row with any of these filled = real digital money moved. Never editable.
    private const PAYMENT_LOCK_COLUMNS = [
        'rrn', 'auth_code', 'card_last4', 'upi_vpa',
        'paytm_merchant_txn_id', 'paytm_order_id', 'paytm_rrn',
    ];

    private const LINE_TEXT_COLS = ['item_code', 'item_name', 'print_desc', 'scheme_code', 'schm_type', 'group_name'];

    private const HEAD_LIST_COLUMNS = [
        'id', 'invoice_no', 'branch_code', 'terminal_code', 'customer_id',
        'total_qty', 'total_amount', 'total_discount', 'total_tax', 'round_off',
        'pos_bill_saved_at', 'gst_number', 'tender_mode', 'doc_type',
        'sync_status', 'sync_retry', 'sync_error', 'last_sync_at',
        'erp_order_no', 'erp_invoice_no', 'cn_status',
    ];

    // Heavy nvarchar(max) response blobs are intentionally excluded
    private const HEAD_COLUMNS = [
        'id', 'invoice_no', 'branch_code', 'terminal_code', 'financial_year', 'fin_year', 'fy_code',
        'month_range', 'hour_range', 'customer_id', 'total_qty', 'total_amount', 'total_discount',
        'total_tax', 'taxable_amount', 'tax_amount', 'round_off', 'total_sgst', 'total_cgst',
        'total_igst', 'sku_count', 'pos_bill_saved_at', 'tax_region', 'gst_number', 'gst_address',
        'gst_mobile', 'gst_email', 'ref_invoice_no', 'cn_status', 'doc_type', 'tender_mode',
        'sync_status', 'sync_retry', 'sync_error', 'sync_locked', 'sync_locked_at', 'last_sync_at',
        'erp_order_no', 'erp_invoice_no',
    ];

    /* ------------------------------------------------------------------ */
    /*  READ                                                               */
    /* ------------------------------------------------------------------ */

    public static function currentFy(): string
    {
        $now = now();
        $start = $now->month >= 4 ? $now->year : $now->year - 1;
        return $start . ($start + 1);
    }

    /** Any bill, any sync_status is searchable/viewable. */
    public function search(array $f)
    {
        $fy = $f['fy'] ?? self::currentFy();
        $t  = BillModification::fyTables($fy);

        $q = DB::table($t['head'])->select(self::HEAD_LIST_COLUMNS);

        foreach (['branch_code', 'terminal_code'] as $col) {
            if (!empty($f[$col])) {
                $q->where($col, $f[$col]);
            }
        }
        if (!empty($f['invoice_no'])) {
            $q->where('invoice_no', 'like', '%' . trim($f['invoice_no']) . '%');
        }
        if (isset($f['sync_status']) && $f['sync_status'] !== '') {
            $q->where('sync_status', (int) $f['sync_status']);
        }
        if (!empty($f['modifiable_only'])) {
            $q->whereIn('sync_status', BillModification::MODIFIABLE_SYNC_STATUS);
        }
        // Format without milliseconds: SQL Server datetime rounds .999 up to the next day
        if (!empty($f['date_from'])) {
            $q->where('pos_bill_saved_at', '>=', Carbon::parse($f['date_from'])->startOfDay()->format('Y-m-d H:i:s'));
        }
        if (!empty($f['date_to'])) {
            $q->where('pos_bill_saved_at', '<=', Carbon::parse($f['date_to'])->endOfDay()->format('Y-m-d H:i:s'));
        }

        $perPage = min(max((int) ($f['per_page'] ?? 25), 1), 100);

        return $q->orderByDesc('id')->paginate($perPage)->through(function ($row) {
            $row->modifiable = BillModification::isModifiableStatus($row->sync_status);
            return $row;
        });
    }

    public function show(string $fy, int $headId): array
    {
        $t    = BillModification::fyTables($fy);
        $head = DB::table($t['head'])->select(self::HEAD_COLUMNS)->where('id', $headId)->first();
        if (!$head) {
            throw new \DomainException('Bill not found.', 404);
        }

        $lines = $this->scoped($t['trans'], $head)->orderBy('id')->get()->map(function ($l) {
            $l->has_scheme = trim((string) $l->scheme_code) !== '';
            return $l;
        });

        $payments = $this->scoped($t['mpm'], $head)->orderBy('id')->get()->map(function ($p) {
            $p->locked = $this->paymentLocked($p);
            return $p;
        });

        $history = BillModification::where('fy', $fy)->where('head_id', $headId)
            ->orderByDesc('id')
            ->get(['id', 'action', 'reason', 'requested_by', 'status', 'sync_status_before', 'sync_status_after', 'created_at']);

        $block = $this->blockReason($head);

        return [
            'head'         => $head,
            'lines'        => $lines,
            'payments'     => $payments,
            'history'      => $history,
            'modifiable'   => $block === null,
            'block_reason' => $block,
        ];
    }

    /* ------------------------------------------------------------------ */
    /*  WRITE                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Edit existing lines (any line field) or remove a line.
     * Each change row: ['id'=>1, ...fields sent by the UI...] or ['id'=>2,'remove'=>true].
     * Only keys that are present are treated as edits (array_key_exists).
     *
     * Auto fields (subtotal, taxable, tax, sgst, cgst, igst, saleable_qty):
     *  - recalculated when qty / rate / discount / tax_percent change
     *  - kept as stored when only text/other fields change (POS line rounding is not disturbed)
     *  - used as sent when the user overrides them manually
     */
    public function editItems(string $fy, int $headId, array $changes, ?array $payments, string $reason, int $userId): array
    {
        $reason = $this->cleanReason($reason);
        $t      = BillModification::fyTables($fy);
        if (empty($changes)) {
            throw new \DomainException('No line changes supplied.');
        }

        $audit = DB::transaction(function () use ($t, $fy, $headId, $changes, $payments, $reason, $userId) {
            $head    = $this->lockHead($t, $headId);
            $lines   = $this->scoped($t['trans'], $head)->orderBy('id')->get()->keyBy('id');
            $payRows = $this->scoped($t['mpm'], $head)->orderBy('id')->get();
            $before  = $this->snapshot($head, $lines->values(), $payRows);
            $isIgst  = (float) $head->total_igst > 0;

            $updates = [];   // id => columns to write
            $finals  = [];   // id => values used for head totals
            $remove  = [];
            $seen    = [];

            foreach ($changes as $c) {
                $id   = (int) ($c['id'] ?? 0);
                $line = $lines->get($id);
                if (!$line) {
                    throw new \DomainException("Line {$id} does not belong to this bill.");
                }
                if (isset($seen[$id])) {
                    throw new \DomainException("Line {$id} was sent more than once.");
                }
                $seen[$id] = true;

                if (!empty($c['remove'])) {
                    $remove[] = $id;
                    continue;
                }

                [$cols, $final] = $this->resolveLine($line, $c, $isIgst);
                if (!$cols) {
                    continue; // nothing actually changed on this line
                }

                if (isset($cols['item_code']) && !$this->itemExists($cols['item_code'])) {
                    throw new \DomainException("Line {$id}: item code {$cols['item_code']} was not found in the item master.");
                }

                $updates[$id] = $cols;
                $finals[$id]  = $final;
            }

            if (empty($updates) && empty($remove)) {
                throw new \DomainException('Nothing changed.');
            }
            if ($lines->count() - count($remove) < 1) {
                throw new \DomainException('A bill must keep at least one line. Use Cancel to void the whole bill.');
            }

            foreach ($updates as $id => $cols) {
                DB::table($t['trans'])->where('id', $id)->update($cols + ['updated_at' => now()]);
            }
            if ($remove) {
                DB::table($t['trans'])->whereIn('id', $remove)->delete();
            }

            // Rebuild head totals from the final set of lines
            $rows = [];
            foreach ($lines as $id => $l) {
                if (in_array($id, $remove, true)) {
                    continue;
                }
                $rows[] = $finals[$id] ?? [
                    'item_code'      => trim((string) $l->item_code),
                    'qty'            => (float) $l->qty,
                    'discount'       => (float) $l->discount,
                    'taxable_amount' => (float) $l->taxable_amount,
                    'tax_amount'     => (float) $l->tax_amount,
                    'sgst_amount'    => (float) $l->sgst_amount,
                    'cgst_amount'    => (float) $l->cgst_amount,
                    'igst_amount'    => (float) $l->igst_amount,
                ];
            }

            $sum = fn(string $k) => round(array_sum(array_column($rows, $k)), 2);

            // Head semantics (verified on live data): taxable + tax = gross; total_amount = gross + round_off = amount paid
            $gross    = round($sum('taxable_amount') + $sum('tax_amount'), 2);
            $net      = round($gross, 0);
            $roundOff = round($net - $gross, 2);

            DB::table($t['head'])->where('id', $headId)->update([
                'total_qty'      => round(array_sum(array_column($rows, 'qty')), 3),
                'sku_count'      => count(array_unique(array_column($rows, 'item_code'))),
                'total_discount' => $sum('discount'),
                'total_amount'   => $net,
                'round_off'      => $roundOff,
                'taxable_amount' => $sum('taxable_amount'),
                'tax_amount'     => $sum('tax_amount'),
                'total_tax'      => $sum('tax_amount'),
                'total_sgst'     => $sum('sgst_amount'),
                'total_cgst'     => $sum('cgst_amount'),
                'total_igst'     => $sum('igst_amount'),
                'updated_at'     => now(),
            ]);

            if ($payments !== null) {
                $this->applyPayments($t, $head, $payRows, $payments);
            }
            $this->assertPaymentsMatch($t, $head, $net);

            $this->resetSync($t, $headId);

            $after = $this->snapshot(
                DB::table($t['head'])->select(self::HEAD_COLUMNS)->where('id', $headId)->first(),
                $this->scoped($t['trans'], $head)->orderBy('id')->get(),
                $this->scoped($t['mpm'], $head)->orderBy('id')->get()
            );

            return $this->audit($fy, $head, BillModification::ACTION_EDIT_ITEMS, $reason, $before, $after, 0, $userId);
        });

        return ['modification_id' => $audit->id, 'stock_adjust_needed' => true] + $this->show($fy, $headId);
    }

    /**
     * Customer / GST detail edit.
     * $data keys allowed: customer_id, gst_number, gst_address, gst_mobile, gst_email
     */
    public function editCustomer(string $fy, int $headId, array $data, string $reason, int $userId): array
    {
        $reason = $this->cleanReason($reason);
        $t      = BillModification::fyTables($fy);
        $data   = Arr::only($data, ['customer_id', 'gst_number', 'gst_address', 'gst_mobile', 'gst_email']);

        foreach (['gst_number', 'gst_address', 'gst_mobile', 'gst_email'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = trim((string) $data[$k]);
            }
        }
        if (isset($data['gst_number'])) {
            $data['gst_number'] = strtoupper($data['gst_number']);
            if ($data['gst_number'] !== '' && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $data['gst_number'])) {
                throw new \DomainException('Invalid GSTIN format.');
            }
        }
        if (!empty($data['gst_mobile']) && !preg_match('/^[0-9+\-\s]{7,15}$/', $data['gst_mobile'])) {
            throw new \DomainException('Invalid mobile number.');
        }
        if (!empty($data['gst_email']) && (!filter_var($data['gst_email'], FILTER_VALIDATE_EMAIL) || strlen($data['gst_email']) > 100)) {
            throw new \DomainException('Invalid email.');
        }
        if (array_key_exists('customer_id', $data)) {
            if ($data['customer_id'] === '' || $data['customer_id'] === null) {
                $data['customer_id'] = null;
            } elseif (!ctype_digit((string) $data['customer_id'])) {
                throw new \DomainException('customer_id must be a number.');
            } else {
                $data['customer_id'] = (int) $data['customer_id'];
            }
        }

        $audit = DB::transaction(function () use ($t, $fy, $headId, $data, $reason, $userId) {
            $head = $this->lockHead($t, $headId);

            $changes = [];
            foreach ($data as $k => $v) {
                if ((string) ($head->$k ?? '') !== (string) ($v ?? '')) {
                    $changes[$k] = $v;
                }
            }
            if (empty($changes)) {
                throw new \DomainException('Nothing changed.');
            }

            // A different GST state changes the CGST/SGST vs IGST split, which this module does not redo.
            if (isset($changes['gst_number'])) {
                $old = trim((string) $head->gst_number);
                $new = $changes['gst_number'];
                if ($old !== '' && $new !== '' && substr($old, 0, 2) !== substr($new, 0, 2)) {
                    throw new \DomainException('GSTIN state code differs from the original. Tax split would change - cancel and re-bill instead.');
                }
            }

            $before = Arr::only((array) $head, array_keys($changes));

            DB::table($t['head'])->where('id', $headId)->update($changes + ['updated_at' => now()]);

            if (array_key_exists('customer_id', $changes)) {
                foreach (['trans', 'mpm'] as $k) {
                    $this->scoped($t[$k], $head)->update(['customer_id' => $changes['customer_id'], 'updated_at' => now()]);
                }
            }

            $this->resetSync($t, $headId);

            return $this->audit($fy, $head, BillModification::ACTION_EDIT_CUSTOMER, $reason, $before, $changes, 0, $userId);
        });

        return ['modification_id' => $audit->id] + $this->show($fy, $headId);
    }

    /**
     * Tender edit. $payments = full list of the UNLOCKED payment rows:
     *   [['id'=>5,'mode'=>'CASH','amount'=>500], ['mode'=>'CASH','amount'=>100]]   (no id = new row)
     * Unlocked existing rows missing from the list are deleted. Locked rows always stay.
     */
    public function editTender(string $fy, int $headId, array $payments, string $reason, int $userId): array
    {
        $reason = $this->cleanReason($reason);
        $t      = BillModification::fyTables($fy);

        $audit = DB::transaction(function () use ($t, $fy, $headId, $payments, $reason, $userId) {
            $head    = $this->lockHead($t, $headId);
            $payRows = $this->scoped($t['mpm'], $head)->orderBy('id')->get();
            $before  = ['payments' => $payRows->map(fn($p) => (array) $p)->values()->all()];

            $this->applyPayments($t, $head, $payRows, $payments);
            // total_amount is already the net payable (gross + round_off)
            $this->assertPaymentsMatch($t, $head, (float) $head->total_amount);

            $this->resetSync($t, $headId);

            $after = ['payments' => $this->scoped($t['mpm'], $head)->orderBy('id')->get()->map(fn($p) => (array) $p)->values()->all()];

            return $this->audit($fy, $head, BillModification::ACTION_EDIT_TENDER, $reason, $before, $after, 0, $userId);
        });

        return ['modification_id' => $audit->id] + $this->show($fy, $headId);
    }

    /** Void the bill: sync_status = 9 so no sync command picks it up. */
    public function cancel(string $fy, int $headId, string $reason, int $userId): array
    {
        $reason = $this->cleanReason($reason);
        $t      = BillModification::fyTables($fy);

        $result = DB::transaction(function () use ($t, $fy, $headId, $reason, $userId) {
            $head    = $this->lockHead($t, $headId);
            $lines   = $this->scoped($t['trans'], $head)->orderBy('id')->get();
            $payRows = $this->scoped($t['mpm'], $head)->orderBy('id')->get();
            $before  = $this->snapshot($head, $lines, $payRows);

            $digital = $payRows->contains(fn($p) => $this->paymentLocked($p));

            DB::table($t['head'])->where('id', $headId)->update([
                'sync_status'    => BillModification::CANCELLED_SYNC_STATUS,
                'sync_locked'    => 0,
                'sync_locked_at' => null,
                'sync_error'     => 'Cancelled via bill modification',
                'updated_at'     => now(),
            ]);

            $audit = $this->audit(
                $fy, $head, BillModification::ACTION_CANCEL, $reason, $before,
                ['sync_status' => BillModification::CANCELLED_SYNC_STATUS, 'digital_payments_present' => $digital],
                BillModification::CANCELLED_SYNC_STATUS, $userId
            );

            return [$audit, $digital];
        });

        return [
            'modification_id'          => $result[0]->id,
            'stock_adjust_needed'      => true,
            'digital_payments_present' => $result[1],   // true = card/UPI money was collected, refund must be handled
        ] + $this->show($fy, $headId);
    }

    /* ------------------------------------------------------------------ */
    /*  INTERNALS                                                          */
    /* ------------------------------------------------------------------ */

    private function scoped(string $table, object $head)
    {
        $q = DB::table($table)
            ->where('invoice_no', $head->invoice_no)
            ->where('branch_code', $head->branch_code);

        return $head->terminal_code === null
            ? $q->whereNull('terminal_code')
            : $q->where('terminal_code', $head->terminal_code);
    }

    /** Row-lock the head, then re-validate the rules under the lock (the real guard against races). */
    private function lockHead(array $t, int $headId): object
    {
        $head = DB::table($t['head'])->select(self::HEAD_COLUMNS)->where('id', $headId)->lockForUpdate()->first();
        if (!$head) {
            throw new \DomainException('Bill not found.', 404);
        }
        if ($reason = $this->blockReason($head)) {
            throw new \DomainException($reason);
        }
        return $head;
    }

    private function blockReason(object $head): ?string
    {
        if (!BillModification::isModifiableStatus($head->sync_status)) {
            return 'Only bills with sync status 2 (Sync Failed) or 3 (Sync Stuck) can be modified.';
        }
        if (!empty($head->sync_locked) && $head->sync_locked_at
            && Carbon::parse($head->sync_locked_at)->gt(now()->subMinutes(self::STALE_LOCK_MINUTES))) {
            return 'Bill is currently locked by the sync worker. Try again in a few minutes.';
        }
        if (self::BLOCK_IF_ERP_DOC_EXISTS
            && (trim((string) $head->erp_order_no) !== '' || trim((string) $head->erp_invoice_no) !== '')) {
            return 'This bill already has an ERP order/invoice number. Editing it would create a duplicate in ERP.';
        }
        if ((int) $head->cn_status > 0) {
            return 'A credit note is linked to this bill.';
        }
        if (trim((string) $head->ref_invoice_no) !== '') {
            return 'Return / credit-note bills cannot be modified.';
        }
        return null;
    }

    private function paymentLocked(object $p): bool
    {
        foreach (self::PAYMENT_LOCK_COLUMNS as $c) {
            if (trim((string) ($p->$c ?? '')) !== '') {
                return true;
            }
        }
        return (float) ($p->cn_adj_amount ?? 0) > 0;
    }

    private function itemExists(string $code): bool
    {
        return DB::table(self::ITEM_MASTER_TABLE)->where(self::ITEM_MASTER_COLUMN, $code)->exists();
    }

    /**
     * Resolve one line edit into [columns to write, values for head totals].
     * Returns [[], []] when nothing really changed.
     *
     * Verified against live data:
     *  - rate is tax-INCLUSIVE, discount is the line-total discount
     *  - subtotal = qty * rate - discount ; taxable = subtotal / (1 + tax%) ; tax = subtotal - taxable
     *  - SGST = CGST = tax / 2 (POS keeps both equal)
     */
    private function resolveLine(object $line, array $c, bool $isIgst): array
    {
        $id  = (int) $line->id;
        $has = fn(string $k) => array_key_exists($k, $c);
        $f   = fn(string $k, $cur) => $has($k) ? (float) $c[$k] : (float) $cur;

        // ---- text fields
        $text = [];
        foreach (self::LINE_TEXT_COLS as $k) {
            $text[$k] = $has($k) ? trim((string) ($c[$k] ?? '')) : trim((string) ($line->$k ?? ''));
        }
        $label = "Line {$id} (" . ($text['item_code'] ?: '?') . ')';
        if ($text['item_code'] === '') {
            throw new \DomainException("{$label}: item code is required.");
        }

        // ---- base numbers
        $oldQty = (float) $line->qty;
        $qty    = $f('qty', $line->qty);
        $rate   = $f('rate', $line->rate);
        $pct    = $f('tax_percent', $line->tax_percent);
        $mrp    = $f('mrp', $line->mrp);
        $coupon = $f('coupon_discount_amt', $line->coupon_discount_amt);

        $qtyChanged  = abs($qty - $oldQty) > 0.0001;
        $rateChanged = abs($rate - (float) $line->rate) > 0.0001;
        $pctChanged  = abs($pct - (float) $line->tax_percent) > 0.0001;
        $mrpChanged  = abs($mrp - (float) $line->mrp) > 0.0001;

        $schemeCode = $text['scheme_code'];
        if ($has('discount')) {
            $disc = (float) $c['discount'];
        } elseif ($schemeCode !== '' && $rateChanged) {
            throw new \DomainException("{$label} has scheme '{$schemeCode}'. When changing rate, send the new discount as well.");
        } elseif ($schemeCode !== '' && $qtyChanged && $oldQty > 0) {
            // scheme line, only qty changed -> keep the same effective discount %
            $disc = round((float) $line->discount * $qty / $oldQty, 2);
        } else {
            $disc = (float) $line->discount;
        }
        $discChanged = abs($disc - (float) $line->discount) > 0.0001;

        // ---- auto fields: recalculated only when a driver changed; otherwise the stored value stays
        $recalc = $qtyChanged || $rateChanged || $discChanged || $pctChanged;
        $auto   = ['subtotal', 'taxable_amount', 'tax_amount', 'sgst_amount', 'cgst_amount', 'igst_amount', 'saleable_qty'];
        $anyManual = false;
        foreach ($auto as $k) {
            $anyManual = $anyManual || $has($k);
        }

        $pick = function (string $k, $computed) use ($has, $c, $line, $recalc) {
            if ($has($k)) {
                return (float) $c[$k];
            }
            return $recalc ? $computed : (float) $line->$k;
        };

        $subtotal = round($pick('subtotal', $qty * $rate - $disc), 2);
        $taxable  = round($pick('taxable_amount', $pct > 0 ? $subtotal / (1 + $pct / 100) : $subtotal), 2);
        $tax      = round($pick('tax_amount', $subtotal - $taxable), 2);
        $sgst     = round($pick('sgst_amount', $isIgst ? 0.0 : $tax / 2), 2);
        $cgst     = round($pick('cgst_amount', $isIgst ? 0.0 : ($has('sgst_amount') ? $tax - $sgst : $sgst)), 2);
        $igst     = round($pick('igst_amount', $isIgst ? $tax : 0.0), 2);
        $saleable = round($pick('saleable_qty', $oldQty > 0 ? (float) $line->saleable_qty * $qty / $oldQty : $qty), 3);

        // ---- validation
        if ($qty <= 0)      throw new \DomainException("{$label}: qty must be greater than 0 (use remove to delete the line).");
        if ($rate < 0)      throw new \DomainException("{$label}: rate cannot be negative.");
        if ($disc < 0)      throw new \DomainException("{$label}: discount cannot be negative.");
        if ($pct < 0 || $pct > 100) throw new \DomainException("{$label}: tax % must be between 0 and 100.");
        if ($mrp < 0)       throw new \DomainException("{$label}: MRP cannot be negative.");
        if ($coupon < 0)    throw new \DomainException("{$label}: coupon discount cannot be negative.");
        if ($saleable < 0)  throw new \DomainException("{$label}: saleable qty cannot be negative.");
        if (($rateChanged || $mrpChanged) && $mrp > 0 && $rate > $mrp + 0.001) {
            throw new \DomainException("{$label}: rate {$rate} is above MRP {$mrp}.");
        }
        if ($subtotal < 0)  throw new \DomainException("{$label}: discount is more than the line value.");
        foreach (['taxable amount' => $taxable, 'tax amount' => $tax, 'SGST' => $sgst, 'CGST' => $cgst, 'IGST' => $igst] as $n => $v) {
            if ($v < 0) throw new \DomainException("{$label}: {$n} cannot be negative.");
        }
        // Consistency is enforced only for amounts we calculated or the user overrode;
        // untouched stored values may carry POS rounding and must not block unrelated edits.
        if ($recalc || $anyManual) {
            if (abs($taxable + $tax - $subtotal) > 0.02) {
                throw new \DomainException("{$label}: taxable + tax must equal subtotal.");
            }
            if (abs($sgst + $cgst + $igst - $tax) > 0.02) {
                throw new \DomainException("{$label}: SGST + CGST + IGST must equal tax amount.");
            }
        }

        // ---- new column set, then diff against stored values
        $new = [
            'qty' => $qty, 'rate' => $rate, 'discount' => $disc, 'mrp' => $mrp,
            'tax_percent' => $pct, 'coupon_discount_amt' => $coupon,
            'saleable_qty' => $saleable, 'subtotal' => $subtotal, 'taxable_amount' => $taxable,
            'tax_amount' => $tax, 'sgst_amount' => $sgst, 'cgst_amount' => $cgst, 'igst_amount' => $igst,
            'scheme_value'      => $has('scheme_value') ? ($c['scheme_value'] === null ? null : (float) $c['scheme_value']) : $line->scheme_value,
            'offer_type'        => $has('offer_type') ? ($c['offer_type'] === null ? null : (int) $c['offer_type']) : $line->offer_type,
            'coupon_offer_type' => $has('coupon_offer_type') ? ($c['coupon_offer_type'] === null ? null : (int) $c['coupon_offer_type']) : $line->coupon_offer_type,
        ] + $text;

        $cols = [];
        foreach ($new as $k => $v) {
            $old = $line->$k;
            if (in_array($k, self::LINE_TEXT_COLS, true)) {
                $same = trim((string) ($old ?? '')) === (string) ($v ?? '');
            } elseif ($v === null || $old === null) {
                $same = ($v === null) === ($old === null);
            } else {
                $same = abs((float) $old - (float) $v) < 0.0001;
            }
            if (!$same) {
                // optional text columns: empty string is stored as NULL (item_code is never empty here)
                $cols[$k] = (in_array($k, self::LINE_TEXT_COLS, true) && $v === '') ? null : $v;
            }
        }

        if (!$cols) {
            return [[], []];
        }

        return [$cols, [
            'item_code'      => $text['item_code'],
            'qty'            => $qty,
            'discount'       => $disc,
            'taxable_amount' => $taxable,
            'tax_amount'     => $tax,
            'sgst_amount'    => $sgst,
            'cgst_amount'    => $cgst,
            'igst_amount'    => $igst,
        ]];
    }

    private function applyPayments(array $t, object $head, $existing, array $incoming): void
    {
        if (empty($incoming)) {
            throw new \DomainException('At least one payment row is required.');
        }

        $byId     = $existing->keyBy('id');
        $template = $existing->first();
        $keep     = [];

        foreach ($incoming as $p) {
            $mode   = trim((string) ($p['mode'] ?? ''));
            $amount = $p['amount'] ?? null;
            if ($mode === '' || mb_strlen($mode) > 255 || !is_numeric($amount) || (float) $amount <= 0) {
                throw new \DomainException('Each payment needs a mode and an amount greater than 0.');
            }
            $amount = round((float) $amount, 2);

            if (!empty($p['id'])) {
                $row = $byId->get((int) $p['id']);
                if (!$row) {
                    throw new \DomainException("Payment {$p['id']} does not belong to this bill.");
                }
                if ($this->paymentLocked($row)) {
                    throw new \DomainException("Payment #{$row->id} ({$row->mode}) is a digital/credit-note payment and cannot be changed.");
                }
                DB::table($t['mpm'])->where('id', $row->id)->update([
                    'mode' => $mode, 'amount' => $amount, 'updated_at' => now(),
                ]);
                $keep[] = $row->id;
            } else {
                DB::table($t['mpm'])->insert([
                    'invoice_no'        => $head->invoice_no,
                    'branch_code'       => $head->branch_code,
                    'terminal_code'     => $head->terminal_code,
                    'customer_id'       => $head->customer_id,
                    'financial_year'    => $template->financial_year ?? $head->financial_year,
                    'fin_year'          => $head->fin_year,
                    'fy_code'           => $head->fy_code,
                    'month_range'       => $head->month_range,
                    'hour_range'        => $head->hour_range,
                    'mode'              => $mode,
                    'amount'            => $amount,
                    'status'            => $template->status ?? null,
                    'synced'            => $template->synced ?? 0,
                    'pos_created_at'    => $head->pos_bill_saved_at,
                    'pos_bill_saved_at' => $head->pos_bill_saved_at,
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ]);
            }
        }

        // Unlocked rows that were not sent back are removed; locked rows always stay.
        $drop = $existing
            ->filter(fn($r) => !$this->paymentLocked($r) && !in_array($r->id, $keep, true))
            ->pluck('id')->all();
        if ($drop) {
            DB::table($t['mpm'])->whereIn('id', $drop)->delete();
        }
    }

    private function assertPaymentsMatch(array $t, object $head, float $net): void
    {
        $paid = (float) $this->scoped($t['mpm'], $head)->sum('amount');
        if (abs($paid - $net) > 0.01) {
            throw new \DomainException(sprintf(
                'Payments total %.2f does not match the bill amount %.2f. Send corrected payments along with the change.',
                $paid, $net
            ));
        }
    }

    /** Edited bill goes back to the queue as a fresh pending bill. */
    private function resetSync(array $t, int $headId): void
    {
        DB::table($t['head'])->where('id', $headId)->update([
            'sync_status'    => 0,
            'sync_retry'     => 0,
            'sync_error'     => null,
            'sync_locked'    => 0,
            'sync_locked_at' => null,
            'updated_at'     => now(),
        ]);
    }

    private function cleanReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new \DomainException('Reason is required (5 to 500 characters).');
        }
        return $reason;
    }

    private function snapshot(object $head, $lines, $payments): array
    {
        return [
            'head'     => (array) $head,
            'lines'    => collect($lines)->map(fn($l) => (array) $l)->values()->all(),
            'payments' => collect($payments)->map(fn($p) => (array) $p)->values()->all(),
        ];
    }

    private function audit(string $fy, object $head, string $action, string $reason, $before, $after, int $syncAfter, int $userId): BillModification
    {
        return BillModification::create([
            'fy'                 => $fy,
            'head_id'            => $head->id,
            'branch_code'        => $head->branch_code,
            'terminal_code'      => $head->terminal_code,
            'invoice_no'         => $head->invoice_no,
            'doc_type'           => $head->doc_type,
            'action'             => $action,
            'reason'             => $reason,
            'before_json'        => $before,
            'after_json'         => $after,
            'sync_status_before' => (int) $head->sync_status,
            'sync_status_after'  => $syncAfter,
            'status'             => BillModification::STATUS_APPLIED,
            'requested_by'       => $userId,
            'applied_at'         => now(),
        ]);
    }
}