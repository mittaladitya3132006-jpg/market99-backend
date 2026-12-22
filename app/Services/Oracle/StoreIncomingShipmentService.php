<?php

namespace App\Services\Oracle;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class StoreIncomingShipmentService
{
    private const PAGE_SIZE     = 500;
    private const MAX_PAGES     = 20;      // 10,000 lines safety cap
    private const CACHE_SECONDS = 60;

    // RoutingHeaderId → label
    private const ROUTING = [
        1 => 'Standard',
        2 => 'Inspection',
        3 => 'Direct',
    ];

    // api_configs rows (B2B jaisa pattern) — URL/auth DB se aata hai
    private const API_EXPECTED_LINES = 'ORACLE_RCV_EXPECTED_LINES';
    private const API_SHIPMENT_LINES = 'ORACLE_SHIPMENT_LINES_GET';

    public function __construct(
        private StoreReceiptApiService $api,
        private ApprovedShipmentService $approved,
    ) {}

    /** GET call (retry StoreReceiptApiService me) → JSON array */
    private function get(string $apiCode, array $query, array $context): array
    {
        return $this->api->get($apiCode, $query, [], $context)->throw()->json() ?? [];
    }

    /* ------------------------------------------------------------------ */
    /*  Shipment list (grouped)                                            */
    /* ------------------------------------------------------------------ */

    /**
     * @param string|null $fromDate Y-m-d — Oracle DueDate range start (null = config lookback)
     * @param string|null $toDate   Y-m-d — Oracle DueDate range end   (null = config lookahead)
     */
    public function incomingShipments(string $storeOrg, bool $refresh = false, ?string $fromDate = null, ?string $toDate = null): array
    {
        $fromDate ??= now()->subDays((int) config('wms.incoming_lookback_days', 180))->toDateString();
        $toDate   ??= now()->addDays((int) config('wms.incoming_lookahead_days', 90))->toDateString();

        $key = "store-incoming:{$storeOrg}:{$fromDate}:{$toDate}";
        if ($refresh) {
            Cache::forget($key);
            Cache::forget('approved_shipments:' . strtoupper(trim($storeOrg))); // ApprovedShipmentService ka key
        }

        $payload = Cache::remember($key, self::CACHE_SECONDS, function () use ($storeOrg, $fromDate, $toDate) {
            $lines = $this->expectedLines($storeOrg, null, $fromDate, $toDate);

            $shipments = $lines
                ->groupBy('IntransitShipmentNumber')
                ->map(fn (Collection $g, $shipmentNo) => $this->summarise((string) $shipmentNo, $g))
                ->sortBy([['due_date', 'asc'], ['shipment_number', 'asc']])
                ->values()
                ->all();

            return ['shipments' => $shipments, 'fetched_at' => now()->toIso8601String()];
        });

        // Local status hamesha fresh (cache ke bahar), taaki "In progress" turant dikhe
        $oracleNos = array_column($payload['shipments'], 'shipment_number');
        $local     = $this->localStatuses($storeOrg, $oracleNos);

        // Sirf warehouse-approved shipments. Cache ke bahar, taaki approval turant dikhe.
        // API fail ho to exception jaata hai (khali list nahi), taaki unapproved receive na ho.
        $approved = array_flip($this->approved->approvedShipmentNumbers($storeOrg));

        // Jo shipment store par pehle se start ho chuka (local status hai) wo approval se bahar nahi hona chahiye,
        // warna uska Continue / Retry button gayab ho jayega.
        $before = count($payload['shipments']);
        $payload['shipments'] = array_values(array_filter(
            $payload['shipments'],
            fn ($s) => isset($approved[$s['shipment_number']])
                || !empty($local[$s['shipment_number']]['status'])
        ));
        $payload['unapproved_hidden'] = $before - count($payload['shipments']);

        foreach ($payload['shipments'] as &$s) {
            $s['local_status']      = $local[$s['shipment_number']]['status'] ?? null;
            $s['local_failed_step'] = $local[$s['shipment_number']]['failed_step'] ?? null;
            $s['local_session_id']  = $local[$s['shipment_number']]['id'] ?? null;
        }
        unset($s);

        // RECEIVE ke baad Oracle us shipment ko expected lines me nahi dikhata.
        // Inspection / Deliver baaki ho to DB se row add karo, taaki user wahi se aage badha sake.
        $payload['shipments'] = array_merge($payload['shipments'],
            $this->pendingLocalShipments($storeOrg, array_column($payload['shipments'], 'shipment_number')));

        return $payload;
    }

    private function summarise(string $shipmentNo, Collection $g): array
    {
        $first   = $g->first();
        $routing = (int) ($first['RoutingHeaderId'] ?? 0);
        $due     = $g->pluck('DueDate')->filter()->min();

        return [
            'shipment_number'    => $shipmentNo,
            'shipment_header_id' => $first['ShipmentHeaderId'],
            'from_org'           => $first['FromOrganizationCode'],
            'transfer_orders'    => $g->pluck('TransferOrderNumber')->filter()->unique()->sort()->values()->all(),
            'line_count'         => $g->count(),
            'item_count'         => $g->pluck('ItemNumber')->unique()->count(),
            'total_qty'          => round($g->sum(fn ($l) => (float) $l['AvailableQuantity']), 3),
            'uoms'               => $g->pluck('UOMCode')->unique()->values()->all(),
            'due_date'           => $due,
            'overdue'            => $due && $due < now()->toDateString(),
            'routing'            => self::ROUTING[$routing] ?? 'Unknown',
            'mixed_routing'      => $g->pluck('RoutingHeaderId')->unique()->count() > 1,
            'lot_controlled'     => $g->contains(fn ($l) => (int) ($l['ItemLotControlCode'] ?? 1) === 2),
            'serial_controlled'  => $g->contains(fn ($l) => in_array((int) ($l['ItemSerialNumberControlCode'] ?? 1), [2, 5, 6], true)),
        ];
    }

    /* ------------------------------------------------------------------ */
    /*  Shipment detail (lines + lots)                                     */
    /* ------------------------------------------------------------------ */

    public function shipmentDetail(string $storeOrg, string $shipmentNo): array
    {
        $lines    = $this->expectedLines($storeOrg, $shipmentNo)->sortBy('ShipmentLineNumber')->values();
        $outbound = $this->outboundLines($shipmentNo);
        $matched  = $this->matchOutbound($lines, $outbound);                 // receiving ShipmentLineId → outbound row
        $boxes    = $this->localBoxNumbers(array_column($outbound, 'ShipmentLine'));

        $rows = $lines->map(function ($l) use ($matched, $boxes) {
            $ob = $matched[$l['ShipmentLineId']] ?? null;

            // Box priority: Oracle LPN → shipment line DFF boxNumber → WMS DB (fallback)
            [$box, $source] = match (true) {
                !empty($l['LicensePlateNumber'])            => [$l['LicensePlateNumber'], 'ORACLE_LPN'],
                !empty($ob['DFFBoxNumber'])                 => [$ob['DFFBoxNumber'], 'ORACLE_DFF'],
                $ob && isset($boxes[$ob['ShipmentLine']])   => [$boxes[$ob['ShipmentLine']], 'WMS'],
                default                                     => [null, null],
            };

            return [
                'shipment_line_number'   => (int) $l['ShipmentLineNumber'],
                'shipment_line_id'       => $l['ShipmentLineId'],
                'outbound_shipment_line' => $ob['ShipmentLine'] ?? null,
                'box_number'             => $box,
                'box_source'             => $source,
                'transfer_order'         => $l['TransferOrderNumber'],
                'transfer_order_line'    => $l['TransferOrderLineNumber'],
                'transfer_order_line_id' => $l['TransferOrderLineId'],
                'item_number'            => $l['ItemNumber'],
                'item_description'       => $l['ItemDescription'],
                'qty'                    => (float) $l['AvailableQuantity'],
                'uom'                    => $l['UOMCode'],
                'routing'                => self::ROUTING[(int) $l['RoutingHeaderId']] ?? 'Unknown',
                'lot_controlled'         => (int) ($l['ItemLotControlCode'] ?? 1) === 2,
                'serial_controlled'      => in_array((int) ($l['ItemSerialNumberControlCode'] ?? 1), [2, 5, 6], true),
                // Matched outbound line ka exact lot; match na ho to [] (warning niche)
                'shipped_lots'           => !empty($ob['LotNumber']) ? [$ob['LotNumber']] : [],

                // Receipt push ke liye Oracle IDs
                'routing_header_id'        => (int) $l['RoutingHeaderId'],
                'receipt_source_code'      => $l['ReceiptSourceCode'],
                'source_document_code'     => $l['SourceDocumentCode'],
                'organization_id'          => $l['OrganizationId'],
                'from_organization_id'     => $l['FromOrganizationId'],
                'from_organization_code'   => $l['FromOrganizationCode'],
                'shipment_header_id'       => $l['ShipmentHeaderId'],
                'transfer_order_header_id' => $l['TransferOrderHeaderId'],
            ];
        });

        $warnings    = [];
        $missingLots = $rows->filter(fn ($r) => $r['lot_controlled'] && empty($r['shipped_lots']))->count();
        $missingBox  = $rows->whereNull('box_number')->count();
        $dupBoxes    = $rows->pluck('box_number')->filter()->duplicates()->unique()->values();

        if ($missingLots) $warnings[] = "{$missingLots} lot-controlled line(s) have no shipped lot number — check before Check In";
        if ($missingBox)  $warnings[] = "{$missingBox} line(s) have no box number";
        if ($dupBoxes->isNotEmpty()) $warnings[] = 'Multiple lines in one box: ' . $dupBoxes->implode(', ');

        return [
            'shipment_number' => $shipmentNo,
            'from_org'        => $lines->first()['FromOrganizationCode'] ?? null,
            'box_count'       => $rows->pluck('box_number')->filter()->unique()->count(),
            'lines'           => $rows->all(),
            'warnings'        => $warnings,
        ];
    }

    /* ------------------------------------------------------------------ */
    /*  Oracle calls                                                       */
    /* ------------------------------------------------------------------ */

    private function expectedLines(string $storeOrg, ?string $shipmentNo = null, ?string $fromDate = null, ?string $toDate = null): Collection
    {
        $binds = ["bindOrganizationCode={$storeOrg}"];

        if ($shipmentNo) {
            $binds[] = "bindIntransitShipmentNumber={$shipmentNo}";
        } else {
            // Oracle sirf org se search allow nahi karta — shipment / TO / item / DueDate me se ek chahiye.
            // List: UI se aayi DueDate range (default config window)
            $fromDate ??= now()->subDays((int) config('wms.incoming_lookback_days', 180))->toDateString();
            $toDate   ??= now()->addDays((int) config('wms.incoming_lookahead_days', 90))->toDateString();
            $binds[] = "bindFromDate={$fromDate}";
            $binds[] = "bindToDate={$toDate}";
        }

        $all    = [];
        $offset = 0;
        $page   = 0;

        do {
            $res = $this->get(self::API_EXPECTED_LINES, [
                'finder'   => 'findLines;' . implode(',', $binds),
                'onlyData' => 'true',
                'limit'    => self::PAGE_SIZE,
                'offset'   => $offset,
            ], ['reference' => $shipmentNo ?? $storeOrg, 'operation' => 'EXPECTED_LINES']);

            $all     = array_merge($all, $res['items'] ?? []);
            $offset += self::PAGE_SIZE;
            $page++;
        } while (!empty($res['hasMore']) && $page < self::MAX_PAGES);

        if ($page >= self::MAX_PAGES) {
            Log::warning("Expected lines capped at " . count($all) . " for {$storeOrg}");
        }

        return collect($all)->filter(fn ($l) =>
            in_array($l['SourceDocumentCode'] ?? '', ['TRANSFER ORDER', 'INVENTORY'], true)
            && !empty($l['IntransitShipmentNumber'])
            && (float) ($l['AvailableQuantity'] ?? 0) > 0
        )->values();
    }

    /** Warehouse side ki shipment lines (outbound) — har box/split ek line */
    private function outboundLines(string $shipmentNo): array
    {
        try {
            $items = $this->get(self::API_SHIPMENT_LINES, [
                'q'        => "Shipment='{$shipmentNo}'",
                'onlyData' => 'true',
                'limit'    => self::PAGE_SIZE,
                // Box number shipment line ke lineDFF child me (boxNumber); write side par shipmentLineChangeRequests ka "DFF"
                'fields'   => 'ShipmentLine,Order,OrderLine,Item,LotNumber,ShippedQuantity;lineDFF:boxNumber',
            ], ['reference' => $shipmentNo, 'operation' => 'OUTBOUND_LINES'])['items'] ?? [];

            foreach ($items as &$s) {
                $s['DFFBoxNumber'] = $this->dffValue($s['lineDFF'] ?? null, 'boxNumber');
            }
            unset($s);
        } catch (\Throwable $e) {
            // Lookup fail ho to list block nahi karni — lot/box warning UI me dikhegi
            Log::warning("shipmentLines lookup failed for {$shipmentNo}: {$e->getMessage()}");
            return [];
        }

        return array_values(array_filter($items, fn ($s) => (float) ($s['ShippedQuantity'] ?? 0) > 0));
    }

    /** Expanded child DFF kabhi {items:[...]} aata hai, kabhi seedha array — dono handle */
    private function dffValue($dff, string $attr): ?string
    {
        $rows = is_array($dff) ? ($dff['items'] ?? $dff) : [];
        foreach ($rows as $row) {
            $v = is_array($row) ? trim((string) ($row[$attr] ?? '')) : '';
            if ($v !== '') return $v;
        }
        return null;
    }

    /**
     * Receiving line ↔ outbound line one-to-one match.
     * Common key nahi hai, isliye: same TO|line|item + same shipped qty → pehle; phir same TO|line|item me jo bacha.
     * Same TO line ke do equal-qty boxes aapas me swap ho sakte hain — item/lot/qty same hai, receipt par farak nahi.
     */
    private function matchOutbound(Collection $receiving, array $outbound): array
    {
        $pool = collect($outbound)->groupBy(fn ($s) => "{$s['Order']}|{$s['OrderLine']}|{$s['Item']}")
                                  ->map(fn ($g) => $g->values()->all())
                                  ->all();
        $used = [];
        $out  = [];

        foreach ([true, false] as $strictQty) {
            foreach ($receiving as $r) {
                if (isset($out[$r['ShipmentLineId']])) continue;

                $key     = "{$r['TransferOrderNumber']}|{$r['TransferOrderLineNumber']}|{$r['ItemNumber']}";
                $shipped = (float) ($r['OrderedQuantity'] ?? $r['AvailableQuantity']);   // per shipment line shipped qty

                foreach ($pool[$key] ?? [] as $cand) {
                    if (isset($used[$cand['ShipmentLine']])) continue;
                    if ($strictQty && abs((float) $cand['ShippedQuantity'] - $shipped) > 0.0001) continue;

                    $out[$r['ShipmentLineId']] = $cand;
                    $used[$cand['ShipmentLine']] = true;
                    break;
                }
            }
        }

        return $out;
    }

    /** WMS DB: outbound ShipmentLine id → box number (packing/box split ke time save hua) */
    private function localBoxNumbers(array $outboundLineIds): array
    {
        $ids = array_filter($outboundLineIds);
        if (!$ids) return [];

        $table  = config('wms.box_table', 'shipment_lines');
        $idCol  = config('wms.box_line_column', 'shipment_line_id');
        $boxCol = config('wms.box_number_column', 'box_number');
        $conn   = config('wms.connection');   // null = default connection

        $ok = Cache::remember("schema:{$table}.{$boxCol}", 3600,
            fn () => Schema::connection($conn)->hasColumn($table, $boxCol));
        if (!$ok) return [];

        return DB::connection($conn)->table($table)
            ->whereIn($idCol, $ids)
            ->whereNotNull($boxCol)
            ->pluck($boxCol, $idCol)
            ->mapWithKeys(fn ($box, $id) => [(int) $id => (string) $box])
            ->all();
    }

    /* ------------------------------------------------------------------ */
    /*  Local DB                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Shipment ka latest DB status.
     * ['28001' => ['status' => 'RECEIVED', 'failed_step' => null, 'id' => 12]]
     */
    private function localStatuses(string $storeOrg, array $shipmentNos): array
    {
        if (!$shipmentNos || !$this->hasReceiptTable()) return [];

        $out = [];
        $this->receiptDb()->table('store_receipts')
            ->where('organization_code', $storeOrg)
            ->whereIn('shipment_number', $shipmentNos)
            ->where('status', '!=', 'CANCELLED')
            ->orderBy('id')
            ->get(['id', 'shipment_number', 'status', 'failed_step'])
            ->each(function ($r) use (&$out) {
                $out[$r->shipment_number] = ['status' => $this->uiStatus($r->status), 'failed_step' => $r->failed_step, 'id' => (int) $r->id];
            });

        return $out;
    }

    /** DB me received par Inspection / Deliver baaki — Oracle list me ab nahi aate */
    private function pendingLocalShipments(string $storeOrg, array $skip): array
    {
        if (!$this->hasReceiptTable()) return [];

        return $this->receiptDb()->table('store_receipts as r')
            ->join('store_receipt_lines as l', 'l.store_receipt_id', '=', 'r.id')
            ->where('r.organization_code', $storeOrg)
            ->whereNotNull('r.receipt_number')
            ->whereIn('r.status', ['RECEIVING', 'RECEIVED', 'INSPECTING', 'INSPECTED', 'DELIVERING', 'FAILED', 'NEEDS_REVIEW'])
            ->when($skip, fn ($q) => $q->whereNotIn('r.shipment_number', $skip))
            ->where('l.received_qty', '>', 0)
            ->groupBy('r.id', 'r.shipment_number', 'r.shipment_header_id', 'r.from_organization_code', 'r.status', 'r.failed_step', 'r.received_at')
            ->orderByDesc('r.received_at')
            ->get([
                'r.id', 'r.shipment_number', 'r.shipment_header_id', 'r.from_organization_code', 'r.status', 'r.failed_step',
                DB::raw('COUNT(l.id) as line_count'),
                DB::raw('COUNT(DISTINCT l.item_number) as item_count'),
                DB::raw('SUM(l.received_qty) as total_qty'),
                DB::raw('MAX(l.routing_header_id) as routing_header_id'),
                DB::raw('MIN(l.routing_header_id) as routing_min'),
                DB::raw("STRING_AGG(CAST(l.transfer_order_number AS NVARCHAR(MAX)), ',') as tos"),
                DB::raw("STRING_AGG(CAST(l.uom_code AS NVARCHAR(MAX)), ',') as uoms"),
            ])
            ->map(fn ($r) => [
                'shipment_number'    => $r->shipment_number,
                'shipment_header_id' => $r->shipment_header_id,
                'from_org'           => $r->from_organization_code,
                'transfer_orders'    => array_values(array_unique(array_filter(explode(',', (string) $r->tos)))),
                'line_count'         => (int) $r->line_count,
                'item_count'         => (int) $r->item_count,
                'total_qty'          => round((float) $r->total_qty, 3),
                'uoms'               => array_values(array_unique(array_filter(explode(',', (string) $r->uoms)))),
                'due_date'           => null,
                'overdue'            => false,
                'routing'            => self::ROUTING[(int) $r->routing_header_id] ?? 'Unknown',
                'mixed_routing'      => (int) $r->routing_header_id !== (int) $r->routing_min,
                'lot_controlled'     => false,
                'serial_controlled'  => false,
                'local_status'       => $this->uiStatus($r->status),
                'local_failed_step'  => $r->failed_step,
                'local_session_id'   => (int) $r->id,
                'local_only'         => true,   // Oracle expected lines me nahi, DB se aaya
            ])->all();
    }

    private function uiStatus(string $status): ?string
    {
        return [
            'DRAFT' => null, 'RECEIVING' => 'IN_PROGRESS', 'INSPECTING' => 'IN_PROGRESS', 'DELIVERING' => 'IN_PROGRESS',
            'RECEIVED' => 'RECEIVED', 'INSPECTED' => 'INSPECTED', 'COMPLETED' => 'COMPLETED',
            'FAILED' => 'FAILED', 'NEEDS_REVIEW' => 'NEEDS_REVIEW',
        ][$status] ?? null;
    }

    private function receiptDb(): \Illuminate\Database\Connection
    {
        return DB::connection(config('wms.receipt_connection', 'sqlsrv'));
    }

    private function hasReceiptTable(): bool
    {
        $conn = config('wms.receipt_connection', 'sqlsrv');
        return Cache::remember("schema:{$conn}.store_receipts", 3600, fn () => Schema::connection($conn)->hasTable('store_receipts'));
    }

    /**
     * Store org dropdown — Oracle inventory organizations se (B2C sync wala api_code: inventory_organizations_lookup).
     * 6 ghante cache. Oracle fail ho to table / WMS_STORE_ORGS list fallback; kuch na mile to [] (UI me text box).
     */
    public function storeOrgs(bool $refresh = false): array
    {
        $cfg = config('wms.store_orgs');

        if (($cfg['source'] ?? 'oracle') === 'oracle') {
            $key = 'store-receipt:oracle-inv-orgs';
            if ($refresh) Cache::forget($key);

            try {
                // Khaali result cache nahi karte — warna 6 ghante tak dropdown khaali rahega
                $orgs = Cache::get($key);
                if (!$orgs) {
                    $orgs = $this->oracleInventoryOrgs($cfg);
                    if ($orgs) Cache::put($key, $orgs, 6 * 3600);
                    else Log::warning('Oracle inventory org lookup returned 0 orgs (check exclude list / fields)');
                }
                if ($orgs) return $orgs;
            } catch (\Throwable $e) {
                Log::warning('Oracle inventory org lookup failed: ' . $e->getMessage());
            }
        }

        if (!empty($cfg['table'])) {
            try {
                return DB::connection($cfg['connection'] ?? null)->table($cfg['table'])
                    ->select(["{$cfg['code_column']} as code", ($cfg['name_column'] ?? null) ? "{$cfg['name_column']} as name" : DB::raw("{$cfg['code_column']} as name")])
                    ->whereNotNull($cfg['code_column'])->distinct()->orderBy($cfg['code_column'])
                    ->get()
                    ->map(fn ($r) => ['code' => strtoupper(trim($r->code)), 'name' => trim((string) $r->name)])
                    ->filter(fn ($r) => $r['code'] !== '')->unique('code')->values()->all();
            } catch (\Throwable $e) {
                Log::warning('Store org table load failed: ' . $e->getMessage());
            }
        }

        return collect(explode(',', (string) ($cfg['list'] ?? '')))
            ->map(fn ($c) => strtoupper(trim($c)))->filter()->unique()
            ->map(fn ($c) => ['code' => $c, 'name' => $c])->values()->all();
    }

    private function oracleInventoryOrgs(array $cfg): array
    {
        $exclude = collect(explode(',', (string) ($cfg['exclude'] ?? '')))->map(fn ($c) => strtoupper(trim($c)))->filter()->flip();

        $all    = [];
        $offset = 0;
        $page   = 0;
        do {
            // onlyData string 'true' — boolean bhejne par Oracle ko "1" jaata hai (B2C sync me yahi fix kiya tha)
            $res = $this->get(config('wms.store_orgs.api_code', 'inventory_organizations_lookup'), [
                'onlyData' => 'true',
                'limit'    => 500,
                'offset'   => $offset,
                'fields'   => 'OrganizationId,OrganizationCode,OrganizationName',
            ], ['operation' => 'INVENTORY_ORGS']);

            $all     = array_merge($all, $res['items'] ?? []);
            $offset += 500;
            $page++;
        } while (!empty($res['hasMore']) && $page < 10);

        return collect($all)
            ->filter(fn ($o) => !empty($o['OrganizationCode']) && !isset($exclude[strtoupper($o['OrganizationCode'])]))
            ->map(fn ($o) => [
                'code' => strtoupper(trim($o['OrganizationCode'])),
                'name' => trim((string) ($o['OrganizationName'] ?? '')),
                'id'   => $o['OrganizationId'] ?? null,
            ])
            ->unique('code')->sortBy('code')->values()->all();
    }
}