<?php

namespace App\Console\Commands;

use App\Services\OracleCustomerService;
use Illuminate\Console\Command;

class TestDirectArInvoicePushCommand extends Command
{
    protected $signature = 'oracle:test-ar-invoice-push
        {--stock : Also test stock reduction push}
        {--journal : Also test GL journal import push}
        {--receipt : Also test receipt application push}';

    protected $description = 'Push hardcoded sample payloads directly to Oracle (AR Invoice, optionally Stock, GL Journal, Receipt)';

    public function handle(OracleCustomerService $customerService): int
    {
        $this->info("Pushing hardcoded AR Invoice test payload to Oracle...");

        try {
            $result = $customerService->testDirectArInvoicePush();
            $this->info("AR Invoice push success!");
            $this->line(json_encode($result, JSON_PRETTY_PRINT));
        } catch (\Throwable $e) {
            $this->error("AR Invoice push failed: " . $e->getMessage());
            return 1;
        }

        if ($this->option('stock')) {
            $this->newLine();
            $this->info("Pushing hardcoded Stock Reduction test payload to Oracle...");

            try {
                $stockResult = $customerService->testDirectStockReductionPush();
                $this->info("Stock reduction push success!");
                $this->line(json_encode($stockResult, JSON_PRETTY_PRINT));
            } catch (\Throwable $e) {
                $this->error("Stock reduction push failed: " . $e->getMessage());
                return 1;
            }
        }

        if ($this->option('journal')) {
            $this->newLine();
            $this->info("Pushing hardcoded GL Journal Import test payload to Oracle...");

            try {
                $journalResult = $customerService->testDirectGlJournalPush();
                $this->info("GL Journal import push success!");
                $this->line(print_r($journalResult, true));
            } catch (\Throwable $e) {
                $this->error("GL Journal import push failed: " . $e->getMessage());
                return 1;
            }
        }

        if ($this->option('receipt')) {
            $this->newLine();
            $this->info("Pushing hardcoded Apply Receipt test payload to Oracle...");

            try {
                $receiptResult = $customerService->testDirectApplyReceiptPush();
                $this->info("Apply Receipt push success!");
                $this->line(print_r($receiptResult, true));
            } catch (\Throwable $e) {
                $this->error("Apply Receipt push failed: " . $e->getMessage());
                return 1;
            }
        }

        return 0;
    }
}