<?php

namespace App\Http\Controllers;

use App\Jobs\PushStockMovementToOracleJob;
use App\Models\OnHandStock;
use App\Models\StockMovement;
use App\Models\StockMovementLine;
use App\Services\OracleOrgResolver;
use App\Services\StockMovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class StockMovementController extends Controller
{
    // Must match the marker used by StockMovementOraclePushService
    private const UNCERTAIN = 'UNCERTAIN:';

    // Sentinel for "no locator" in API params (an empty string would be turned into null by Laravel)
    private const NO_LOCATOR = '-NO LOCATOR-';

    /** GET /stock-movements */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'org_code'  => 'nullable|string|max:30',
            'status'    => 'nullable|in:PENDING,PUSHED,PARTIAL,FAILED,CANCELLED',
            'search'    => 'nullable|string|max:40',
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date',
            'per_page'  => 'nullable|integer|min:1|max:100',
        ]);

        $q = StockMovement::query()
            ->select('stock_movements.*')
            ->addSelect([
                'lines_count' => StockMovementLine::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('movement_id', 'stock_movements.id'),
            ])
            ->when($v['org_code'] ?? null, fn ($q, $x) => $q->where('org_code', $x))
            ->when($v['status'] ?? null, fn ($q, $x) => $q->where('status', $x))
            ->when($v['search'] ?? null, fn ($q, $x) => $q->where('movement_no', 'like', '%' . $x . '%'))
            ->when($v['date_from'] ?? null, fn ($q, $x) => $q->whereDate('created_at', '>=', $x))
            ->when($v['date_to'] ?? null, fn ($q, $x) => $q->whereDate('created_at', '<=', $x))
            ->orderByDesc('id');

        return response()->json($q->paginate((int) ($v['per_page'] ?? 25)));
    }

    /** GET /stock-movements/{id} */
    public function show(int $id): JsonResponse
    {
        $movement = StockMovement::findOrFail($id);

        return response()->json(['data' => $this->present($movement)]);
    }

    /** POST /stock-movements */
    public function store(Request $request, StockMovementService $service): JsonResponse
    {
        $data = $request->validate([
            'uuid'                     => 'required|uuid',
            'org_code'                 => 'required|string|max:30',
            'remarks'                  => 'nullable|string|max:500',
            'lines'                    => 'required|array|min:1|max:200',
            'lines.*.on_hand_stock_id' => 'required|integer',
            'lines.*.to_subinventory'  => 'required|string|max:30',
            'lines.*.to_locator'       => 'nullable|string|max:60',
            'lines.*.qty'              => 'required|numeric|gt:0',
        ]);

        // Locator: null / '-NO LOCATOR-' = ''  (On_Hand_Stock convention)
        foreach ($data['lines'] as $i => $line) {
            $data['lines'][$i]['to_locator'] = $this->locatorValue($line['to_locator'] ?? '');
        }

        // The service throws ValidationException (422) itself: stock / locator / same-location checks
        $res = $service->create($data, $request->user()?->id);

        /** @var StockMovement $movement */
        $movement  = $res['movement'];
        $duplicate = (bool) $res['duplicate'];

        // New movement, or a duplicate request whose first dispatch never happened (attempts = 0)
        if (!$duplicate || ($movement->status === 'PENDING' && (int) $movement->attempts === 0)) {
            PushStockMovementToOracleJob::dispatch($movement->id);
        }

        return response()->json([
            'message'   => $duplicate ? 'This request was already received.' : 'Movement created, Oracle push is queued.',
            'duplicate' => $duplicate,
            'data'      => $this->present($movement),
        ], $duplicate ? 200 : 201);
    }

    /** POST /stock-movements/{id}/retry   body: { oracle_checked?: bool } */
    public function retry(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['oracle_checked' => 'sometimes|boolean']);
        $oracleChecked = (bool) ($v['oracle_checked'] ?? false);

        $movement = StockMovement::findOrFail($id);

        abort_unless(
            in_array($movement->status, ['PENDING', 'FAILED', 'PARTIAL'], true),
            409,
            "A movement with status {$movement->status} cannot be retried."
        );

        $lines = StockMovementLine::where('movement_id', $id)
            ->whereIn('status', ['PENDING', 'FAILED'])
            ->get();

        abort_if($lines->isEmpty(), 409, 'There is no pending/failed line to push.');

        $uncertain = $lines->filter(fn ($l) => str_starts_with((string) $l->error_message, self::UNCERTAIN))->values();

        if ($uncertain->isNotEmpty() && !$oracleChecked) {
            return response()->json([
                'message'         => 'Some lines are UNCERTAIN (Oracle may or may not have processed them). Check Oracle first; only if the transfer did NOT happen there, retry with oracle_checked=true.',
                'uncertain_lines' => $uncertain->pluck('id'),
            ], 409);
        }

        PushStockMovementToOracleJob::dispatch($id, $oracleChecked);

        return response()->json(['message' => 'Retry queued.'], 202);
    }

    /** POST /stock-movements/{id}/cancel   body: { oracle_checked?: bool } */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['oracle_checked' => 'sometimes|boolean']);
        $oracleChecked = (bool) ($v['oracle_checked'] ?? false);

        // Same lock as the push service: no cancel while a push is running
        $lock = Cache::lock("stock-movement-push:{$id}", 60);
        abort_unless($lock->get(), 409, 'The Oracle push for this movement is running right now, try again in a moment.');

        try {
            DB::transaction(function () use ($id, $oracleChecked) {
                $movement = StockMovement::lockForUpdate()->findOrFail($id);

                abort_unless(
                    in_array($movement->status, ['PENDING', 'FAILED'], true),
                    409,
                    "A movement with status {$movement->status} cannot be cancelled."
                );

                $lines = StockMovementLine::where('movement_id', $id)->lockForUpdate()->get();

                abort_if(
                    $lines->contains('status', 'PUSHED'),
                    409,
                    'Some lines are already pushed to Oracle, the whole movement cannot be cancelled.'
                );

                $hasUncertain = $lines->contains(
                    fn ($l) => str_starts_with((string) $l->error_message, self::UNCERTAIN)
                );

                abort_if(
                    $hasUncertain && !$oracleChecked,
                    409,
                    'Some lines are UNCERTAIN. Confirm in Oracle that the transfer did not happen, then cancel with oracle_checked=true.'
                );

                foreach ($lines as $line) {
                    if (!in_array($line->status, ['PENDING', 'FAILED'], true)) {
                        continue;
                    }

                    if ($line->on_hand_stock_id) {
                        $row = OnHandStock::lockForUpdate()->find($line->on_hand_stock_id);
                        if ($row) {
                            $row->reserved_qty = max(0, round((float) $row->reserved_qty - (float) $line->qty, 3));
                            $row->save();
                        }
                    }

                    $line->forceFill(['status' => 'CANCELLED'])->save();
                }

                $movement->forceFill(['status' => 'CANCELLED', 'error_message' => null])->save();
            });
        } finally {
            $lock->release();
        }

        return response()->json([
            'message' => 'Movement cancelled, reserved quantity released.',
            'data'    => $this->present(StockMovement::findOrFail($id)),
        ]);
    }

    /** '-NO LOCATOR-' (On_Hand_Stock convention) means '' in the table */
    private function locatorValue(?string $v): string
    {
        $v = trim((string) $v);

        return strcasecmp($v, self::NO_LOCATOR) === 0 ? '' : $v;
    }

    private function stockColumns(): array
    {
        $cols = ['id', 'org_code', 'item_code', 'subinventory_code', 'locator_code', 'lot_no', 'onhand_qty', 'reserved_qty', 'uom'];
        if (Schema::hasColumn('On_Hand_Stock', 'item_description')) {
            $cols[] = 'item_description';
        }

        return $cols;
    }

    /** GET /stock-movements/stock?org_code=&q=&subinventory=&locator=&limit=  (UI search picker) */
    public function stock(Request $request): JsonResponse
    {
        $v = $request->validate([
            'org_code'     => 'required|string|max:30',
            'q'            => 'nullable|string|max:60',
            'subinventory' => 'nullable|string|max:30',
            'locator'      => 'nullable|string|max:60', // '-NO LOCATOR-' = no locator; omit = any locator
            'limit'        => 'nullable|integer|min:1|max:100',
        ]);

        $search  = $v['q'] ?? null;
        $hasDesc = Schema::hasColumn('On_Hand_Stock', 'item_description');

        $rows = OnHandStock::query()
            ->select($this->stockColumns())
            ->selectRaw('(onhand_qty - reserved_qty) AS available_qty')
            ->where('org_code', $v['org_code'])
            ->whereRaw('(onhand_qty - reserved_qty) > 0')
            ->when($v['subinventory'] ?? null, fn ($w, $x) => $w->where('subinventory_code', $x))
            ->when(
                array_key_exists('locator', $v) && $v['locator'] !== null,
                fn ($w) => $w->where('locator_code', $this->locatorValue($v['locator']))
            )
            ->when($search, function ($w) use ($search, $hasDesc) {
                $w->where(function ($x) use ($search, $hasDesc) {
                    $x->where('item_code', 'like', $search . '%')->orWhere('lot_no', $search);
                    if ($hasDesc && mb_strlen($search) >= 3) {
                        $x->orWhere('item_description', 'like', '%' . $search . '%');
                    }
                });
            })
            ->orderBy('item_code')
            ->orderBy('id')
            ->limit((int) ($v['limit'] ?? 50))
            ->get();

        return response()->json(['data' => $rows]);
    }

    /**
     * POST /stock-movements/stock/lookup
     * Pasted list of item codes -> matching stock rows (all lots) in ONE source subinventory/locator.
     * Body: { org_code, subinventory, locator ('-NO LOCATOR-' for none), codes: [...] }
     */
    public function lookup(Request $request): JsonResponse
    {
        $v = $request->validate([
            'org_code'     => 'required|string|max:30',
            'subinventory' => 'required|string|max:30',
            'locator'      => 'required|string|max:60',
            'codes'        => 'required|array|min:1|max:500',
            'codes.*'      => 'required|string|max:60',
        ]);

        // Excel can drop leading zeros (078206010017 -> 78206010017): match on the zero-stripped form
        $norm = fn (string $c) => ltrim(strtoupper(trim($c)), '0');

        $requested = []; // normalized => original as pasted
        $notFound  = [];
        foreach ($v['codes'] as $c) {
            $c = trim($c);
            if ($c === '') {
                continue;
            }
            $key = $norm($c);
            if ($key === '') {
                $notFound[] = $c;
                continue;
            }
            $requested[$key] ??= $c;
        }

        if (!$requested) {
            return response()->json(['data' => [], 'not_found' => $notFound, 'requested' => 0, 'truncated' => false]);
        }

        $keys  = array_map('strval', array_keys($requested));
        $place = implode(',', array_fill(0, count($keys), 'CAST(? AS NVARCHAR(60))'));

        $rows = OnHandStock::query()
            ->select($this->stockColumns())
            ->selectRaw('(onhand_qty - reserved_qty) AS available_qty')
            ->where('org_code', $v['org_code'])
            ->where('subinventory_code', $v['subinventory'])
            ->where('locator_code', $this->locatorValue($v['locator']))
            ->whereRaw('(onhand_qty - reserved_qty) > 0')
            ->whereRaw("UPPER(SUBSTRING(item_code, PATINDEX('%[^0]%', item_code + 'x'), 60)) IN ($place)", $keys)
            ->orderBy('item_code')
            ->orderBy('lot_no')
            ->orderBy('id')
            ->limit(1000)
            ->get();

        $foundKeys = $rows->map(fn ($r) => $norm((string) $r->item_code))->unique()->flip();

        foreach ($requested as $key => $orig) {
            if (!isset($foundKeys[$key])) {
                $notFound[] = $orig; // no such item here, or nothing available to move
            }
        }

        return response()->json([
            'data'      => $rows,
            'not_found' => $notFound,
            'requested' => count($requested) + count(array_filter($notFound, fn ($x) => $norm($x) === '')),
            'truncated' => $rows->count() >= 1000,
        ]);
    }

    /** GET /stock-movements/locations?org_code=WHM99&with_stock=1  (TEMPORARY: from On_Hand_Stock until a locator master exists) */
    public function locations(Request $request): JsonResponse
    {
        $v = $request->validate([
            'org_code'   => 'required|string|max:30',
            'with_stock' => 'nullable|boolean', // send 1/0: only locations with available stock (SOURCE picker)
        ]);

        $rows = OnHandStock::query()
            ->where('org_code', $v['org_code'])
            ->when(!empty($v['with_stock']), fn ($w) => $w->whereRaw('(onhand_qty - reserved_qty) > 0'))
            ->select('subinventory_code', 'locator_code')
            ->distinct()
            ->orderBy('subinventory_code')
            ->orderBy('locator_code')
            ->get();

        return response()->json(['data' => $rows]);
    }

    /** GET /stock-movements/orgs -> { data: [{ code, name }] }  (orgs that have stock rows, named from Oracle) */
    public function orgs(OracleOrgResolver $resolver): JsonResponse
    {
        $codes = Cache::remember('stock-movements:orgs-with-stock', 300, function () {
            return OnHandStock::query()
                ->distinct()
                ->orderBy('org_code')
                ->pluck('org_code')
                ->all();
        });

        // Names are a nice-to-have: if Oracle is unreachable the dropdown still works with codes only
        $names = [];
        try {
            foreach ($resolver->all() as $o) {
                $names[$o['code']] = $o['name'];
            }
        } catch (Throwable $e) {
            Log::warning('StockMovement orgs: Oracle org names unavailable', ['error' => $e->getMessage()]);
        }

        $data = collect($codes)
            ->map(fn ($code) => ['code' => $code, 'name' => $names[strtoupper(trim((string) $code))] ?? ''])
            ->values();

        return response()->json(['data' => $data]);
    }

    private function present(StockMovement $movement): array
    {
        $lines = StockMovementLine::where('movement_id', $movement->id)->orderBy('id')->get();

        $hasPushed    = $lines->contains('status', 'PUSHED');
        $hasUncertain = $lines->contains(fn ($l) => str_starts_with((string) $l->error_message, self::UNCERTAIN));
        $hasOpen      = $lines->contains(fn ($l) => in_array($l->status, ['PENDING', 'FAILED'], true));

        return array_merge($movement->toArray(), [
            'lines'         => $lines->toArray(),
            'has_uncertain' => $hasUncertain,
            'can_retry'     => in_array($movement->status, ['PENDING', 'FAILED', 'PARTIAL'], true) && $hasOpen,
            'can_cancel'    => in_array($movement->status, ['PENDING', 'FAILED'], true) && !$hasPushed,
        ]);
    }
}