<?php

namespace App\Console\Commands;

use App\Services\OracleCustomerService;
use Illuminate\Console\Command;

class SyncB2bSaleBillCommand extends Command
{
    protected $signature = 'oracle:sync-b2b-bill {invoice_no : POS Invoice Number} {--dry-run : Only build and print the payload, do not push to Oracle or touch any DB table}';

    protected $description = 'Push a single B2B sale bill to Oracle AR Invoices';

    public function handle(OracleCustomerService $customerService): int
    {
        $invoiceNo = $this->argument('invoice_no');
        $dryRun = $this->option('dry-run');

        if ($dryRun) {
            $this->info("Building dry-run payload for invoice {$invoiceNo}...");
            $this->newLine();

            try {
                $result = $customerService->syncB2bSaleBill($invoiceNo, true);

                $this->line('<fg=yellow>========== INVOICE PAYLOAD ==========</>');
                $this->line(json_encode($result['invoice_payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                $this->newLine();
                $this->line('<fg=yellow>========== RECEIPT PAYLOAD (XML preview) ==========</>');
                $this->line($result['receipt_payload']);

                $this->newLine();
                $this->info('Dry-run complete. Nothing was pushed to Oracle, no DB rows were touched.');
                return 0;
            } catch (\Throwable $e) {
                $this->error("Failed to build payload: " . $e->getMessage());
                return 1;
            }
        }

        $this->info("Syncing invoice {$invoiceNo} to Oracle AR Invoices...");

        try {
            $result = $customerService->syncB2bSaleBill($invoiceNo);

            $this->info("Success! Oracle InvoiceId: {$result['invoice_id']}, Transaction No: {$result['transaction_no']}");
            return 0;
        } catch (\Throwable $e) {
            $this->error("Failed: " . $e->getMessage());
            return 1;
        }
    }
}




