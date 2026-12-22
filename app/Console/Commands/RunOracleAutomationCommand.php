<?php

namespace App\Console\Commands;

use App\Services\OracleCustomerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RunOracleAutomationCommand extends Command
{
    /**
     * Per-invoice automation: for EACH pending B2B invoice —
     *   1. Resolve its customer's GSTIN, ensure that customer exists in Oracle
     *      (ensureCustomerFromGstin() — idempotent: if the party already
     *      exists, this is a fast no-op skip; if it's new, the full customer
     *      creation chain runs first).
     *   2. Push the B2B bill (AR Invoice + Receipt + Stock Reduction) for
     *      that invoice.
     *
     * This is intentionally per-invoice, NOT "sync all customers, then push
     * all bills" — a brand-new customer's very first invoice is handled
     * correctly in the SAME run, without needing a separate customer-sync
     * pass beforehand.
     *
     * Usage:
     *   php artisan oracle:run-automation
     *   php artisan oracle:run-automation --bill-limit=50
     */
    protected $signature = 'oracle:run-automation
        {--bill-limit=100 : Max number of pending invoices to process in this run}';

    protected $description = 'Per-invoice: ensure customer exists in Oracle (skip if already there), then push the B2B bill';

    public function handle(OracleCustomerService $customerService): int
    {
        $this->info('=== Oracle Automation Run Started: ' . now()->toDateTimeString() . ' ===');

        $limit = (int) $this->option('bill-limit');

        // Pending = never successfully synced yet. oracle_sync_status codes:
        // 0 = Pending, 1 = Success, 2 = Failed — retry FAILED ones too, since
        // a previous failure (e.g. a timeout) doesn't mean it will fail again.
        $pendingInvoices = DB::connection('sqlsrv')->table('sl_head20262027')
            ->whereIn('oracle_sync_status', [0, 2])
            ->where('doc_type', 2)
            ->orderBy('pos_bill_saved_at')
            ->limit($limit)
            ->get(['invoice_no', 'gst_number']);

        if ($pendingInvoices->isEmpty()) {
            $this->comment('No pending B2B invoices found.');
            return self::SUCCESS;
        }

        $this->info("Found {$pendingInvoices->count()} pending invoice(s).");

        $organizationId   = config('services.oracle.default_organization_id');
        $organizationCode = config('services.oracle.default_organization_code', 'CCMROH');
        $bankAccount      = config('services.oracle.remittance_bank_account_number');

        if (empty($organizationId) || empty($bankAccount)) {
            $this->error('services.oracle.default_organization_id and remittance_bank_account_number must be set in config/services.php (and .env) before automated bill push can run.');
            return self::FAILURE;
        }

        $bar = $this->output->createProgressBar($pendingInvoices->count());
        $bar->start();

        $customersCreated = 0;
        $customersSkipped = 0;
        $billsSuccess     = 0;
        $billsFailed      = 0;

        foreach ($pendingInvoices as $invoice) {
            $invoiceNo = $invoice->invoice_no;
            $gstNumber = $invoice->gst_number;

            try {
                // STEP 1: ensure the customer exists — skip fast if it already does.
                if (empty($gstNumber)) {
                    throw new \RuntimeException("sl_head has no GST number — cannot resolve customer.");
                }

                $customerResult = $customerService->ensureCustomerFromGstin($gstNumber);

                if (!$customerResult) {
                    throw new \RuntimeException("No mst_gst_lookup record found for GSTIN [{$gstNumber}] — cannot create/verify customer.");
                }

                if ($customerResult['already_exists']) {
                    $customersSkipped++;
                } else {
                    $customersCreated++;
                }

                // STEP 2: push the bill (AR Invoice + Receipt + Stock Reduction).
                $customerService->pushFullB2bBill(
                    $invoiceNo,
                    $organizationId,
                    $organizationCode,
                    false, // real push, not dry-run
                    $bankAccount
                );

                $billsSuccess++;

            } catch (\Throwable $e) {
                $billsFailed++;
                $this->newLine();
                $this->error("Invoice {$invoiceNo} (GST {$gstNumber}) failed: " . $e->getMessage());
                // pushFullB2bBill()/syncB2bSaleBill() already write FAILED status +
                // last_error to sl_head20262027/oracle_ar_invoices internally when
                // the bill-push step itself fails. A customer-step failure (thrown
                // above, before pushFullB2bBill runs) is only caught here — nothing
                // in sl_head is updated for that case, so it stays PENDING and will
                // be retried on the next run.
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info('=== Oracle Automation Run Finished: ' . now()->toDateTimeString() . ' ===');
        $this->line("Customers created : {$customersCreated}");
        $this->line("Customers skipped (already existed) : {$customersSkipped}");
        $this->line("Bills succeeded    : {$billsSuccess}");
        $this->line("Bills failed       : {$billsFailed}");

        return self::SUCCESS;
    }
}