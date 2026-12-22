<?php

namespace App\Jobs;

use App\Services\PosStockSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncBranchStockJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $branchCode;

    // Retry control
    public $tries = 2;
    public $timeout = 120;

    public function __construct($branchCode)
    {
        $this->branchCode = $branchCode;
    }

    public function handle(PosStockSyncService $service)
    {
        try {

            Log::info('Stock Sync Job START', [
                'branch' => $this->branchCode,
            ]);

            $service->syncBranch((string) $this->branchCode);

            Log::info('Stock Sync Job SUCCESS', [
                'branch' => $this->branchCode,
            ]);

        } catch (\Throwable $e) {

            Log::error('Stock Sync Job FAILED', [
                'branch' => $this->branchCode,
                'error'  => $e->getMessage(),
                'line'   => $e->getLine(),
                'file'   => $e->getFile(),
            ]);

            throw $e;
        }
    }

    /**
     * Called when job permanently fails
     */
    public function failed(\Throwable $e)
    {
        Log::critical(' Stock Sync Job PERMANENTLY FAILED', [
            'branch' => $this->branchCode,
            'error'  => $e->getMessage(),
        ]);
    }
}