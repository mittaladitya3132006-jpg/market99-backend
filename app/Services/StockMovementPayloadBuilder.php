<?php

namespace App\Services;

use App\Models\StockMovement;
use App\Models\StockMovementLine;
use Illuminate\Support\Carbon;
use RuntimeException;

class StockMovementPayloadBuilder
{
    private const TRANSACTION_TYPE = 'Subinventory Transfer';

    // Oracle TransactionUOM max 3 chars (stock receipt me bhi PAIR -> PR karna pada tha)
    private const UOM_MAP = [
        'PAIR' => 'PR',
    ];

    /**
     * Poore movement ka payload: ek line = ek lot.
     *
     * @param  iterable<StockMovementLine>  $lines
     */
    public function build(StockMovement $movement, iterable $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $out[] = $this->buildLine($movement, $line);
        }

        if (empty($out)) {
            throw new RuntimeException("Movement {$movement->movement_no}: there is no line to push.");
        }

        return ['transactionLines' => $out];
    }

    /**
     * Sirf ek line ka payload (line-wise push / retry ke liye).
     */
    public function buildLine(StockMovement $movement, StockMovementLine $line): array
    {
        $ref = "{$movement->movement_no} / line {$line->id}";

        if (empty($movement->org_id)) {
            throw new RuntimeException("{$ref}: org_id is missing.");
        }

        $fromSub = trim((string) $line->from_subinventory);
        $toSub   = trim((string) $line->to_subinventory);
        $fromLoc = trim((string) $line->from_locator);
        $toLoc   = trim((string) $line->to_locator);

        if ($fromSub === '' || $toSub === '') {
            throw new RuntimeException("{$ref}: subinventory is empty.");
        }

        if ($fromSub === $toSub && $fromLoc === $toLoc) {
            throw new RuntimeException("{$ref}: source and destination can not be same");
        }

        $qty = round((float) $line->qty, 3);
        if ($qty <= 0) {
            throw new RuntimeException("{$ref}: qty is not greater than 0.");
        }

        $payload = [
            'OrganizationId'      => (int) $movement->org_id,
            'TransactionType'     => self::TRANSACTION_TYPE,
            'TransactionDate'     => Carbon::now('Asia/Kolkata')->format('Y-m-d\T00:00:00'),
            'Item'          => trim((string) $line->item_code),
            'TransactionQuantity' => $qty,
            'TransactionUOM'      => $this->uom($line->uom, $ref),
            'Subinventory'        => $fromSub,
        ];

        // '' = "-NO LOCATOR-", Oracle ko bhejna hi nahi hai
        if ($fromLoc !== '') {
            $payload['Locator'] = $fromLoc;
        }

        $payload['TransferSubinventory'] = $toSub;

        if ($toLoc !== '') {
            $payload['TransferLocatorName'] = $toLoc;
        }

        // Default -999 se bachne ke liye + retry/duplicate trace ke liye
        $payload['SourceHeaderId'] = (int) $movement->id;
        $payload['SourceLineId']   = (int) $line->id;

        // Lot-controlled item ho tabhi lotItemLots
        $lot = trim((string) $line->lot_no);
        if ($lot !== '') {
            $payload['lotItemLots'] = [
                [
                    'LotNumber'           => $lot,
                    'TransactionQuantity' => $qty,
                ],
            ];
        }

        return $payload;
    }

    private function uom(?string $uom, string $ref): string
    {
        $u = strtoupper(trim((string) $uom));

        if ($u === '') {
            throw new RuntimeException("{$ref}: UOM khali hai.");
        }

        $u = self::UOM_MAP[$u] ?? $u;

        if (strlen($u) > 3) {
            throw new RuntimeException("{$ref}: UOM '{$u}' is longer than 3 character.");
        }

        return $u;
    }
}