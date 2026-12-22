<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesStoreOrg;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Physical verification comparison report (Item + Box wise) — SUBMITTED + ACTIVE.
 *
 *   GET /store-receipt/physical/report?org=&from_date=&to_date=&shipment=&status=ALL|SUBMITTED|ACTIVE
 *   GET /store-receipt/physical/report/{id}
 *   GET /store-receipt/physical/report/variance?…same filters…&level=BOX|ITEM&type=ALL|SHORT|EXCESS
 *       → saare shipments ki sirf Short / Excess lines (ek flat list)
 *
 * Packed qty = store_receipt_lines (box + item), scanned qty = live scans (CANCELLED nahi).
 * ACTIVE me sirf server tak sync hue scans dikhte hain (browser me pade unsynced scans nahi).
 */
class StoreShipmentVerificationReportController extends Controller
{
    use ResolvesStoreOrg;

    private const EPS     = 0.0001;
    private const LIVE    = ['SCANNED', 'NEW_LINE', 'REVISED'];
    private const MAX_ROW = 500;

    /* ================================================================== */
    /*  List                                                               */
    /* ================================================================== */

    public function index(Request $request): JsonResponse
    {
        $rows = $this->filtered($request);
        $truncated = $rows->count() > self::MAX_ROW;
        $rows = $rows->take(self::MAX_ROW);

        // ACTIVE ke liye live totals (SUBMITTED ka snapshot header me save hai)
        $active = $rows->where('status', 'ACTIVE');
        if ($active->isNotEmpty()) {
            $lines = $this->linesFor($active->pluck('store_receipt_id')->unique()->all());
            $scans = $this->scansFor($active->pluck('id')->all());
            foreach ($active as $row) {
                $t = $this->totals($this->compare($lines->get($row->store_receipt_id, collect()), $scans->get($row->id, collect()))['items']);
                $row->shipped_qty = $t['shipped']; $row->scanned_qty = $t['scanned'];
                $row->short_qty   = $t['short'];   $row->excess_qty  = $t['excess'];
            }
        }

        $names = $this->userNames($rows->pluck('user_id'));

        return response()->json([
            'rows'      => $rows->map(fn ($r) => [
                'id' => (int) $r->id, 'organization_code' => $r->organization_code, 'shipment_number' => $r->shipment_number,
                'status' => $r->status, 'verified_by' => $names[(int) $r->user_id] ?? null, 'receipt_number' => $r->receipt_number,
                'from_organization_code' => $r->from_organization_code,
                'registered_at' => $r->registered_at, 'submitted_at' => $r->submitted_at,
                'shipped_qty' => (float) $r->shipped_qty, 'scanned_qty' => (float) $r->scanned_qty,
                'short_qty' => (float) $r->short_qty, 'excess_qty' => (float) $r->excess_qty,
            ])->values(),
            'truncated' => $truncated,
            'limit'     => self::MAX_ROW,
        ]);
    }

    /* ================================================================== */
    /*  Detail: Box + Item wise                                            */
    /* ================================================================== */

    public function show(Request $request, int $id): JsonResponse
    {
        $v = $this->db()->table('store_shipment_verifications as v')
            ->join('store_receipts as r', 'r.id', '=', 'v.store_receipt_id')
            ->where('v.id', $id)->whereIn('v.status', ['SUBMITTED', 'ACTIVE'])
            ->first(['v.*', 'r.receipt_number', 'r.from_organization_code']);
        abort_unless($v, 404, 'Verification not found');
        abort_if(($locked = $this->lockedOrg($request)) && $v->organization_code !== $locked, 403, 'This shipment belongs to another branch');

        $lines = $this->linesFor([$v->store_receipt_id])->get($v->store_receipt_id, collect());
        $scans = $this->scansFor([$v->id])->get($v->id, collect());
        $cmp   = $this->compare($lines, $scans);

        $names = $this->userNames(
            collect([$v->user_id])->merge($scans->pluck('scanned_by'))->merge($scans->pluck('cancelled_by'))
        );
        $nm = fn ($id) => $id ? ($names[(int) $id] ?? null) : null;

        $doneBoxes = $this->db()->table('store_shipment_verification_boxes')->where('verification_id', $v->id)
            ->pluck('completed_at', 'box_number')->mapWithKeys(fn ($t, $b) => [strtoupper(trim($b)) => $t]);

        return response()->json([
            'header' => [
                'id' => (int) $v->id, 'organization_code' => $v->organization_code, 'shipment_number' => $v->shipment_number,
                'status' => $v->status, 'verified_by' => $nm($v->user_id), 'device_id' => $v->device_id ?? null,
                'auditor' => $v->auditor ?? null, 'emp_id' => $v->emp_id ?? null,
                'receipt_number' => $v->receipt_number, 'from_organization_code' => $v->from_organization_code,
                'registered_at' => $v->registered_at, 'submitted_at' => $v->submitted_at,
            ],
            'boxes'  => $cmp['boxes']->map(fn ($r) => array_merge($r, [
                'box_completed_at' => $doneBoxes[$r['box_number']] ?? null,
                // scanned_by = user ids ki list → naam
                'scanned_by' => collect($r['scanned_by'])->map($nm)->filter()->unique()->implode(', ') ?: null,
            ]))->values(),
            'items'  => $cmp['items']->values(),
            'totals' => $this->totals($cmp['items']),
            // Cancel kiye scans — alag table (remarks inhi ke hain)
            'cancelled' => $scans->where('status', 'CANCELLED')->sortByDesc('updated_at')->map(fn ($s) => [
                'box_number'   => $s->box_number,
                'item_number'  => $s->item_number,
                'description'  => $s->item_description,
                'qty'          => (float) $s->phy_qty,
                'remarks'      => $s->remarks,
                'scanned_by'   => $nm($s->scanned_by),
                'scanned_at'   => $s->created_at,
                'cancelled_by' => $nm($s->cancelled_by),
                'cancelled_at' => $s->updated_at,
            ])->values(),
        ]);
    }

    /* ================================================================== */
    /*  Variance: sirf Short / Excess (saare filtered shipments)           */
    /* ================================================================== */

    public function variance(Request $request): JsonResponse
    {
        $extra = $request->validate([
            'level' => ['nullable', 'in:BOX,ITEM'],
            'type'  => ['nullable', 'in:ALL,SHORT,EXCESS'],
        ]);
        $level = $extra['level'] ?? 'BOX';
        $type  = $extra['type'] ?? 'ALL';

        $rows = $this->filtered($request);
        $truncated = $rows->count() > self::MAX_ROW;
        $rows = $rows->take(self::MAX_ROW);

        $lines = $this->linesFor($rows->pluck('store_receipt_id')->unique()->all());
        $scans = $this->scansFor($rows->pluck('id')->all());

        $out = collect();
        $sum = ['short' => 0.0, 'excess' => 0.0, 'short_value' => 0.0, 'excess_value' => 0.0];
        foreach ($rows as $v) {
            $cmp = $this->compare($lines->get($v->store_receipt_id, collect()), $scans->get($v->id, collect()));
            $src = $level === 'ITEM' ? $cmp['items'] : $cmp['boxes'];

            foreach ($src as $r) {
                if ($r['type'] === 'MATCH' || ($type !== 'ALL' && $r['type'] !== $type)) continue;
                $out->push([
                    'verification_id'        => (int) $v->id,
                    'organization_code'      => $v->organization_code,
                    'shipment_number'        => $v->shipment_number,
                    'receipt_number'         => $v->receipt_number,
                    'from_organization_code' => $v->from_organization_code,
                    'status'                 => $v->status,
                    'verified_by'            => $v->user_id,
                    'submitted_at'           => $v->submitted_at,
                    'registered_at'          => $v->registered_at,
                    'box_number'             => $level === 'BOX' ? $r['box_number'] : null,
                    'boxes'                  => $level === 'ITEM' ? $r['boxes'] : null,
                    'item_number'            => $r['item_number'],
                    'description'            => $r['description'],
                    'packed_qty'             => $r['packed_qty'],
                    'scanned_qty'            => $r['scanned_qty'],
                    'variance'               => $r['variance'],
                    'type'                   => $r['type'],
                    'reason'                 => $r['reason'] ?? (($r['in_shipment'] ?? true) ? null : 'NOT_SHIPPED'),
                ]);
                if ($r['type'] === 'SHORT') $sum['short'] += -$r['variance']; else $sum['excess'] += $r['variance'];
            }
        }

        $names = $this->userNames($rows->pluck('user_id'));
        $out = $out->map(fn ($r) => array_merge($r, ['verified_by' => $names[(int) $r['verified_by']] ?? null]));

        // Value (sale rate × qty) — item master se, ek query me
        $rates = $this->rates($out->pluck('item_number')->unique()->all());
        $out = $out->map(function ($r) use ($rates, &$sum) {
            $rate = $rates[$r['item_number']] ?? null;
            $r['sale_rate'] = $rate;
            $r['value'] = $rate !== null ? round($rate * $r['variance'], 2) : null;
            if ($r['value'] !== null) {
                if ($r['type'] === 'SHORT') $sum['short_value'] += -$r['value']; else $sum['excess_value'] += $r['value'];
            }
            return $r;
        });

        return response()->json([
            'level'     => $level,
            'rows'      => $out->values(),
            'totals'    => array_map(fn ($x) => round($x, 2), $sum) + [
                'lines' => $out->count(),
                'shipments' => $out->pluck('verification_id')->unique()->count(),
                'shipments_checked' => $rows->count(),
            ],
            'truncated' => $truncated,
            'limit'     => self::MAX_ROW,
        ]);
    }

    /* ================================================================== */
    /*  Shared                                                             */
    /* ================================================================== */

    /** List / variance dono ke filters (store user = apni branch; admin = org optional) */
    private function filtered(Request $request): Collection
    {
        $data = $request->validate([
            'org'       => ['nullable', 'string', 'max:18'],
            'from_date' => ['nullable', 'date'],
            'to_date'   => ['nullable', 'date', 'after_or_equal:from_date'],
            'shipment'  => ['nullable', 'string', 'max:30'],
            'status'    => ['nullable', 'in:ALL,SUBMITTED,ACTIVE'],
        ]);

        $org = $this->lockedOrg($request) ?: ($data['org'] ?? null);

        $q = $this->db()->table('store_shipment_verifications as v')
            ->join('store_receipts as r', 'r.id', '=', 'v.store_receipt_id')
            ->whereIn('v.status', ($data['status'] ?? 'ALL') === 'ALL' ? ['SUBMITTED', 'ACTIVE'] : [$data['status']]);

        if ($org) $q->where('v.organization_code', $org);
        if (!empty($data['shipment'])) $q->where('v.shipment_number', 'like', '%' . trim($data['shipment']) . '%');
        if (!empty($data['from_date'])) $q->where('v.registered_at', '>=', $data['from_date'] . ' 00:00:00');
        if (!empty($data['to_date'])) $q->where('v.registered_at', '<=', $data['to_date'] . ' 23:59:59');

        return $q->orderByDesc('v.registered_at')->limit(self::MAX_ROW + 1)->get([
            'v.id', 'v.store_receipt_id', 'v.organization_code', 'v.shipment_number', 'v.status', 'v.user_id',
            'v.registered_at', 'v.submitted_at', 'v.shipped_qty', 'v.scanned_qty', 'v.short_qty', 'v.excess_qty',
            'r.receipt_number', 'r.from_organization_code',
        ]);
    }

    /** item_number => sale rate (config wms.item_master) */
    private function rates(array $codes): array
    {
        $cfg = config('wms.item_master');
        $codes = array_values(array_unique(array_map(fn ($c) => strtoupper(trim((string) $c)), array_filter($codes, fn ($c) => $c !== null && $c !== ''))));
        if (!$codes || empty($cfg['table'])) return [];
        $c = $cfg['columns'];
        $out = [];
        foreach (array_chunk($codes, 1000) as $chunk) {
            \Illuminate\Support\Facades\DB::connection($cfg['connection'] ?? null)->table($cfg['table'])
                ->whereIn($c['code'], $chunk)->get([$c['code'], $c['rate']])
                ->each(function ($r) use (&$out, $c) {
                    if ($r->{$c['rate']} !== null) $out[strtoupper(trim($r->{$c['code']}))] = (float) $r->{$c['rate']};
                });
        }
        return $out;
    }

    /* ================================================================== */
    /*  Comparison                                                         */
    /* ================================================================== */

    /**
     * Box + item level: packed vs scanned.
     * Excess ka reason: WRONG_BOX (shipment me tha, is box me nahi) / NOT_SHIPPED (shipment me hi nahi).
     */
    private function compare(Collection $lines, Collection $scans): array
    {
        $shipItems = $lines->pluck('item_number')->unique()->flip();
        $desc      = $lines->pluck('desc', 'item_number')->all();
        $key       = fn ($box, $item) => ($box ?? '') . '|' . $item;

        $packed = $lines->groupBy(fn ($l) => $key($l->box_number, $l->item_number))
            ->map(fn ($g) => round($g->sum('qty'), 4));
        $live = $scans->whereIn('status', self::LIVE);
        $counted = $live->groupBy(fn ($s) => $key($s->box_number, $s->item_number));

        $boxes = collect(array_unique(array_merge($packed->keys()->all(), $counted->keys()->all())))
            ->map(function ($k) use ($packed, $counted, $shipItems, $desc, $scans) {
                [$box, $item] = explode('|', $k, 2);
                $p   = $packed[$k] ?? 0;
                $g   = $counted[$k] ?? collect();
                $sc  = round($g->sum('phy_qty'), 4);
                $var = round($sc - $p, 4);
                $type = $var < -self::EPS ? 'SHORT' : ($var > self::EPS ? 'EXCESS' : 'MATCH');
                $reason = null;
                if ($type === 'EXCESS') $reason = !isset($shipItems[$item]) ? 'NOT_SHIPPED' : ($p <= self::EPS ? 'WRONG_BOX' : 'EXTRA_QTY');
                if ($type === 'SHORT') $reason = $sc <= self::EPS ? 'NOT_FOUND' : 'LESS_QTY';

                $cancelled = $scans->where('status', 'CANCELLED')->filter(fn ($s) => ($s->box_number ?? '') === $box && $s->item_number === $item);
                // (cancelled sirf description ke fallback ke liye — remarks ab alag "cancelled" list me)
                return [
                    'box_number'  => $box !== '' ? $box : null,
                    'item_number' => (string) $item,
                    'description' => $desc[$item] ?? optional($g->first())->item_description ?? optional($cancelled->first())->item_description,
                    'packed_qty'  => $p,
                    'scanned_qty' => $sc,
                    'variance'    => $var,
                    'type'        => $type,
                    'reason'      => $reason,
                    'scans'       => $g->count(),
                    'revised'     => $g->where('status', 'REVISED')->count(),
                    'scanned_by'  => $g->pluck('scanned_by')->filter()->unique()->values()->all(),   // user ids
                    'last_scan_at'=> $g->max('created_at'),
                ];
            })
            ->sortBy([['box_number', 'asc'], ['item_number', 'asc']])->values();

        $items = $boxes->groupBy('item_number')->map(function ($g, $item) use ($shipItems) {
            $item = (string) $item;   // groupBy key numeric code ko int bana deta hai — JSON me hamesha string
            $p = round($g->sum('packed_qty'), 4);
            $s = round($g->sum('scanned_qty'), 4);
            $v = round($s - $p, 4);
            return [
                'item_number' => $item,
                'description' => $g->pluck('description')->filter()->first(),
                'in_shipment' => isset($shipItems[$item]),
                'boxes'       => $g->pluck('box_number')->filter()->unique()->values()->all(),
                'packed_qty'  => $p,
                'scanned_qty' => $s,
                'variance'    => $v,
                'type'        => $v < -self::EPS ? 'SHORT' : ($v > self::EPS ? 'EXCESS' : 'MATCH'),
            ];
        })->sortBy('item_number')->values();

        return ['boxes' => $boxes, 'items' => $items];
    }

    private function totals(Collection $items): array
    {
        return [
            'shipped' => round($items->sum('packed_qty'), 4),
            'scanned' => round($items->sum('scanned_qty'), 4),
            'short'   => round($items->where('type', 'SHORT')->sum(fn ($i) => -$i['variance']), 4),
            'excess'  => round($items->where('type', 'EXCESS')->sum('variance'), 4),
            'items'   => $items->count(),
            'mismatch_items' => $items->where('type', '!=', 'MATCH')->count(),
        ];
    }

    /** receipt_id => lines (box_number, item_number, qty, desc) */
    private function linesFor(array $receiptIds): Collection
    {
        if (!$receiptIds) return collect();
        return $this->db()->table('store_receipt_lines')->whereIn('store_receipt_id', $receiptIds)->where('received_qty', '>', 0)
            ->get(['store_receipt_id', 'item_number', 'item_description', 'received_qty', 'box_number'])
            ->map(fn ($l) => (object) [
                'store_receipt_id' => $l->store_receipt_id,
                'item_number' => strtoupper(trim($l->item_number)),
                'box_number'  => $l->box_number ? strtoupper(trim($l->box_number)) : null,
                'qty'         => round((float) $l->received_qty, 4),
                'desc'        => $l->item_description,
            ])->groupBy('store_receipt_id');
    }

    /** verification_id => scans */
    private function scansFor(array $verificationIds): Collection
    {
        if (!$verificationIds) return collect();
        return $this->db()->table('store_shipment_verification_scans')->whereIn('verification_id', $verificationIds)
            ->get(['verification_id', 'item_number', 'box_number', 'phy_qty', 'sys_qty', 'status', 'remarks', 'item_description',
                   'scanned_by', 'cancelled_by', 'created_at', 'updated_at'])
            ->map(function ($s) {
                $s->item_number = strtoupper(trim($s->item_number));
                $s->box_number  = $s->box_number ? strtoupper(trim($s->box_number)) : null;
                $s->phy_qty     = (float) $s->phy_qty;
                return $s;
            })->groupBy('verification_id');
    }
}