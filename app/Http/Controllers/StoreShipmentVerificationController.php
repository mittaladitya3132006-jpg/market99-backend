<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesStoreOrg;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Physical stock verification — Receive → Inspect → Deliver COMPLETED hone ke baad.
 *
 *   GET    /store-receipt/physical/current                 user ki ACTIVE registration (ya null)
 *   GET    /store-receipt/physical/eligible?org=           COMPLETED shipments jo verify ho sakte hain
 *   POST   /store-receipt/physical/register  {org, shipment_number}
 *   GET    /store-receipt/physical/{id}                    header + items + scans + boxes + stats
 *   POST   /store-receipt/physical/{id}/scan {box_number, code, qty?, confirm?, new_line?, sale_rate?}
 *   GET    /store-receipt/physical/{id}/item-master?code=  shipment me nahi → item master me dhoondho
 *   PATCH  /store-receipt/physical/{id}/scans/{scanId}  {phy_qty, box_number?}     → REVISED
 *   POST   /store-receipt/physical/{id}/scans/{scanId}/cancel {remarks}         → CANCELLED
 *   POST   /store-receipt/physical/{id}/boxes {box_number}                       box complete
 *   POST   /store-receipt/physical/{id}/submit                                   variance save, lock khulta hai
 *   POST   /store-receipt/physical/{id}/release {reason}                         chhod do (lock khulta hai)
 *   POST   /store-receipt/physical/{id}/sync {scans[], completed_boxes[]}        browser IndexedDB → server (idempotent, client_uuid)
 *
 * Scanning browser me local (IndexedDB) hoti hai — POS jaisa. Ek scan = us box me us item ki poori packed qty.
 * Server sirf sync se scans leta hai; submit server ke synced data par hota hai.
 *
 * Lock: 1 user = 1 ACTIVE shipment, 1 shipment = 1 ACTIVE/SUBMITTED (DB filtered unique index).
 * Oracle me kuch nahi jaata — variance sirf yahan save hota hai.
 */
class StoreShipmentVerificationController extends Controller
{
    use ResolvesStoreOrg;

    private const EPS  = 0.0001;
    private const LIVE = ['SCANNED', 'NEW_LINE', 'REVISED'];   // CANCELLED ginti me nahi

    /* ================================================================== */
    /*  Registration                                                       */
    /* ================================================================== */

    public function current(Request $request): JsonResponse
    {
        $v = $this->db()->table('store_shipment_verifications')
            ->where('user_id', $this->userId($request))->where('status', 'ACTIVE')->first();

        return response()->json(['verification' => $v ? $this->payload($v->id) : null]);
    }

    public function eligible(Request $request): JsonResponse
    {
        $org = $this->resolveOrg($request);

        $rows = $this->db()->table('store_receipts as r')
            ->leftJoin('store_shipment_verifications as v', function ($j) {
                $j->on('v.organization_code', '=', 'r.organization_code')
                  ->on('v.shipment_number', '=', 'r.shipment_number')
                  ->whereIn('v.status', ['ACTIVE', 'SUBMITTED']);
            })
            ->where('r.organization_code', $org)
            ->where('r.status', 'COMPLETED')
            ->where(fn ($q) => $q->whereNull('v.id')->orWhere('v.status', 'ACTIVE'))
            ->orderByDesc('r.completed_at')
            ->limit(200)
            ->get([
                'r.id as store_receipt_id', 'r.shipment_number', 'r.receipt_number', 'r.from_organization_code',
                'r.total_lines', 'r.total_qty', 'r.completed_at',
                'v.id as verification_id', 'v.user_id as registered_by', 'v.registered_at',
            ]);

        $names = $this->userNames($rows->pluck('registered_by'));
        $rows->each(function ($r) use ($names) { if ($r->registered_by) $r->registered_by = $names[(int) $r->registered_by] ?? null; });

        return response()->json(['shipments' => $rows]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shipment_number' => ['required', 'regex:/^[A-Za-z0-9\-_]{1,30}$/'],
            'auditor'         => ['required', 'string', 'min:2', 'max:150'],
            'emp_id'          => ['required', 'string', 'min:1', 'max:50'],
        ], [
            'auditor.required' => 'Enter the auditor name.',
            'emp_id.required'  => 'Enter the employee ID.',
        ]);
        $org  = $this->resolveOrg($request);
        $uid  = $this->userId($request);

        $mine = $this->db()->table('store_shipment_verifications')->where('user_id', $uid)->where('status', 'ACTIVE')->first();
        if ($mine) {
            abort_if($mine->shipment_number === $data['shipment_number'] && $mine->organization_code === $org, 409,
                "You have already registered shipment {$mine->shipment_number}");
            abort(409, "Finish or release shipment {$mine->shipment_number} before registering another one");
        }

        $r = $this->db()->table('store_receipts')->where('organization_code', $org)
            ->where('shipment_number', $data['shipment_number'])->where('status', '!=', 'CANCELLED')->orderByDesc('id')->first();
        abort_unless($r, 404, "Shipment {$data['shipment_number']} is not received at {$org}");
        abort_unless($r->status === 'COMPLETED', 409,
            "Shipment {$data['shipment_number']} is {$r->status} — receive, inspect and deliver must finish before physical verification");

        $other = $this->db()->table('store_shipment_verifications')->where('organization_code', $org)
            ->where('shipment_number', $data['shipment_number'])->whereIn('status', ['ACTIVE', 'SUBMITTED'])->first();
        if ($other) {
            abort(409, $other->status === 'SUBMITTED'
                ? "Shipment {$data['shipment_number']} is already verified"
                : "Shipment {$data['shipment_number']} is registered by " . ($this->userNames([$other->user_id])[(int) $other->user_id] ?? 'another user'));
        }

        try {
            $id = $this->db()->table('store_shipment_verifications')->insertGetId([
                'store_receipt_id'  => $r->id,
                'organization_code' => $org,
                'shipment_number'   => $data['shipment_number'],
                'user_id'           => $uid,
                'device_id'         => $this->deviceId($request),
                'auditor'           => trim($data['auditor']),
                'emp_id'            => strtoupper(trim($data['emp_id'])),
                'status'            => 'ACTIVE',
                'registered_at'     => now(),
            ]);
        } catch (QueryException $e) {
            // Do click / do log ek saath: filtered unique index ne roka
            abort(409, 'This shipment or your account already has an active registration. Reload and try again.');
        }

        return response()->json(['verification' => $this->payload($id)], 201);
    }

    public function release(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:250']]);
        $v = $this->verification($request, $id, true);

        $this->db()->table('store_shipment_verifications')->where('id', $v->id)->where('status', 'ACTIVE')->update([
            'status' => 'RELEASED', 'release_reason' => trim($data['reason']), 'released_by' => $this->userLabel($request),
            'released_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => "Shipment {$v->shipment_number} released"]);
    }

    /* ================================================================== */
    /*  Read                                                               */
    /* ================================================================== */

    public function show(Request $request, int $id): JsonResponse
    {
        $this->verification($request, $id, false, true);
        return response()->json(['verification' => $this->payload($id)]);
    }

    /** Shipment me nahi wala item — item master me dhoondho (UI "Search in Item Master") */
    public function itemMaster(Request $request, int $id): JsonResponse
    {
        $this->verification($request, $id);
        $code = strtoupper(trim((string) $request->query('code')));
        abort_unless($code !== '' && strlen($code) <= 60, 422, 'Item code is required');

        $item = $this->masterItems([$code])[$code] ?? null;
        abort_unless($item, 404, "Item code {$code} is invalid");

        return response()->json(['item' => $item]);
    }

    /* ================================================================== */
    /*  Scanning                                                           */
    /* ================================================================== */

    public function scan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'box_number' => ['required', 'string', 'max:60'],
            'code'       => ['required', 'string', 'max:100'],
            'qty'        => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'confirm'    => ['nullable', 'boolean'],   // duplicate item par qty ke saath dobara
            'new_line'   => ['nullable', 'boolean'],   // shipment me nahi — item master se
            'sale_rate'  => ['nullable', 'numeric', 'min:0', 'max:10000000'],
        ]);

        $v    = $this->verification($request, $id);
        $box  = strtoupper(trim($data['box_number']));
        $code = strtoupper(trim($data['code']));
        $user = $this->userLabel($request);

        $this->assertBox($v, $box);

        return $this->db()->transaction(function () use ($v, $box, $code, $data, $user) {
            // Ek verification ke scans serialize (do tab / double Enter)
            $this->db()->table('store_shipment_verifications')->where('id', $v->id)->lockForUpdate()->first();

            $shipped = $this->shippedItems($v->store_receipt_id);
            $line    = $shipped[$code] ?? null;
            $qty     = isset($data['qty']) ? round((float) $data['qty'], 4) : null;

            /* ---- Shipment me nahi ---- */
            if (!$line) {
                if (empty($data['new_line'])) {
                    return response()->json(['not_in_shipment' => true, 'code' => $code,
                        'message' => "Item {$code} is not in shipment {$v->shipment_number}"], 404);
                }
                $m = $this->masterItems([$code])[$code] ?? null;
                abort_unless($m, 422, "Item code {$code} is invalid");
                abort_unless($qty, 422, 'Enter the physical quantity');

                $scanId = $this->insertScan($v->id, [
                    'item_number' => $code, 'scanned_code' => $code, 'box_number' => $box,
                    'phy_qty' => $qty, 'sys_qty' => 0, 'in_shipment' => 0, 'status' => 'NEW_LINE',
                    'sale_rate' => $data['sale_rate'] ?? $m['rate'], 'item_description' => $m['desc'], 'scanned_by' => $user,
                ]);
                return response()->json(['scan_id' => $scanId, 'message' => 'New line added'] + ['verification' => $this->payload($v->id)], 201);
            }

            /* ---- Shipment me hai ---- */
            $scannedSoFar = $this->scannedQty($v->id, $code);
            $pending      = max(0, round($line['shipped'] - $scannedSoFar, 4));

            // Pehle bhi scan ho chuka → UI qty ke saath confirm kare (galti se double count na ho)
            if ($scannedSoFar > self::EPS && empty($data['confirm'])) {
                return response()->json([
                    'duplicate' => true, 'item_number' => $code, 'pending' => $pending,
                    'history'   => $this->db()->table('store_shipment_verification_scans')
                        ->where('verification_id', $v->id)->where('item_number', $code)->orderByDesc('id')
                        ->get(['id', 'box_number', 'phy_qty', 'sys_qty', 'status', 'created_at']),
                    'message'   => "Item {$code} is already scanned. Confirm the quantity.",
                ], 409);
            }

            $m      = $this->masterItems([$code])[$code] ?? null;
            $scanId = $this->insertScan($v->id, [
                'item_number' => $code, 'scanned_code' => $code, 'box_number' => $box,
                'phy_qty' => $qty ?? 1, 'sys_qty' => $pending, 'in_shipment' => 1, 'status' => 'SCANNED',
                'sale_rate' => $m['rate'] ?? null, 'item_description' => $line['desc'] ?: ($m['desc'] ?? null), 'scanned_by' => $user,
            ]);

            return response()->json(['scan_id' => $scanId, 'message' => 'Item scanned'] + ['verification' => $this->payload($v->id)], 201);
        });
    }

    public function revise(Request $request, int $id, int $scanId): JsonResponse
    {
        $data = $request->validate([
            'phy_qty'    => ['required', 'numeric', 'gt:0', 'max:100000'],
            'box_number' => ['nullable', 'string', 'max:60'],
        ]);
        $v = $this->verification($request, $id);
        $s = $this->scanRow($v->id, $scanId);
        abort_if($s->status === 'CANCELLED', 409, 'A cancelled scan cannot be changed');

        $box = isset($data['box_number']) && trim($data['box_number']) !== '' ? strtoupper(trim($data['box_number'])) : $s->box_number;
        if ($box !== $s->box_number) $this->assertBox($v, $box);

        $this->db()->table('store_shipment_verification_scans')->where('id', $s->id)->update([
            'phy_qty' => round((float) $data['phy_qty'], 4), 'box_number' => $box,
            'status'  => $s->status === 'NEW_LINE' ? 'NEW_LINE' : 'REVISED',
            'revised_by' => $this->userLabel($request), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Quantity updated', 'verification' => $this->payload($v->id)]);
    }

    public function cancelScan(Request $request, int $id, int $scanId): JsonResponse
    {
        $data = $request->validate(['remarks' => ['required', 'string', 'min:2', 'max:250']]);
        $v = $this->verification($request, $id);
        $s = $this->scanRow($v->id, $scanId);
        abort_if($s->status === 'CANCELLED', 409, 'This scan is already cancelled');

        $this->db()->table('store_shipment_verification_scans')->where('id', $s->id)->update([
            'status' => 'CANCELLED', 'remarks' => trim($data['remarks']),
            'cancelled_by' => $this->userLabel($request), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Scan cancelled', 'verification' => $this->payload($v->id)]);
    }

    public function completeBox(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['box_number' => ['required', 'string', 'max:60']]);
        $v   = $this->verification($request, $id);
        $box = strtoupper(trim($data['box_number']));
        $this->assertBox($v, $box, false);

        try {
            $this->db()->table('store_shipment_verification_boxes')->insert([
                'verification_id' => $v->id, 'box_number' => $box,
                'completed_by' => $this->userLabel($request), 'completed_at' => now(),
            ]);
        } catch (QueryException) {
            abort(409, "Box {$box} is already marked complete");
        }

        return response()->json(['message' => "Box {$box} marked complete", 'verification' => $this->payload($v->id)]);
    }

    /* ================================================================== */
    /*  Sync (browser IndexedDB → server)                                  */
    /* ================================================================== */

    /**
     * Local scans ka upsert. client_uuid se idempotent: ek hi scan do baar aaye to update hota hai, insert nahi.
     * Browser poori state bhejta hai (naye + badle hue scans), isliye order ka farak nahi padta.
     */
    public function sync(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'scans'                    => ['present', 'array', 'max:3000'],
            'scans.*.client_uuid'      => ['required', 'string', 'size:36', 'distinct'],
            'scans.*.item_number'      => ['required', 'string', 'max:60'],
            'scans.*.box_number'       => ['required', 'string', 'max:60'],
            'scans.*.phy_qty'          => ['required', 'numeric', 'gt:0', 'max:100000'],
            'scans.*.sys_qty'          => ['required', 'numeric', 'min:0', 'max:100000'],
            'scans.*.in_shipment'      => ['required', 'boolean'],
            'scans.*.sale_rate'        => ['nullable', 'numeric', 'min:0'],
            'scans.*.item_description' => ['nullable', 'string', 'max:240'],
            'scans.*.status'           => ['required', 'in:SCANNED,NEW_LINE,REVISED,CANCELLED'],
            'scans.*.remarks'          => ['nullable', 'string', 'max:250'],
            'scans.*.scanned_at'       => ['nullable', 'date'],
            'device_id'                => ['nullable', 'string', 'max:64'],
            'completed_boxes'          => ['present', 'array', 'max:2000'],
            'completed_boxes.*'        => ['string', 'max:60'],
        ]);

        $v      = $this->verification($request, $id);
        $user   = $this->userLabel($request);
        $device = $this->deviceId($request);

        // Valid boxes / items (shipment ke) — galat data DB me na jaaye
        $lines  = $this->boxLines($v->store_receipt_id);
        $boxes  = $lines->pluck('box_number')->filter()->unique()->values();
        $items  = $lines->pluck('item_number')->unique()->flip();
        $newCodes = collect($data['scans'])->where('in_shipment', false)->pluck('item_number')->map(fn ($c) => strtoupper($c))->unique()->all();
        $master = $this->masterItems($newCodes);

        $errors = [];
        foreach ($data['scans'] as $i => $sc) {
            $code = strtoupper(trim($sc['item_number']));
            $box  = strtoupper(trim($sc['box_number']));
            if (config('wms.verify_box_in_shipment', true) && $boxes->isNotEmpty() && !$boxes->contains($box)) {
                $errors[] = "Scan " . ($i + 1) . ": box {$box} is not part of this shipment";
            }
            if ($sc['in_shipment'] && !isset($items[$code])) $errors[] = "Scan " . ($i + 1) . ": item {$code} is not in this shipment";
            if (!$sc['in_shipment'] && !isset($master[$code])) $errors[] = "Scan " . ($i + 1) . ": item {$code} is not in the item master";
        }
        if ($errors) return response()->json(['message' => 'Some scans are not valid', 'errors' => array_slice($errors, 0, 20)], 422);

        $this->db()->transaction(function () use ($v, $data, $user, $device) {
            $this->db()->table('store_shipment_verifications')->where('id', $v->id)->lockForUpdate()->first();

            $existing = $this->db()->table('store_shipment_verification_scans')->where('verification_id', $v->id)
                ->whereNotNull('client_uuid')->get(['id', 'client_uuid', 'phy_qty', 'box_number', 'status', 'remarks'])->keyBy('client_uuid');

            foreach ($data['scans'] as $sc) {
                $row = [
                    'item_number'      => strtoupper(trim($sc['item_number'])),
                    'scanned_code'     => strtoupper(trim($sc['item_number'])),
                    'box_number'       => strtoupper(trim($sc['box_number'])),
                    'phy_qty'          => round((float) $sc['phy_qty'], 4),
                    'sys_qty'          => round((float) $sc['sys_qty'], 4),
                    'in_shipment'      => $sc['in_shipment'] ? 1 : 0,
                    'sale_rate'        => $sc['sale_rate'] ?? null,
                    'item_description' => isset($sc['item_description']) ? mb_substr($sc['item_description'], 0, 240) : null,
                    'status'           => $sc['status'],
                    'remarks'          => isset($sc['remarks']) ? mb_substr(trim($sc['remarks']), 0, 250) : null,
                ];
                $old = $existing[$sc['client_uuid']] ?? null;

                if (!$old) {
                    $this->db()->table('store_shipment_verification_scans')->insert($row + [
                        'verification_id' => $v->id, 'client_uuid' => $sc['client_uuid'], 'scanned_by' => $user, 'device_id' => $device,
                        'created_at' => !empty($sc['scanned_at']) ? \Carbon\Carbon::parse($sc['scanned_at']) : now(), 'updated_at' => now(),
                    ]);
                    continue;
                }

                // Sirf badla ho tabhi update (audit: kisne revise / cancel kiya)
                $changed = abs((float) $old->phy_qty - $row['phy_qty']) > self::EPS || $old->box_number !== $row['box_number']
                    || $old->status !== $row['status'] || (string) $old->remarks !== (string) $row['remarks'];
                if (!$changed) continue;

                $this->db()->table('store_shipment_verification_scans')->where('id', $old->id)->update($row + [
                    'revised_by'   => $row['status'] === 'REVISED' ? $user : null,
                    'cancelled_by' => $row['status'] === 'CANCELLED' ? $user : null,
                    'updated_at'   => now(),
                ]);
            }

            // completed_boxes = browser ki poori list (source of truth). Reopen kiya box list me nahi hoga → yahan se hatega.
            $want = collect($data['completed_boxes'])->map(fn ($b) => strtoupper(trim($b)))->filter()->unique()->values();
            $done = $this->db()->table('store_shipment_verification_boxes')->where('verification_id', $v->id)->pluck('box_number')->flip();

            foreach ($want as $b) {
                if (isset($done[$b])) continue;
                $this->db()->table('store_shipment_verification_boxes')->insert([
                    'verification_id' => $v->id, 'box_number' => $b, 'completed_by' => $user, 'completed_at' => now(),
                ]);
            }
            $this->db()->table('store_shipment_verification_boxes')->where('verification_id', $v->id)
                ->whereNotIn('box_number', $want->all())->delete();
        });

        $p = $this->payload($v->id);
        return response()->json(['synced' => count($data['scans']), 'stats' => $p['stats'], 'synced_at' => now()->toIso8601String()]);
    }

    /* ================================================================== */
    /*  Submit                                                             */
    /* ================================================================== */

    public function submit(Request $request, int $id): JsonResponse
    {
        $v = $this->verification($request, $id);
        $p = $this->payload($v->id);

        // Jo item ek baar bhi scan nahi hua — pehle scan karo (form ka "pending SKUs" rule)
        $unscanned = collect($p['items'])->where('in_shipment', true)->filter(fn ($i) => $i['scanned'] <= self::EPS)->values();
        if ($unscanned->isNotEmpty()) {
            return response()->json([
                'message'   => $unscanned->count() . ' item code(s) are not scanned yet',
                'unscanned' => $unscanned->map(fn ($i) => ['item_number' => $i['item_number'], 'desc' => $i['desc']]),
            ], 422);
        }

        // Har box complete (✓) mark hona chahiye — shipment ke box numbers hon tabhi
        $allBoxes  = $this->boxLines($v->store_receipt_id)->pluck('box_number')->filter()->unique()->values();
        $doneBoxes = $this->db()->table('store_shipment_verification_boxes')->where('verification_id', $v->id)
            ->pluck('box_number')->map(fn ($b) => strtoupper(trim($b)))->flip();
        $openBoxes = $allBoxes->reject(fn ($b) => isset($doneBoxes[$b]))->values();
        if ($openBoxes->isNotEmpty()) {
            return response()->json([
                'message'          => $openBoxes->count() . ' of ' . $allBoxes->count() . ' box(es) are not marked complete',
                'incomplete_boxes' => $openBoxes,
            ], 422);
        }

        $s = $p['stats'];
        $updated = $this->db()->table('store_shipment_verifications')->where('id', $v->id)->where('status', 'ACTIVE')->update([
            'status' => 'SUBMITTED', 'shipped_qty' => $s['shipped_qty'], 'scanned_qty' => $s['scanned_qty'],
            'short_qty' => $s['short_qty'], 'excess_qty' => $s['excess_qty'],
            'submitted_at' => now(), 'updated_at' => now(),
        ]);
        abort_unless($updated, 409, 'This verification is no longer active');

        return response()->json(['message' => "Shipment {$v->shipment_number} verification submitted", 'verification' => $this->payload($v->id)]);
    }

    /* ================================================================== */
    /*  Helpers                                                            */
    /* ================================================================== */

    /**
     * Registration check: org lock + owner + ACTIVE.
     * $ownerOrAdmin = release ke liye (supervisor bhi kar sake), $readOnly = SUBMITTED bhi dekh sake.
     */
    private function verification(Request $request, int $id, bool $ownerOrAdmin = false, bool $readOnly = false): object
    {
        $v = $this->db()->table('store_shipment_verifications')->where('id', $id)->first();
        abort_unless($v, 404, 'Registration not found');
        abort_if(($locked = $this->lockedOrg($request)) && $v->organization_code !== $locked, 403, 'This shipment belongs to another branch');

        $isOwner = (int) $v->user_id === $this->userId($request);
        // Store user (branch locked) sirf apni; admin / supervisor (branch unlocked) kisi ki bhi release / dekh sakta hai
        $isAdmin = !$this->lockedOrg($request);

        if ($readOnly) {
            abort_unless($isOwner || $isAdmin, 403, 'This shipment is registered by another user');
            return $v;
        }
        abort_unless($isOwner || ($ownerOrAdmin && $isAdmin), 403,
            "Shipment {$v->shipment_number} is registered by " . ($this->userNames([$v->user_id])[(int) $v->user_id] ?? 'another user'));
        abort_unless($v->status === 'ACTIVE', 409, "This verification is {$v->status}");
        return $v;
    }

    private function scanRow(int $vid, int $scanId): object
    {
        $s = $this->db()->table('store_shipment_verification_scans')->where('verification_id', $vid)->where('id', $scanId)->first();
        abort_unless($s, 404, 'Scan not found');
        return $s;
    }

    /** Box shipment ka ho (config) aur complete na ho */
    private function assertBox(object $v, string $box, bool $mustBeOpen = true): void
    {
        abort_if($box === '', 422, 'Enter the box number');

        if ($mustBeOpen) {
            $done = $this->db()->table('store_shipment_verification_boxes')
                ->where('verification_id', $v->id)->where('box_number', $box)->exists();
            abort_if($done, 409, "Box {$box} is already marked complete");
        }

        if (config('wms.verify_box_in_shipment', true)) {
            $boxes = $this->db()->table('store_receipt_lines')->where('store_receipt_id', $v->store_receipt_id)
                ->whereNotNull('box_number')->pluck('box_number')->map(fn ($b) => strtoupper(trim($b)))->unique();
            // Shipment me box numbers hain hi nahi → check skip
            abort_if($boxes->isNotEmpty() && !$boxes->contains($box), 422, "Box {$box} is not part of shipment {$v->shipment_number}");
        }
    }

    private function insertScan(int $vid, array $row): int
    {
        return (int) $this->db()->table('store_shipment_verification_scans')->insertGetId($row + [
            'verification_id' => $vid, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function scannedQty(int $vid, string $item): float
    {
        return round((float) $this->db()->table('store_shipment_verification_scans')
            ->where('verification_id', $vid)->where('item_number', $item)->whereIn('status', self::LIVE)->sum('phy_qty'), 4);
    }

    /** Shipment ke items (item level): ['MM00021130' => ['shipped' => 60, 'desc' => '...', 'boxes' => [...]]] */
    private function shippedItems(int $receiptId): array
    {
        return $this->db()->table('store_receipt_lines')->where('store_receipt_id', $receiptId)->where('received_qty', '>', 0)
            ->get(['item_number', 'item_description', 'received_qty', 'box_number', 'uom_code'])
            ->groupBy(fn ($l) => strtoupper($l->item_number))
            ->map(fn ($g) => [
                'shipped' => round($g->sum('received_qty'), 4),
                'desc'    => $g->first()->item_description,
                'uom'     => $g->first()->uom_code,
                'boxes'   => $g->pluck('box_number')->filter()->unique()->values()->all(),
            ])->all();
    }

    /** Box level lines (browser local DB ke liye): box → item → packed qty */
    private function boxLines(int $receiptId)
    {
        return $this->db()->table('store_receipt_lines')->where('store_receipt_id', $receiptId)->where('received_qty', '>', 0)
            ->get(['item_number', 'item_description', 'received_qty', 'box_number', 'uom_code'])
            ->map(fn ($l) => (object) [
                'item_number' => strtoupper(trim($l->item_number)),
                'box_number'  => $l->box_number ? strtoupper(trim($l->box_number)) : null,
                'qty'         => round((float) $l->received_qty, 4),
                'desc'        => $l->item_description,
                'uom'         => $l->uom_code,
            ]);
    }

    /** Item master (config wms.item_master) — rate / dept / category / sub category */
    private function masterItems(array $codes): array
    {
        $cfg   = config('wms.item_master');
        $codes = array_values(array_unique(array_map(fn ($c) => strtoupper(trim((string) $c)), array_filter($codes, fn ($c) => $c !== null && $c !== ''))));
        if (!$codes || empty($cfg['table'])) return [];

        $c = $cfg['columns'];
        return DB::connection($cfg['connection'] ?? null)->table($cfg['table'])
            ->whereIn($c['code'], $codes)
            ->get(array_values(array_filter([$c['code'], $c['desc'], $c['name'] ?? null, $c['rate'], $c['dept'], $c['cat'], $c['sub']])))
            ->mapWithKeys(fn ($r) => [strtoupper(trim($r->{$c['code']})) => [
                'code' => strtoupper(trim($r->{$c['code']})),
                'desc' => trim((string) ($r->{$c['desc']} ?: (isset($c['name']) ? $r->{$c['name']} : ''))),
                'rate' => $r->{$c['rate']} !== null ? (float) $r->{$c['rate']} : null,
                'dept' => $r->{$c['dept']},
                'cat'  => $r->{$c['cat']},
                'sub'  => $r->{$c['sub']},
            ]])->all();
    }

    private function payload(int $id): array
    {
        $v = $this->db()->table('store_shipment_verifications as v')
            ->join('store_receipts as r', 'r.id', '=', 'v.store_receipt_id')
            ->where('v.id', $id)
            ->first(['v.*', 'r.receipt_number', 'r.from_organization_code', 'r.completed_at as delivered_at']);

        // UI "Registered by" — naam user_id se (user_label column ab use nahi hota)
        $v->user_label = $this->userNames([$v->user_id])[(int) $v->user_id] ?? null;

        $shipped = $this->shippedItems($v->store_receipt_id);
        $scans   = $this->db()->table('store_shipment_verification_scans')->where('verification_id', $id)->orderByDesc('id')->get();
        $live    = $scans->whereIn('status', self::LIVE);
        $master  = $this->masterItems(array_merge(array_keys($shipped), $scans->pluck('item_number')->all()));

        // Item level variance: shipment items + shipment ke bahar ke (new line)
        $codes = collect(array_keys($shipped))->merge($live->pluck('item_number'))->map(fn ($c) => strtoupper($c))->unique()->values();
        $items = $codes->map(function ($code) use ($shipped, $live, $master) {
            $code = (string) $code;
            $sh   = $shipped[$code]['shipped'] ?? 0;
            $phy  = round($live->where('item_number', $code)->sum('phy_qty'), 4);
            $diff = round($phy - $sh, 4);
            $m    = $master[$code] ?? [];
            return [
                'item_number' => $code,
                'desc'        => $shipped[$code]['desc'] ?? ($m['desc'] ?? null),
                'uom'         => $shipped[$code]['uom'] ?? null,
                'boxes'       => $shipped[$code]['boxes'] ?? [],
                'in_shipment' => isset($shipped[$code]),
                'rate'        => $m['rate'] ?? null,
                'dept'        => $m['dept'] ?? null,
                'cat'         => $m['cat'] ?? null,
                'sub'         => $m['sub'] ?? null,
                'shipped'     => $sh,
                'scanned'     => $phy,
                'pending'     => max(0, round($sh - $phy, 4)),
                'diff'        => $diff,
                'type'        => $diff < -self::EPS ? 'SHORT' : ($diff > self::EPS ? 'EXCESS' : 'MATCH'),
            ];
        })->values();

        $boxes = collect($shipped)->pluck('boxes')->flatten()->unique()->sort()->values();
        $done  = $this->db()->table('store_shipment_verification_boxes')->where('verification_id', $id)
            ->orderBy('completed_at')->get(['box_number', 'completed_by', 'completed_at']);

        // Box + item level (same box me same item ki do lines ho to jod do) — browser yahi local DB me rakhta hai
        $lines = $this->boxLines($v->store_receipt_id)
            ->groupBy(fn ($l) => ($l->box_number ?? '') . '|' . $l->item_number)
            ->map(function ($g) use ($master) {
                $f = $g->first();
                $m = $master[$f->item_number] ?? [];
                return [
                    'box_number' => $f->box_number, 'item_number' => $f->item_number, 'qty' => round($g->sum('qty'), 4),
                    'desc' => $f->desc ?: ($m['desc'] ?? null), 'uom' => $f->uom,
                    'rate' => $m['rate'] ?? null, 'dept' => $m['dept'] ?? null, 'cat' => $m['cat'] ?? null, 'sub' => $m['sub'] ?? null,
                ];
            })->values();

        return [
            'header' => $v,
            'lines'  => $lines,
            'items'  => $items,
            'scans'  => $scans->map(fn ($s) => (array) $s + [
                'dept' => $master[$s->item_number]['dept'] ?? null,
                'cat'  => $master[$s->item_number]['cat'] ?? null,
                'sub'  => $master[$s->item_number]['sub'] ?? null,
            ])->values(),
            'boxes'  => ['all' => $boxes, 'completed' => $done],
            'stats'  => [
                'skus'         => count($shipped),
                'shipped_qty'  => round(collect($shipped)->sum('shipped'), 4),
                'scanned_qty'  => round($live->sum('phy_qty'), 4),
                'pending_skus' => $items->where('in_shipment', true)->filter(fn ($i) => $i['scanned'] <= self::EPS)->count(),
                'short_qty'    => round($items->where('type', 'SHORT')->sum(fn ($i) => -$i['diff']), 4),
                'excess_qty'   => round($items->where('type', 'EXCESS')->sum('diff'), 4),
            ],
        ];
    }

    /**
     * POS jaisa machine id = user_sessions.terminal_fingerprint (print service ka device_id, login ke time save).
     * api.js har request me X-Device-UID bhejta hai → usi user ki active session se fingerprint.
     * Na mile (print service band tha) to X-Device-UID hi. Sirf audit ke liye — lock user par hai.
     */
    private function deviceId(Request $request): ?string
    {
        $uid = trim((string) $request->header('X-Device-UID'));

        if ($uid !== '' && ($userId = $request->user()?->id)) {
            try {
                $fp = DB::connection(config('wms.session_connection'))->table('user_sessions')
                    ->where('user_id', $userId)
                    ->where('device_uid', $uid)
                    ->whereNotNull('terminal_fingerprint')
                    ->orderByDesc('active')
                    ->orderByDesc('last_seen_at')
                    ->value('terminal_fingerprint');
                if ($fp) return mb_substr(trim($fp), 0, 64);
            } catch (\Throwable) {
                // user_sessions na mile / connection issue — fallback niche
            }
        }

        return $uid !== '' ? mb_substr($uid, 0, 64) : null;
    }

    private function userId(Request $request): int
    {
        $id = $request->user()?->id;
        abort_unless($id, 401, 'Login required');
        return (int) $id;
    }
}