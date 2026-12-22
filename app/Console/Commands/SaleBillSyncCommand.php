<?php
// app/Console/Commands/SaleBillSyncCommand.php

namespace App\Console\Commands;

use App\Jobs\ProcessSaleBill;
use App\Services\ApiConfigService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SaleBillSyncCommand extends Command
{
    protected $signature = 'sale-bill:sync
                            {--invoice= : Specific invoice number to sync}
                            {--batch=50 : Number of records to process per batch}
                            {--force : Force sync even if already synced}
                            {--debug : Show debug information including payload}
                            {--log-payload : Log full payload to file}';

    protected $description = 'Sync sale bills from sl_head to ERP via API';

    private const DB_CONN = 'sqlsrv';

    public function handle(ApiConfigService $apiConfigService): int
    {
        $this->info('Starting Sale Bill Sync...');
        // Log::info('[SaleBill:Command] Started');

        try {
            $invoiceNo = $this->option('invoice');
            $batchSize = (int) $this->option('batch');
            $force = $this->option('force');
            $debug = $this->option('debug');
            $logPayload = $this->option('log-payload');

            // ── Get financial year tables ──────────────────────────────
            $finYearSuffix = $this->getCurrentFinYearSuffix();
            $slHeadTable = "sl_head{$finYearSuffix}";

            // ── Build query ─────────────────────────────────────────────
            $query = DB::connection(self::DB_CONN)
                ->table($slHeadTable)
                ->whereNotNull('invoice_no')
                ->where('invoice_no', '!=', '');

            // ── Specific invoice ────────────────────────────────────────
            if ($invoiceNo) {
                $query->where('invoice_no', $invoiceNo);
            }

            // ── Only unsynced (exclude already-synced AND permanently-failed) ──
            if (! $force) {
                $query->where(function ($q) {
                    $q->whereNull('sync_status')
                      ->orWhereNotIn('sync_status', [1, 3]);
                });
            }

            // ── Skip records currently locked/in-flight in the queue,
            // UNLESS the lock is stale (older than 10 minutes) — this
            // recovers records if a worker crashed/restarted while
            // holding the lock, so they don't get stuck forever. ──────
            if (! $force) {
                $staleCutoff = Carbon::now()->subMinutes(10)->toDateTimeString();

                $query->where(function ($q) use ($staleCutoff) {
                    $q->where('sync_locked', 0)
                      ->orWhereNull('sync_locked')
                      ->orWhere('sync_locked_at', '<', $staleCutoff);
                });
            }

            // ── Order by priority (oldest first) ──────────────────────
            $query->orderBy('created_at', 'asc');

            $records = $query->limit($batchSize)->get();

            if ($records->isEmpty()) {
                $this->info('No records to sync.');
                // Log::info('[SaleBill:Command] No records to sync');
                return self::SUCCESS;
            }

            $this->info("Found {$records->count()} records to process.");

            // ── Process each record ────────────────────────────────────
            $successCount = 0;
            $failedCount = 0;

            $bar = $this->output->createProgressBar($records->count());
            $bar->start();

            foreach ($records as $record) {
                try {
                    // ── Get transaction data ───────────────────────────
                    $transactionTable = "sl_transaction{$finYearSuffix}";
                    $transactions = DB::connection(self::DB_CONN)
                        ->table($transactionTable)
                        ->where('invoice_no', $record->invoice_no)
                        ->get();

                    // ── Prepare order data ─────────────────────────────
                    $orderData = $this->prepareOrderData($record, $transactions);

                    // ── Show payload in console if debug mode ──────────
                    if ($debug) {
                        $this->newLine();
                        $this->line('─────────────────────────────────────────');
                        $this->info("Payload for Invoice: {$record->invoice_no}");
                        $this->line('─────────────────────────────────────────');
                        
                        // ── Build payload to show ──────────────────────
                        $tempJob = new ProcessSaleBill($orderData);
                        $payload = $this->getPayloadForDisplay($orderData);
                        
                        $this->line(json_encode($payload, JSON_PRETTY_PRINT));
                        $this->line('─────────────────────────────────────────');
                    }

                    // ── Log full payload if enabled ────────────────────
                    if ($logPayload) {
                        $tempJob = new ProcessSaleBill($orderData);
                        $payload = $this->getPayloadForDisplay($orderData);
                        
                        Log::channel('sale_bill_payload')->info('Sale Bill Payload', [
                            'invoice_no' => $record->invoice_no,
                            'payload' => $payload,
                        ]);
                    }

                    // ── Dispatch job ────────────────────────────────────
                    ProcessSaleBill::dispatch($orderData, 0)
                        ->onQueue('sale-bill')
                        ->delay(Carbon::now()->addSeconds(2));

                    $successCount++;
                    $this->line("\nDispatched: {$record->invoice_no}");

                } catch (\Throwable $e) {
                    $failedCount++;
                    $this->error("\n Failed: {$record->invoice_no} - {$e->getMessage()}");

                    Log::error('[SaleBill:Command] Failed to dispatch', [
                        'invoice_no' => $record->invoice_no,
                        'error' => $e->getMessage(),
                    ]);

                    // ── Update sync_status to failed ────────────────────
                    DB::connection(self::DB_CONN)
                        ->table($slHeadTable)
                        ->where('invoice_no', $record->invoice_no)
                        ->update([
                            'sync_status' => 2,
                            'sync_error' => $e->getMessage(),
                            'updated_at' => Carbon::now()->toDateTimeString(),
                        ]);
                }

                $bar->advance();
            }

            $bar->finish();

            $this->newLine(2);
            $this->info("Success: {$successCount}, Failed: {$failedCount}");

            // ── Summary with payload log location ──────────────────────
            if ($logPayload) {
                $this->info("Payload logs saved in: storage/logs/sale_bill_payload.log");
            }

            Log::info('[SaleBill:Command] Completed', [
                'success' => $successCount,
                'failed' => $failedCount,
                'log_payload' => $logPayload,
            ]);

            return $failedCount > 0 ? self::FAILURE : self::SUCCESS;

        } catch (\Throwable $e) {
            $this->error("Command failed: {$e->getMessage()}");
            Log::error('[SaleBill:Command] Fatal error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return self::FAILURE;
        }
    }

    // =========================================================================
    //  GET PAYLOAD FOR DISPLAY (Without instantiating full job)
    // =========================================================================

    private function getPayloadForDisplay(array $orderData): array
    {
        $job = new ProcessSaleBill($orderData);
        
        $reflection = new \ReflectionClass($job);
        $method = $reflection->getMethod('buildPayload');
        $method->setAccessible(true);
        
        return $method->invoke($job, $orderData);   // ✅ argument pass kiya
    }

    // =========================================================================
    //  PREPARE ORDER DATA FROM sl_head + sl_transaction
    // =========================================================================

    private function prepareOrderData($head, $transactions): array
    {
        // ── Decode JSON fields if stored as JSON ──────────────────────
        $advanceEntry = [];
        if (! empty($head->advance_entry)) {
            $advanceEntry = is_string($head->advance_entry)
                ? json_decode($head->advance_entry, true)
                : (array) $head->advance_entry;
        }

        // ── Build ListItems ────────────────────────────────────────────
        $listItems = [];
        foreach ($transactions as $txn) {
            $listItems[] = [
                'LogicUser_Code' => $txn->item_code ?? '',
                'AddlItemCode' => $txn->addl_item_code ?? '',
                'Order_Qty' => $txn->qty ?? 0,
                'Rate' => $txn->rate ?? 0,
                'Tax_Amount' => $txn->tax_amount ?? 0.0,
                'Remarks' => $txn->remarks ?? '',
                'User_Column_1' => $txn->user_column_1 ?? '',
                'User_Column_2' => $txn->user_column_2 ?? '',
                'User_Column_3' => $txn->user_column_3 ?? '',
                'User_Column_4' => $txn->user_column_4 ?? '',
                'User_Column_5' => $txn->user_column_5 ?? '',
                'Item_Order_ID' => $txn->item_order_id ?? '',
                'Exfactory_Date' => $txn->exfactory_date ?? '',
                'Delivery_Date' => $txn->delivery_date ?? '',
                'ItemDetCode' => $txn->item_det_code ?? '',
                'Lot_Number' => $txn->lot_number ?? '',
                'ItemDescription' => $txn->item_description ?? '',
            ];
        }

        return [
            'Branch_Short_Name' => $head->branch_short_name ?? '',
            'Branch_Code' => $head->branch_code ?? 0,
            // ── FIX: 'order_date' column sl_head me exist nahi karta,
            // isliye ye hamesha Carbon::now() (sync-time) chala jata tha.
            // Asli POS bill date/time 'pos_bill_saved_at' column me hai —
            // wahi ab use ho rahi hai. ─────────────────────────────────
            'Order_Date' => !empty($head->pos_bill_saved_at)
                ? Carbon::parse($head->pos_bill_saved_at)->format('d/m/Y')
                : Carbon::now()->format('d/m/Y'),
            'Party_User_code' => $head->party_user_code ?? '',
            'Party_Order_No' => $head->invoice_no ?? '',
            'External_Order_ID' => $head->external_order_id ?? '',
            'Remarks' => $head->remarks ?? '',
            'Tax_Region' => $head->tax_region ?? '',
            'RCU_Mem_Prefix' => $head->rcu_mem_prefix ?? '',
            'RCU_Mem_Number' => $head->rcu_mem_number ?? '',
            'RCU_Mobile_No' => $head->rcu_mobile_no ?? '',
            'RCU_Email' => $head->rcu_email ?? '',
            'RCU_First_Name' => $head->rcu_first_name ?? '',
            'RCU_Last_Name' => $head->rcu_last_name ?? '',
            'RCU_State' => $head->rcu_state ?? '',
            'RCU_PinCode' => $head->rcu_pincode ?? '',
            'RCU_Country' => $head->rcu_country ?? '',
            'RCU_City' => $head->rcu_city ?? '',
            'RCU_GST_No' => $head->rcu_gst_no ?? '',
            'Billing_FirstName' => $head->billing_first_name ?? '',
            'Billing_MiddleName' => $head->billing_middle_name ?? '',
            'Billing_LastName' => $head->billing_last_name ?? '',
            'Billing_MobileNo' => $head->billing_mobile_no ?? '',
            'Billing_EmailID' => $head->billing_email_id ?? '',
            'Billing_Address1' => $head->billing_address1 ?? '',
            'Billing_Address2' => $head->billing_address2 ?? '',
            'Billing_Country' => $head->billing_country ?? '',
            'Billing_State' => $head->billing_state ?? '',
            'Billing_City' => $head->billing_city ?? '',
            'Billing_PinCode' => $head->billing_pincode ?? '',
            'Billing_ContactPerson' => $head->billing_contact_person ?? '',
            'Billing_Location' => $head->billing_location ?? '',
            'Shipping_FirstName' => $head->shipping_first_name ?? '',
            'Shipping_MiddleName' => $head->shipping_middle_name ?? '',
            'Shipping_LastName' => $head->shipping_last_name ?? '',
            'Shipping_MobileNo' => $head->shipping_mobile_no ?? '',
            'Shipping_EmailID' => $head->shipping_email_id ?? '',
            'Shipping_Address1' => $head->shipping_address1 ?? '',
            'Shipping_Address2' => $head->shipping_address2 ?? '',
            'Shipping_Country' => $head->shipping_country ?? '',
            'Shipping_State' => $head->shipping_state ?? '',
            'Shipping_City' => $head->shipping_city ?? '',
            'Shipping_PinCode' => $head->shipping_pincode ?? '',
            'Shipping_ContactPerson' => $head->shipping_contact_person ?? '',
            'Shipping_Location' => $head->shipping_location ?? '',
            'Payment_Method' => $head->payment_method ?? '',
            'Exfactory_Date' => $head->exfactory_date ?? '',
            'Delivery_Date' => $head->delivery_date ?? '',
            'Delivery_Time' => $head->delivery_time ?? '',
            'Total_Other_Val_1' => $head->total_other_val_1 ?? 0.0,
            'Total_Other_Val_2' => $head->total_other_val_2 ?? 0.0,
            'Total_Other_Val_3' => $head->total_other_val_3 ?? 0.0,
            'Total_Other_Val_4' => $head->total_other_val_4 ?? 0.0,
            'Total_Other_Val_5' => $head->total_other_val_5 ?? 0.0,
            'Total_Other_Val_6' => $head->total_other_val_6 ?? 0.0,
            'Total_Other_Val_7' => $head->total_other_val_7 ?? 0.0,
            'Indirect_Customer_User_Code' => $head->indirect_customer_user_code ?? '',
            'ActEntryPartyUserCode' => $head->act_entry_party_user_code ?? '',
            'Agent_Name' => $head->agent_name ?? '',
            'Company_Name' => $head->company_name ?? '',
            'Transport_Name' => $head->transport_name ?? '',
            'Indirect_Order_No' => $head->indirect_order_no ?? '',
            'Indirect_Order_Date' => $head->indirect_order_date ?? '',
            'Order_Type' => $head->order_type ?? '',
            'Party_Order_Date' => $head->party_order_date ?? '',
            'Doc_Through' => $head->doc_through ?? '',
            'Branch_Order_Date' => $head->branch_order_date ?? '',
            'Delv_Vessel_Fight_No' => $head->delv_vessel_fight_no ?? '',
            'AdvanceEntry' => $advanceEntry,
            'ListItems' => $listItems,
            'Ext_Bill_No' => $head->ext_bill_no ?? '',
        ];
    }

    // =========================================================================
    //  HELPERS
    // =========================================================================

    private function getCurrentFinYearSuffix(): string
    {
        $now = Carbon::now();
        $year = $now->month >= 4 ? $now->year : $now->year - 1;
        return "{$year}" . ($year + 1);
    }
}