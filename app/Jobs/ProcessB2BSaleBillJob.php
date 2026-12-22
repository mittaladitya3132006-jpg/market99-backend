<?php

namespace App\Jobs;

use App\Services\OracleCustomerService;
use App\Services\OracleInvoiceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessB2BSaleBillJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [10, 30, 60];

    protected array $saleBillData;

    /**
     * Create a new job instance.
     *
     * @param array $saleBillData Array representing the B2B Sale Bill model/attributes (from sl_head)
     */
    public function __construct(array $saleBillData)
    {
        $this->saleBillData = $saleBillData;
    }

    /**
     * Execute the job.
     */
    public function handle(OracleCustomerService $customerService, OracleInvoiceService $invoiceService): void
    {
        $billId      = $this->saleBillData['id'] ?? 'N/A';
        $invoiceNum  = $this->saleBillData['invoice_number'] ?? 'N/A';
        $customerData= $this->saleBillData['customer'] ?? [];

        $gstNumber   = $customerData['taxpayer_id'] ?? $customerData['gst_number'] ?? null;
        $partyNumber = $customerData['party_number'] ?? null;

        Log::info("Processing POS B2B Sale Bill Job #{$billId} (Invoice: {$invoiceNum}, GST: {$gstNumber})");

        // 1. Sync / Verify Customer in Oracle Cloud
        // Checks Oracle by GST Number first. Creates Party, Account, Sites & GL Reference Accounts if not found.
        $customerResult = $customerService->syncCustomer($customerData);

        $accountNumber = $customerResult['party_number'];

        if ($customerResult['already_exists']) {
            Log::info("Existing Oracle Customer found (Account Number: {$accountNumber}). Using for Invoice.");
        } else {
            Log::info("New Customer successfully created in Oracle (Account Number: {$accountNumber}).");
        }

        // 2. Attach resolved AccountNumber to B2B Sale Bill data
        $this->saleBillData['customer_number'] = $accountNumber;

        // 3. Create AR Sales Invoice in Oracle Cloud using resolved Account Number
        Log::info("Posting AR Sales Invoice to Oracle Cloud (BillToCustomerNumber: {$accountNumber})...");
        
        $invoiceResult = $invoiceService->createSalesInvoice($this->saleBillData);

        $trxId  = $invoiceResult['CustomerTransactionId'] ?? null;
        $status = $invoiceResult['InvoiceStatus'] ?? 'Complete';

        Log::info("B2B Sale Bill #{$billId} successfully posted to Oracle! CustomerTransactionId: {$trxId}, Status: {$status}");

        // Local Database Sync Status Update (sl_head):
        // \DB::table('sl_head')->where('id', $billId)->update([
        //     'oracle_sync_status' => 'SYNCED',
        //     'oracle_account_number' => $accountNumber,
        //     'oracle_trx_id' => $trxId,
        //     'oracle_synced_at' => now(),
        // ]);
    }

    /**
     * Handle a job failure.
     */
    public function failed(Throwable $exception): void
    {
        $billId     = $this->saleBillData['id'] ?? 'N/A';
        $invoiceNum = $this->saleBillData['invoice_number'] ?? 'N/A';

        Log::error("ProcessB2BSaleBillJob FAILED for Bill #{$billId} (Invoice: {$invoiceNum}): " . $exception->getMessage(), [
            'trace' => $exception->getTraceAsString(),
            'payload' => $this->saleBillData,
        ]);

        // Local Database Sync Failure Update (sl_head):
        // \DB::table('sl_head')->where('id', $billId)->update([
        //     'oracle_sync_status' => 'FAILED',
        //     'oracle_sync_error'  => $exception->getMessage(),
        // ]);
    }
}
