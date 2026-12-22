<?php

namespace App\Services;

use App\Models\OnHandStock;
use App\Models\StockMovement;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class StockMovementService
{
    private const MAX_LINES = 200;

    /**
     * Movement banata hai: validate, source rows lock, available check, reserve, save.
     * Oracle push yahan nahi hota (alag job me aayega).
     *
     * $data = [
     *   'uuid' => '...',            // client se, double submit block ke liye
     *   'org_code' => 'WHM99',
     *   'branch_id' => 12|null,
     *   'remarks' => '...',
     *   'lines' => [
     *     ['on_hand_stock_id' => 123, 'to_subinventory' => 'STAGE', 'to_locator' => '', 'qty' => 5],
     *   ],
     * ]
     *
     * @return array{movement: StockMovement, duplicate: bool}
     * @throws ValidationException
     */
    public function create(array $data, ?int $userId = null): array
    {
        $input = $this->normalizeInput($data);

        // Same uuid pehle aa chuka ho to naya mat banao, wahi wapas do
        $existing = StockMovement::where('uuid', $input['uuid'])->first();
        if ($existing) {
            return ['movement' => $existing->load('lines'), 'duplicate' => true];
        }

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $movement = DB::transaction(fn () => $this->createInTransaction($input, $userId));

                return ['movement' => $movement->load('lines'), 'duplicate' => false];
            } catch (QueryException $e) {
                $msg = $e->getMessage();

                // Do requests ek saath same uuid ke saath aayi
                if (str_contains($msg, 'uq_stock_movements_uuid')) {
                    $dup = StockMovement::where('uuid', $input['uuid'])->first();
                    if ($dup) {
                        return ['movement' => $dup->load('lines'), 'duplicate' => true];
                    }
                }

                // Do requests ko same movement_no mila: naya number leke dobara try
                if (str_contains($msg, 'uq_stock_movements_no') && $attempt < 3) {
                    continue;
                }

                throw $e;
            }
        }

        throw new RuntimeException('Could not generate a unique movement number.');
    }

    // ------------------------------------------------------------------

    private function createInTransaction(array $in, ?int $userId): StockMovement
    {
        $now = Carbon::now()->startOfSecond();
        $org = $in['org_code'];

        // Deadlock se bachne ke liye rows hamesha id order me lock hoti hain
        $ids = collect($in['lines'])->pluck('on_hand_stock_id')->unique()->sort()->values()->all();

        $stock = OnHandStock::whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $errors    = [];
        $requested = []; // on_hand_stock_id => total qty (thousandths)

        foreach ($in['lines'] as $i => $l) {
            $row = $stock->get($l['on_hand_stock_id']);

            if (! $row) {
                $errors["lines.$i.on_hand_stock_id"] = 'Stock row not found.';
                continue;
            }
            if (strcasecmp($row->org_code, $org) !== 0) {
                $errors["lines.$i.on_hand_stock_id"] = 'Stock row belongs to a different org.';
                continue;
            }
            if ($row->subinventory_code === $l['to_subinventory'] && $row->locator_code === $l['to_locator']) {
                $errors["lines.$i.to_subinventory"] = 'Source and destination are the same.';
            }

            $requested[$row->id] = ($requested[$row->id] ?? 0) + $l['qty_milli'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // Ek hi source row ki kai lines ho sakti hain, isliye total ko available se compare karte hain
        foreach ($requested as $id => $milli) {
            $row   = $stock[$id];
            $avail = (int) round(((float) $row->onhand_qty - (float) $row->reserved_qty) * 1000);

            if ($milli > $avail) {
                $first = collect($in['lines'])->search(fn ($l) => $l['on_hand_stock_id'] === $id);
                $errors["lines.$first.qty"] = sprintf(
                    'Only %s available for item %s (lot %s), requested %s.',
                    number_format($avail / 1000, 3, '.', ''),
                    $row->item_code,
                    $row->lot_no === '' ? '-' : $row->lot_no,
                    number_format($milli / 1000, 3, '.', '')
                );
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $errors = $this->destinationErrors($org, $in['lines']);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $movement = StockMovement::create([
            'uuid'        => $in['uuid'],
            'movement_no' => $this->nextMovementNo($org, $now),
            'org_code'    => $org,
            'org_id'      => $stock->pluck('org_id')->filter()->first(),
            'branch_id'   => $in['branch_id'],
            'status'      => StockMovement::STATUS_PENDING,
            'remarks'     => $in['remarks'],
            'attempts'    => 0,
            'created_by'  => $userId,
        ]);

        foreach ($in['lines'] as $l) {
            $row = $stock[$l['on_hand_stock_id']];

            $movement->lines()->create([
                'on_hand_stock_id'  => $row->id,
                'item_code'         => $row->item_code,
                'item_description'  => $row->item_description,
                'lot_no'            => $row->lot_no,
                'from_subinventory' => $row->subinventory_code,
                'from_locator'      => $row->locator_code,
                'to_subinventory'   => $l['to_subinventory'],
                'to_locator'        => $l['to_locator'],
                'qty'               => number_format($l['qty_milli'] / 1000, 3, '.', ''),
                'uom'               => $row->uom,
            ]);
        }

        // Reserve: onhand_qty ko nahi chhedte (wo Oracle ka mirror hai), sirf reserved_qty badhta hai
        foreach ($requested as $id => $milli) {
            DB::table('On_Hand_Stock')
                ->where('id', $id)
                ->update([
                    'reserved_qty' => DB::raw('reserved_qty + ' . number_format($milli / 1000, 3, '.', '')),
                    'updated_at'   => $now,
                ]);
        }

        return $movement;
    }

    /**
     * TEMPORARY destination validation: abhi locator master nahi hai, isliye On_Hand_Stock me
     * jo subinventory/locator already dikhte hain wahi allowed hain. Locator master milte hi
     * sirf yahi method badalna hai.
     */
    private function destinationErrors(string $org, array $lines): array
    {
        $subs = collect($lines)->pluck('to_subinventory')->unique()->values()->all();

        $known = OnHandStock::forOrg($org)
            ->whereIn('subinventory_code', $subs)
            ->select('subinventory_code', 'locator_code')
            ->distinct()
            ->get()
            ->groupBy('subinventory_code');

        $errors = [];

        foreach ($lines as $i => $l) {
            $rows = $known->get($l['to_subinventory']);

            if (! $rows) {
                $errors["lines.$i.to_subinventory"] = 'Unknown subinventory for this org.';
                continue;
            }

            $locs       = $rows->pluck('locator_code')->all();
            $controlled = collect($locs)->contains(fn ($x) => $x !== '');

            if ($controlled && $l['to_locator'] === '') {
                $errors["lines.$i.to_locator"] = 'Locator is required for this subinventory.';
            } elseif ($controlled && ! in_array($l['to_locator'], $locs, true)) {
                $errors["lines.$i.to_locator"] = 'Unknown locator for this subinventory.';
            } elseif (! $controlled && $l['to_locator'] !== '') {
                $errors["lines.$i.to_locator"] = 'This subinventory does not use locators.';
            }
        }

        return $errors;
    }

    /** SM-<ORG>-<YYYYMMDD>-<0001>. Race hui to unique key pakad leti hai aur create() retry karta hai */
    private function nextMovementNo(string $org, Carbon $now): string
    {
        $prefix = sprintf('SM-%s-%s-', $org, $now->format('Ymd'));

        $last = StockMovement::where('movement_no', 'like', $prefix . '%')->max('movement_no');
        $seq  = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    private function normalizeInput(array $data): array
    {
        $errors = [];

        $uuid = strtolower(trim((string) ($data['uuid'] ?? '')));
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
            $errors['uuid'] = 'A valid uuid is required.';
        }

        $org = trim((string) ($data['org_code'] ?? ''));
        if ($org === '' || mb_strlen($org) > 12) {
            $errors['org_code'] = 'A valid org_code is required.';
        }

        $rawLines = $data['lines'] ?? [];
        if (! is_array($rawLines) || count($rawLines) === 0) {
            $errors['lines'] = 'At least one line is required.';
            $rawLines = [];
        } elseif (count($rawLines) > self::MAX_LINES) {
            $errors['lines'] = 'Too many lines (max ' . self::MAX_LINES . ').';
            $rawLines = [];
        }

        $lines = [];
        foreach (array_values($rawLines) as $i => $l) {
            $id    = (int) ($l['on_hand_stock_id'] ?? 0);
            $toSub = trim((string) ($l['to_subinventory'] ?? ''));
            $toLoc = OnHandStock::normalizeLocator($l['to_locator'] ?? '');
            $qty   = $l['qty'] ?? null;

            if ($id <= 0) {
                $errors["lines.$i.on_hand_stock_id"] = 'Source stock row is required.';
            }
            if ($toSub === '') {
                $errors["lines.$i.to_subinventory"] = 'Destination subinventory is required.';
            }

            $milli = 0;
            if (! is_numeric($qty)) {
                $errors["lines.$i.qty"] = 'Quantity must be a number.';
            } else {
                $scaled = (float) $qty * 1000;
                $milli  = (int) round($scaled);
                if ($milli <= 0) {
                    $errors["lines.$i.qty"] = 'Quantity must be greater than zero.';
                } elseif (abs($scaled - $milli) > 1e-6) {
                    $errors["lines.$i.qty"] = 'Quantity can have at most 3 decimals.';
                }
            }

            $lines[] = [
                'on_hand_stock_id' => $id,
                'to_subinventory'  => $toSub,
                'to_locator'       => $toLoc,
                'qty_milli'        => $milli,
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'uuid'      => $uuid,
            'org_code'  => $org,
            'branch_id' => isset($data['branch_id']) && is_numeric($data['branch_id']) ? (int) $data['branch_id'] : null,
            'remarks'   => ($r = trim((string) ($data['remarks'] ?? ''))) !== '' ? mb_substr($r, 0, 500) : null,
            'lines'     => $lines,
        ];
    }
}