<?php

namespace App\Jobs;

use App\Models\StockMovement;
use App\Services\StockMovementOraclePushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class PushStockMovementToOracleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Oracle ka inventoryTransactions idempotent nahi hai: auto-retry NAHI.
    public $tries = 1;

    // Har line ka Oracle timeout 60s hai; kai lines ho to bhi kaafi.
    public $timeout = 600;

    public $failOnTimeout = true;

    public function __construct(
        public int $movementId,
        public bool $retryUncertain = false,
    ) {
        // DB transaction ke andar dispatch ho to commit ke baad hi queue me jaye
        $this->afterCommit();
    }

    /**
     * Same movement ke do jobs ek saath nahi chalenge.
     * Doosra job chupchap drop ho jata hai (release nahi hota).
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("stock-movement-{$this->movementId}"))
                ->dontRelease()
                ->expireAfter(900),
        ];
    }

    public function handle(StockMovementOraclePushService $service): void
    {
        $service->push($this->movementId, $this->retryUncertain);
    }

    /**
     * Job beech me crash/timeout ho jaye (worker kill, MaxAttemptsExceeded, etc.).
     * Kaun si line Oracle tak pahunchi thi, ye yahan se pata nahi chalta,
     * isliye status nahi badalte, sirf movement pe saaf warning likhte hain.
     */
    public function failed(Throwable $e): void
    {
        Log::error("PushStockMovementToOracleJob movement {$this->movementId} crash", [
            'error' => $e->getMessage(),
        ]);

        StockMovement::where('id', $this->movementId)
            ->whereNotIn('status', ['PUSHED', 'CANCELLED'])
            ->update([
                'error_message' => mb_substr(
                    'JOB CRASH: ' . $e->getMessage() . ' | Oracle me transfer check karo, phir hi retry karo.',
                    0,
                    4000
                ),
            ]);
    }
}