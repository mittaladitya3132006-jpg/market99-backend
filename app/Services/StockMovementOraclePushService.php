<?php

namespace App\Services;

use App\Models\OnHandStock;
use App\Models\StockMovement;
use App\Models\StockMovementLine;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class StockMovementOraclePushService
{
    public const API_CODE = 'ORACLE_SUBINV_TRANSFER';

    // Jahan Oracle ne process kiya ya nahi, pata nahi (timeout, 502/503/504).
    // Inhe auto-retry nahi karte, kyunki inventoryTransactions idempotent nahi hai.
    private const UNCERTAIN = 'UNCERTAIN: ';

    public function __construct(
        private OracleApiConfigService $oracle,
        private StockMovementPayloadBuilder $builder,
        private OracleOrgResolver $orgs,
    ) {
    }

    public function push(int $movementId, bool $retryUncertain = false): StockMovement
    {
        $lock = Cache::lock("stock-movement-push:{$movementId}", 300);

        if (!$lock->get()) {
            throw new RuntimeException("Movement {$movementId} ka push pehle se chal raha hai.");
        }

        try {
            return $this->run($movementId, $retryUncertain);
        } finally {
            $lock->release();
        }
    }

    private function run(int $movementId, bool $retryUncertain): StockMovement
    {
        $movement = StockMovement::findOrFail($movementId);

        if (!in_array($movement->status, ['PENDING', 'PARTIAL', 'FAILED'], true)) {
            return $movement; // PUSHED / CANCELLED: kuch karna nahi
        }

        $lines = StockMovementLine::where('movement_id', $movement->id)
            ->whereIn('status', ['PENDING', 'FAILED'])
            ->orderBy('id')
            ->get();

        $movement->forceFill(['attempts' => (int) $movement->attempts + 1])->save();

        // org_id is not stored at create time: resolve it from the Oracle org code (cached) and save it
        if (empty($movement->org_id)) {
            try {
                $movement->forceFill(['org_id' => $this->orgs->idFor((string) $movement->org_code)])->save();
            } catch (Throwable $e) {
                // Nothing was sent to Oracle yet, so this is a certain failure
                foreach ($lines as $line) {
                    $this->markLine($line, 'FAILED', 'Org lookup failed: ' . $e->getMessage());
                }

                return $this->finalize($movement);
            }
        }

        foreach ($lines as $line) {
            if (!$retryUncertain && str_starts_with((string) $line->error_message, self::UNCERTAIN)) {
                continue; // pehle Oracle me check karo, phir force retry
            }
            $this->pushLine($movement, $line);
        }

        return $this->finalize($movement);
    }

    private function pushLine(StockMovement $movement, StockMovementLine $line): void
    {
        // 1) Payload (HTTP se pehle: yahan fail = pakka fail)
        try {
            $payload = ['transactionLines' => [$this->builder->buildLine($movement, $line)]];
        } catch (Throwable $e) {
            $this->markLine($line, 'FAILED', $e->getMessage());

            return;
        }

        // 2) Oracle call
        try {
            $resp = $this->oracle->callRest(self::API_CODE, $payload);
        } catch (ConnectionException $e) {
            $this->markLine($line, 'FAILED', self::UNCERTAIN . 'connection/timeout: ' . $e->getMessage());

            return;
        } catch (Throwable $e) {
            $this->markLine($line, 'FAILED', $e->getMessage());

            return;
        }

        $body   = $resp->json() ?? [];
        $status = strtoupper((string) ($body['ReturnStatus'] ?? ''));
        $errExp = trim((string) ($body['ErrorExplanation'] ?? ''));
        $errCode = trim((string) ($body['ErrorCode'] ?? ''));

        $ok = $resp->successful()
            && $errExp === ''
            && !in_array($status, ['ERROR', 'FAILED', 'FAILURE'], true);

        if (!$ok) {
            $msg = $errExp !== '' ? $errExp : ($errCode !== '' ? $errCode : 'HTTP ' . $resp->status() . ': ' . mb_substr($resp->body(), 0, 500));

            if (in_array($resp->status(), [502, 503, 504], true)) {
                $msg = self::UNCERTAIN . $msg;
            }

            $this->markLine($line, 'FAILED', $msg);

            return;
        }

        // 3) Oracle me ho chuka: pehle PUSHED mark karo (taaki retry me double post na ho)
        $this->markLine($line, 'PUSHED', null);

        // 4) Local On_Hand_Stock update. Fail ho to bhi line PUSHED hi rahegi.
        try {
            $this->applyLocalStock($movement, $line);
        } catch (Throwable $e) {
            Log::error("StockMovement {$movement->movement_no} line {$line->id}: Oracle me push ho gaya par local On_Hand_Stock update fail. oracle:on-hand-sync chalao.", [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Source: onhand aur reserved dono qty se ghatao (available same rehta hai).
     * Destination: onhand badhao, row na ho to source ki copy bana ke.
     * Oracle source of truth hai: baad ka oracle:on-hand-sync isko reconcile kar dega.
     */
    private function applyLocalStock(StockMovement $movement, StockMovementLine $line): void
    {
        DB::transaction(function () use ($movement, $line) {
            $qty = (float) $line->qty;

            $src = $line->on_hand_stock_id
                ? OnHandStock::lockForUpdate()->find($line->on_hand_stock_id)
                : null;

            if ($src) {
                $src->onhand_qty   = max(0, round((float) $src->onhand_qty - $qty, 3));
                $src->reserved_qty = max(0, round((float) $src->reserved_qty - $qty, 3));
                $src->save();
            }

            $dst = OnHandStock::lockForUpdate()
                ->where('org_code', $movement->org_code)
                ->where('item_code', $line->item_code)
                ->where('subinventory_code', $line->to_subinventory)
                ->where('locator_code', $line->to_locator)
                ->where('lot_no', $line->lot_no)
                ->first();

            if ($dst) {
                $dst->onhand_qty = round((float) $dst->onhand_qty + $qty, 3);
                $dst->save();
            } elseif ($src) {
                $new = $src->replicate();
                $new->subinventory_code = $line->to_subinventory;
                $new->locator_code      = $line->to_locator;
                $new->onhand_qty        = round($qty, 3);
                $new->reserved_qty      = 0;
                $new->save();
            }
        });
    }

    private function finalize(StockMovement $movement): StockMovement
    {
        $lines = StockMovementLine::where('movement_id', $movement->id)
            ->where('status', '<>', 'CANCELLED')
            ->get();

        $pushed  = $lines->where('status', 'PUSHED')->count();
        $failed  = $lines->where('status', 'FAILED');
        $pending = $lines->where('status', 'PENDING')->count();

        if ($pushed > 0 && $failed->isEmpty() && $pending === 0) {
            $status = 'PUSHED';
        } elseif ($pushed > 0) {
            $status = 'PARTIAL';
        } else {
            $status = 'FAILED';
        }

        $firstFail = $failed->first();

        $movement->forceFill([
            'status'        => $status,
            'pushed_at'     => $status === 'PUSHED' ? now() : $movement->pushed_at,
            'error_message' => $firstFail
                ? mb_substr("Line {$firstFail->id}: {$firstFail->error_message}", 0, 4000)
                : null,
        ])->save();

        return $movement->fresh();
    }

    private function markLine(StockMovementLine $line, string $status, ?string $message): void
    {
        $line->forceFill([
            'status'        => $status,
            'error_message' => $message !== null ? mb_substr($message, 0, 4000) : null,
        ])->save();
    }
}