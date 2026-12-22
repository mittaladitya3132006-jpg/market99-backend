<?php

namespace App\Jobs;

use App\Services\Oracle\StoreReceiptStepService;
use App\Services\Oracle\StoreStepException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Store receipt ka ek Oracle step background me:
 *   RECEIVE → ESS job + 60 sec wait + history se RECEIVE TransactionIds (POST receipt controller me ho chuka)
 *   INSPECT → ACCEPT / REJECT + ESS + history
 *   DELIVER → DELIVER + ESS + history
 *
 * HTTP request 1 sec me 202 deta hai; UI /progress se phase dekhta hai.
 * tries = 1: Oracle transaction dobara bhejna duplicate bana sakta hai — retry sirf user ke Retry button se.
 */
class RunStoreReceiptStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 1200;          // worker --timeout (1850) se kam
    public bool $failOnTimeout = true;

    public function __construct(
        public int $receiptId,
        public string $step,             // RECEIVE | INSPECT | DELIVER
        public ?int $user = null,
    ) {
        if ($c = config('wms.queue_connection')) $this->onConnection($c);
        if ($q = config('wms.queue')) $this->onQueue($q);
    }

    public function handle(StoreReceiptStepService $steps): void
    {
        @set_time_limit(0);

        try {
            match ($this->step) {
                'RECEIVE' => $steps->afterReceive($this->receiptId),
                'INSPECT' => $steps->inspect($this->receiptId, null, $this->user),
                'DELIVER' => $steps->deliver($this->receiptId, $this->user),
            };
        } catch (StoreStepException $e) {
            // fail() ne status pehle hi likh diya ho to ye sirf progress clear karta hai
            $steps->jobError($this->receiptId, $this->step, $e->getMessage());
        }
    }

    /** Unexpected exception / worker timeout */
    public function failed(Throwable $e): void
    {
        app(StoreReceiptStepService::class)
            ->jobError($this->receiptId, $this->step, 'Background job failed: ' . mb_substr($e->getMessage(), 0, 1500));
    }
}