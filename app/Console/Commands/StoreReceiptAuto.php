<?php

namespace App\Console\Commands;

use App\Http\Controllers\StoreShipmentReceiveController;
use App\Services\Oracle\ApprovedShipmentService;
use App\Services\Oracle\StoreIncomingShipmentService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Store receipt automation (short term): approved shipments ko Receive -> Inspect -> Deliver tak chalata hai.
 * Ek run me har shipment ka sirf ek step aage badhta hai (wait nahi); poora chain 3 runs me.
 *
 *   php artisan store-receipt:auto --dry-run     (kuch Oracle ko nahi bhejta)
 *   php artisan store-receipt:auto --org=BOM7
 *
 * Switch + settings: api_configs row STORE_RECEIPT_AUTO (is_active, default_body JSON).
 * Ownership: sirf wahi receipts aage badhte hain jinka received_by = system user_id.
 * FAILED / NEEDS_REVIEW ko ye dobara nahi chhuta (duplicate receipt ka risk) — UI se retry hoga.
 */
class StoreReceiptAuto extends Command
{
    protected $signature = 'store-receipt:auto
                            {--org= : Sirf ek org (default: settings ke orgs, khali = saare)}
                            {--dry-run : Kuch Oracle ko nahi bhejta, sirf batata hai}
                            {--max-seconds=240 : Is se zyada chale to nayi shipment start nahi karta}';

    protected $description = 'Auto Receive -> Inspect -> Deliver for warehouse-approved store shipments';

    private const API_CODE   = 'STORE_RECEIPT_AUTO';
    private const SKIP_HOURS = 6;

    public function __construct(
        private StoreIncomingShipmentService $incoming,
        private ApprovedShipmentService $approved,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $started = microtime(true);
        $dry     = (bool) $this->option('dry-run');
        $maxSec  = (int) $this->option('max-seconds');

        $cfg = DB::connection('sqlsrv')->table('cpdb.dbo.api_configs')->where('api_code', self::API_CODE)->first();
        if (!$cfg) {
            $this->error('api_configs row ' . self::API_CODE . ' not found');
            return self::FAILURE;
        }
        if ((int) $cfg->is_active !== 1 && !$dry) {
            $this->line('Automation is OFF (api_configs ' . self::API_CODE . ' is_active = 0)');
            return self::SUCCESS;
        }

        $s      = json_decode((string) $cfg->default_body, true) ?: [];
        $userId = (int) ($s['user_id'] ?? 0);
        $user   = null;

        if ($userId) {
            $model = config('auth.providers.users.model', \App\Models\User::class);
            $user  = $model::find($userId);
        }
        if (!$user && !$dry) {
            $this->error('settings user_id missing or user not found');
            return self::FAILURE;
        }

        $lock = Cache::lock('store-receipt-auto', 1800);
        if (!$lock->get()) {
            $this->line('Another run is still in progress, skipping');
            return self::SUCCESS;
        }

        try {
            foreach ($this->orgs($s) as $org) {
                $stats = $this->processOrg($org, $s, $user, $dry, $started, $maxSec);
                $this->info(sprintf('[%s] advanced=%d received=%d skipped=%d blocked=%d',
                    $org, $stats['advanced'], $stats['received'], $stats['skipped'], $stats['blocked']));
                Log::info('store-receipt:auto', ['org' => $org, 'dry' => $dry] + $stats);
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function orgs(array $s): array
    {
        if ($o = $this->option('org')) {
            return [strtoupper(trim((string) $o))];
        }

        $list = collect($s['orgs'] ?? [])->map(fn ($c) => strtoupper(trim((string) $c)))->filter()->unique()->values()->all();
        if ($list) return $list;

        return array_column($this->incoming->storeOrgs(), 'code');   // khali = saare store orgs
    }

    private function processOrg(string $org, array $s, $user, bool $dry, float $started, int $maxSec): array
    {
        $stats = ['advanced' => 0, 'received' => 0, 'skipped' => 0, 'blocked' => 0];
        $db    = DB::connection(config('wms.receipt_connection', 'sqlsrv'));

        /* ---- A. Automation ke apne receipts ko agla step ---- */
        if ($user) {
            $owned = $db->table('store_receipts')
                ->where('organization_code', $org)->where('received_by', $user->id)
                ->whereIn('status', ['RECEIVED', 'INSPECTED'])->whereNull('progress_phase')
                ->orderBy('id')->get(['id', 'shipment_number', 'status']);

            foreach ($owned as $r) {
                $method = $r->status === 'RECEIVED' ? 'inspect' : 'deliver';

                if ($dry) { $this->line("  WOULD {$method} {$r->shipment_number}"); continue; }

                [$code, $msg] = $this->callStep($method, $org, $r->shipment_number, $user);
                if ($code === 202) {
                    $stats['advanced']++;
                    $this->line("  {$method} queued: {$r->shipment_number}");
                } else {
                    $stats['blocked']++;
                    $this->warn("  {$method} {$r->shipment_number} -> {$code} {$msg}");
                }
            }

            // Jo automation ke receipts atak gaye (UI se dekhne hain)
            $stuck = $db->table('store_receipts')
                ->where('organization_code', $org)->where('received_by', $user->id)
                ->whereIn('status', ['FAILED', 'NEEDS_REVIEW'])->where('updated_at', '>=', now()->subDays(3))
                ->orderByDesc('id')->limit(20)->get(['shipment_number', 'status', 'failed_step']);
            foreach ($stuck as $r) {
                $stats['blocked']++;
                $this->warn("  needs attention in UI: {$r->shipment_number} ({$r->status} at {$r->failed_step})");
            }
        }

        /* ---- B. Naye approved shipments ka Receive ---- */
        $from = now()->subDays((int) ($s['lookback_days'] ?? 7))->toDateString();
        $to   = now()->addDays((int) ($s['lookahead_days'] ?? 0))->toDateString();

        try {
            $data        = $this->incoming->incomingShipments($org, false, $from, $to);   // approved + Oracle expected only
            $approvedMap = $this->approved->approvedShipments($org);
        } catch (Throwable $e) {
            Log::error("store-receipt:auto list failed for {$org}: {$e->getMessage()}");
            $this->error("  [{$org}] could not load shipments: " . mb_substr($e->getMessage(), 0, 200));
            return $stats;
        }

        $minAge = (int) ($s['min_age_minutes'] ?? 120);
        $max    = (int) ($s['max_new_per_run'] ?? 5);
        $done   = 0;

        $candidates = collect($data['shipments'])
            ->filter(fn ($x) => empty($x['local_status']) && empty($x['local_only']))
            ->values();

        foreach ($candidates as $x) {
            $no = (string) $x['shipment_number'];

            if ($done >= $max) { $stats['skipped']++; continue; }
            if ((microtime(true) - $started) > $maxSec) { $stats['skipped']++; continue; }
            if (Cache::has("store-receipt-auto:skip:{$org}:{$no}")) { $stats['skipped']++; continue; }

            // Approval ke N minute baad hi (maal store par pahunchne ka time)
            if ($minAge > 0) {
                $on = array_key_exists($no, $approvedMap) ? $approvedMap[$no] : null;
                if (!$on) { $stats['skipped']++; continue; }   // approved_on nahi mila = age verify nahi ho sakti
                $ageMin = (now()->getTimestamp() - Carbon::parse($on, config('app.timezone'))->getTimestamp()) / 60;
                if ($ageMin < $minAge) { $stats['skipped']++; continue; }
            }

            if ($dry) { $this->line("  WOULD receive {$no}"); $done++; continue; }

            [$code, $msg] = $this->callStep('receive', $org, $no, $user);
            $done++;

            if ($code === 202) {
                $stats['received']++;
                $this->line("  receive sent: {$no}");
            } else {
                $stats['blocked']++;
                // Har run me wahi fail na ho (lot missing etc.) — 6 ghante skip, UI se dekho
                Cache::put("store-receipt-auto:skip:{$org}:{$no}", $msg, now()->addHours(self::SKIP_HOURS));
                $this->warn("  receive {$no} -> {$code} {$msg}");
                Log::warning("store-receipt:auto receive {$no} ({$org}) -> {$code} {$msg}");
            }
        }

        return $stats;
    }

    /** Controller method ko system user ke naam se call: [http code, message] */
    private function callStep(string $method, string $org, string $shipment, $user): array
    {
        $request = Request::create("/store-receipt/shipments/{$shipment}/{$method}", 'POST', ['org' => $org]);
        $request->setUserResolver(fn () => $user);

        try {
            $res  = app(StoreShipmentReceiveController::class)->{$method}($request, $shipment);
            $data = method_exists($res, 'getData') ? (array) $res->getData(true) : [];
            return [$res->getStatusCode(), (string) ($data['message'] ?? '')];
        } catch (HttpExceptionInterface $e) {
            return [$e->getStatusCode(), $e->getMessage()];
        } catch (Throwable $e) {
            Log::error("store-receipt:auto {$method} {$shipment}: {$e->getMessage()}");
            return [500, mb_substr($e->getMessage(), 0, 300)];
        }
    }
}