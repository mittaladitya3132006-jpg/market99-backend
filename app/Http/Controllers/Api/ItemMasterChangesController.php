<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppSettingsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * CENTRAL: item master changes for the terminals (incremental item master sync).
 *
 *   GET /api/sync/item-master/changes?since=2026-11-06 11:14:27&after=<itemCode>&limit=2000
 *
 *   since  only items whose last_update (the .tech change time kept by ItemMasterSyncService) is >= since.
 *          Without it every item is returned (mode "full").
 *   after  paging cursor: the next_after of the previous page ('' for the first page).
 *   limit  items per page, default 2000, at most 5000.
 *
 * The old GET /sync/item-master is NOT touched: old terminals keep working.
 *
 * basicRate and purchaseRate (the BUYING prices) are sent only while the switch "item_master.send_cost_rates" is ON
 * (POS Settings page). Every answer says what it did: cost_rates_included (true/false) and cost_version (+1 on every
 * change of the switch), so a terminal knows to refresh once when the switch changes and to clear what it holds when it is OFF.
 *
 * Route (routes/api.php, inside the SAME middleware group as /sync/item-master):
 *   Route::get('/sync/item-master/changes', [ItemMasterChangesController::class, 'index'])->middleware('throttle:120,1');
 */
class ItemMasterChangesController extends Controller
{
    private const DEFAULT_LIMIT = 2000;
    private const MAX_LIMIT     = 5000;

    // What a terminal needs, plus the change time.
    private const COLUMNS = [
        'itemCode', 'itemName', 'itemDesc', 'printDesc', 'department', 'category', 'subCategory', 'material', 'brand',
        'priceRange', 'gstCategory', 'taxRate', 'activeInactive', 'basicRate', 'purchaseRate', 'saleRate', 'mrp', 'hsn_code',
        'last_update',
    ];
    // The BUYING prices: every cashier PC can open the browser's network tab or its local database, so they leave central
    // only while the switch is ON. The terminal does not read them for billing.
    private const COST_COLUMNS = ['basicRate', 'purchaseRate'];
    private const NUMBERS      = ['taxRate', 'basicRate', 'purchaseRate', 'saleRate', 'mrp'];

    public function __construct(private AppSettingsService $settings)
    {
    }

    /** The switch, read ONCE per request. Anything wrong = OFF (no buying prices). */
    private function costSetting(): array
    {
        try {
            $c = $this->settings->itemMasterCost();

            return ['send' => (bool) ($c['send'] ?? false), 'version' => (int) ($c['version'] ?? 0)];
        } catch (Throwable $e) {
            return ['send' => false, 'version' => 0];
        }
    }

    private function columns(bool $withCost): array
    {
        return $withCost ? self::COLUMNS : array_values(array_diff(self::COLUMNS, self::COST_COLUMNS));
    }

    public function index(Request $request)
    {
        $cost    = $this->costSetting();
        $columns = $this->columns($cost['send']);

        try {
            $since = $this->parseSince($request->query('since'));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $after = trim((string) $request->query('after', ''));
        if (strlen($after) > 100) {
            return response()->json(['success' => false, 'message' => 'invalid after'], 422);
        }

        $limit = (int) $request->query('limit', self::DEFAULT_LIMIT);
        if ($limit <= 0) {
            $limit = self::DEFAULT_LIMIT;
        }
        $limit = min($limit, self::MAX_LIMIT);

        try {
            $q = DB::table('m99itemmaster')->select($columns);
            if ($since !== null) {
                $q->where('last_update', '>=', $since['sql']);
            }
            if ($after !== '') {
                $q->where('itemCode', '>', $after);
            }
            $rows = $q->orderBy('itemCode')->limit($limit + 1)->get();   // one more than asked: tells exactly whether there is a next page

            $hasMore = count($rows) > $limit;
            $page    = [];
            foreach ($rows as $i => $row) {
                if ($i >= $limit) {
                    break;
                }
                $page[] = $this->shape((array) $row, $columns);
            }

            $answer = [
                'success'    => true,
                'mode'       => $since === null ? 'full' : 'incremental',
                'since_used' => $since['text'] ?? null,
                'count'      => count($page),
                'has_more'   => $hasMore,
                'next_after' => $hasMore && $page ? end($page)['itemCode'] : null,
                'server_time' => Carbon::now()->format('Y-m-d H:i:s'),
                'cost_rates_included' => $cost['send'],
                'cost_version'        => $cost['version'],
                'data'       => $page,
            ];

            // the totals are only needed once per sync: on the first page
            if ($after === '') {
                $m = DB::table('m99itemmaster');
                if ($since !== null) {
                    $m->where('last_update', '>=', $since['sql']);
                }
                $answer['matching_total'] = (int) $m->count();
                $answer['catalog_total']  = (int) DB::table('m99itemmaster')->count();
            }

            return response()->json($answer);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['success' => false, 'message' => 'item master changes could not be read'], 500);
        }
    }

    /** @return array{sql:string,text:string}|null  sql uses the "T" form, which SQL Server reads the same under any DATEFORMAT */
    private function parseSince($value): ?array
    {
        $v = trim((string) ($value ?? ''));
        if ($v === '') {
            return null;
        }
        try {
            $c = Carbon::parse($v);
        } catch (Throwable $e) {
            throw new \InvalidArgumentException('since is invalid. Expected format: Y-m-d H:i:s');
        }

        return ['sql' => $c->format('Y-m-d\TH:i:s'), 'text' => $c->format('Y-m-d H:i:s')];
    }

    private function shape(array $r, array $columns): array
    {
        $out = [];
        foreach ($columns as $c) {
            $v = $r[$c] ?? null;
            if (in_array($c, self::NUMBERS, true)) {
                $out[$c] = $v === null || $v === '' ? 0.0 : (float) $v;
            } elseif ($c === 'last_update') {
                $out[$c] = $v === null || $v === '' ? null : Carbon::parse((string) $v)->format('Y-m-d H:i:s');
            } else {
                $out[$c] = $v === null ? '' : (string) $v;
            }
        }

        return $out;
    }
}