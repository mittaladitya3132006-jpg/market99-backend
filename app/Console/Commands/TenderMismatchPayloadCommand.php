<?php
// app/Console/Commands/TenderMismatchPayloadCommand.php

namespace App\Console\Commands;

use App\Services\SaleBillPayloadService;
use App\Services\ApiConfigService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TenderMismatchPayloadCommand extends Command
{
    protected $signature = 'sale-bill:tender-mismatch-payload
                        {--invoice= : Specific invoice number (skip search, just this one)}
                        {--branch= : Filter by branch_code}
                        {--from= : Bill date from (Y-m-d), applies to pos_bill_saved_at}
                        {--to= : Bill date to (Y-m-d)}
                        {--save : Save each payload as a JSON file in storage/app/tender_mismatch_payloads/}
                        {--push : Also push each generated payload directly to ERP (careful — this actually submits the bill)}
                        {--auto-receipt : Stock-shortage case ke liye SAVE_RECEIPT bhi call karo (careful — actual stock receipt create hoga ERP me)}';

    protected $description = 'Sirf un invoices ke liye ERP payload banata hai jinka sync_status = 2 hai
        aur sync_error in known error-signatures me se koi match karta hai.
        Do cases handle hote hain:
        1) Tender-mismatch — discount ko Rate me bake karta hai (Qty x Rate = exact Subtotal).
        2) Stock-shortage — bill ke saare items ka stock check karke Required vs Available
           vs Shortfall table dikhata hai. --auto-receipt flag ke saath SHORT items ke liye
           SAVE_RECEIPT API se stock receipt bhi bana deta hai.';

    private const DB_CONN = 'sqlsrv';

    // ── Jitne bhi error patterns match karne hain, sab yahan add karo ──────────
    // Har entry ek substring hai jo sync_error column me kahin bhi ho sakta hai
    // (LIKE '%...%' se match hoga). Naya message add karna ho to bas array me
    // ek aur line daal do.
    private const ERROR_SIGNATURES = [
        'do not match with Bill Amount',          // tender mismatch
        'Negative Amount exists at Row No.',          // tender mismatch
        'Unable to Save Invoice for Item Code',   // stock shortage
        'Stock not available for Item Code',  // stock shortage
        'Negative Bill Amount',     // Negative amount
    ];

    public function handle(SaleBillPayloadService $payloadService): int
    {
        $finYearSuffix = $this->getCurrentFinYearSuffix();
        $headTable     = "sl_head{$finYearSuffix}";

        $invoiceNos = [];

        if ($this->option('invoice')) {
            $invoiceNos = [$this->option('invoice')];
        } else {
            $query = DB::connection(self::DB_CONN)
                ->table($headTable)
                ->whereIn('sync_status', [2, 3])
                ->where(function ($q) {
                    $q->whereNull('erp_invoice_no')
                    ->orWhere('erp_invoice_no', '');
                })
                ->where(function ($q) {
                    foreach (self::ERROR_SIGNATURES as $i => $signature) {
                        $method = $i === 0 ? 'where' : 'orWhere';
                        $q->{$method}('sync_error', 'like', '%' . $signature . '%');
                    }
                });

            if ($branch = $this->option('branch')) {
                $query->where('branch_code', $branch);
            }
            if ($from = $this->option('from')) {
                $query->where('pos_bill_saved_at', '>=', Carbon::parse($from)->startOfDay());
            }
            if ($to = $this->option('to')) {
                $query->where('pos_bill_saved_at', '<=', Carbon::parse($to)->endOfDay());
            }

            $invoiceNos = $query->orderBy('pos_bill_saved_at', 'asc')
                ->pluck('invoice_no')
                ->toArray();
        }

        if (empty($invoiceNos)) {
            $this->info('No invoice found matching the error signatures.');
            return self::SUCCESS;
        }

        $this->info("Found " . count($invoiceNos) . " invoice(s).");
        $bar = $this->output->createProgressBar(count($invoiceNos));
        $bar->start();

        $results = [];

        foreach ($invoiceNos as $invoiceNo) {
            try {
                $head = DB::connection(self::DB_CONN)->table($headTable)
                    ->where('invoice_no', $invoiceNo)->first();

                if (!empty($head->erp_invoice_no)) {
                    $this->warn("Skipping {$invoiceNo} — already has erp_invoice_no ({$head->erp_invoice_no}), not pushing again.");
                    $results[] = ['invoice_no' => $invoiceNo, 'pushed' => null, 'message' => 'Skipped — erp_invoice_no already set'];
                    $bar->advance();
                    continue;
                }

                $syncError  = $head->sync_error ?? '';
                $branchCode = (string) ($head->branch_code ?? '');

                $payload = $payloadService->buildFromInvoice($invoiceNo, $finYearSuffix);

                $isStockIssue  = str_contains($syncError, 'Unable to Save Invoice for Item Code') || str_contains($syncError, 'Stock not available for Item Code');
                $isTenderIssue = str_contains($syncError, 'do not match with Bill Amount') || str_contains($syncError, 'Negative Amount exists at Row No.') || str_contains($syncError, 'Negative Bill Amount');

                if ($isTenderIssue) {
                    // ── Discount ko Rate me bake karo — Qty x Rate = exact Subtotal ──
                    $payload = $this->rebaseRatesToNetPayable($invoiceNo, $payload, $finYearSuffix);
                }

                $this->newLine();
                $this->line('─────────────────────────────────────────');
                $tag = $isStockIssue ? ' [STOCK SHORTAGE]' : ($isTenderIssue ? ' [TENDER MISMATCH]' : '');
                $this->info("Payload for Invoice: {$invoiceNo}{$tag}");
                $this->line('─────────────────────────────────────────');
                $this->line(json_encode($payload, JSON_PRETTY_PRINT));

                if ($isTenderIssue) {
                    // ── Tender breakdown ekstra dikhao — kyunki isi ka mismatch tha ──
                    $tenderTotal = array_sum(array_column($payload['TenderDetails'] ?? [], 'Amount'));
                    $itemsTotal  = array_sum(array_map(
                        fn($it) => round((float) $it['Quantity'] * (float) $it['Rate'], 2),
                        $payload['LstItems'] ?? []
                    ));
                    $this->warn("Sum of TenderDetails.Amount: {$tenderTotal}");
                    $this->warn("Sum of LstItems (Qty x Rate): {$itemsTotal}");

                    if (abs($tenderTotal - $itemsTotal) > 0.01) {
                        $this->error("⚠ Still mismatched by " . round($tenderTotal - $itemsTotal, 2) . " — check sl_mpm payment rows for this invoice manually.");
                    }
                }

                if ($isStockIssue) {
                    // ── Sirf comparison dikhao — koi receipt abhi nahi banti ──
                    $this->showStockComparison($invoiceNo, $branchCode, $payload);
                }

                if ($this->option('save')) {
                    $this->savePayloadToFile($invoiceNo, $payload);
                }

                if ($this->option('push')) {
                    $pushResult = $this->pushToErp($invoiceNo, $payload, $finYearSuffix);
                    $this->line($pushResult['success']
                        ? "<info>✔ Pushed to ERP — ERP Invoice: {$pushResult['erp_invoice_no']}</info>"
                        : "<error>✘ Push failed: {$pushResult['message']}</error>");
                    $results[] = ['invoice_no' => $invoiceNo, 'pushed' => $pushResult['success'], 'message' => $pushResult['message']];
                } else {
                    $results[] = ['invoice_no' => $invoiceNo, 'pushed' => null, 'message' => 'Not pushed (no --push flag)'];
                }

            } catch (\Throwable $e) {
                $this->error("Failed for {$invoiceNo}: {$e->getMessage()}");
                Log::error('[TenderMismatchPayload] Failed', [
                    'invoice_no' => $invoiceNo,
                    'error'      => $e->getMessage(),
                ]);
                $results[] = ['invoice_no' => $invoiceNo, 'pushed' => false, 'message' => $e->getMessage()];
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->table(['Invoice No', 'Pushed', 'Message'], array_map(fn($r) => [
            $r['invoice_no'],
            $r['pushed'] === null ? '—' : ($r['pushed'] ? 'Yes' : 'No'),
            $r['message'],
        ], $results));

        return self::SUCCESS;
    }

    // =========================================================================
    //  STOCK COMPARISON — dikhata hai, aur --auto-receipt flag ke saath
    //  SHORT items ke liye SAVE_RECEIPT bhi call kar deta hai.
    // =========================================================================
    private function showStockComparison(string $invoiceNo, string $branchCode, array $payload): void
    {
        $itemCodes = array_column($payload['LstItems'] ?? [], 'LogicUserCode');
        $itemCodes = array_values(array_unique(array_filter($itemCodes)));

        if (empty($itemCodes)) {
            return;
        }

        try {
            $stockByItem = $this->checkStock($branchCode, $itemCodes);
        } catch (\Throwable $e) {
            $this->error("Stock check API failed for {$invoiceNo}: {$e->getMessage()}");
            return;
        }

        $comparison = [];
        $shortItems = [];  // createStockReceipt() ke liye — sirf shortfall wale items

        foreach ($payload['LstItems'] as $item) {
            $code      = $item['LogicUserCode'];
            $qty       = (float) $item['Quantity'];
            $available = $stockByItem[$code] ?? 0.0;
            $shortfall = round($qty - $available, 2);
            $isShort   = $shortfall > 0;

            $comparison[] = [
                'item_code' => $code,
                'required'  => $qty,
                'available' => $available,
                'shortfall' => $isShort ? $shortfall : 0,
                'status'    => $isShort ? 'SHORT' : 'OK',
            ];

            if ($isShort) {
                $shortItems[] = [
                    'item_code'     => $code,
                    'shortfall_qty' => $shortfall,
                    'rate'          => (float) $item['Rate'],
                ];
            }
        }

        $this->newLine();
        $this->info("Stock comparison for {$invoiceNo}:");
        $this->table(
            ['Item Code', 'Required', 'Available', 'Shortfall', 'Status'],
            array_map(fn($it) => [
                $it['item_code'], $it['required'], $it['available'], $it['shortfall'], $it['status'],
            ], $comparison)
        );

        if (empty($shortItems)) {
            $this->info("Sab items ka stock sufficient hai.");
            return;
        }

        $this->warn(count($shortItems) . " item(s) have insufficient stock.");

        if (!$this->option('auto-receipt')) {
            $this->comment("Receipt banane ke liye --auto-receipt flag lagao.");
            return;
        }

        // ── --auto-receipt diya gaya hai — ab SAVE_RECEIPT call karo ────────
        $this->info("Creating stock receipt for {$invoiceNo}...");

        $receiptResult = $this->createStockReceipt($branchCode, $invoiceNo, $shortItems);

        if ($receiptResult['success']) {
            $this->line("<info>✔ Stock receipt created successfully for {$invoiceNo}</info>");
            Log::info('[TenderMismatchPayload] Stock receipt created', [
                'invoice_no'  => $invoiceNo,
                'branch_code' => $branchCode,
                'items'       => $shortItems,
            ]);
        } else {
            $this->line("<error>✘ Stock receipt failed: {$receiptResult['message']}</error>");
            Log::error('[TenderMismatchPayload] Stock receipt failed', [
                'invoice_no'  => $invoiceNo,
                'branch_code' => $branchCode,
                'items'       => $shortItems,
                'error'       => $receiptResult['message'],
            ]);
        }
    }

    /**
     * BRANCH_WISE_STOCK api_config se call karta hai. Ek hi LogicUserCode
     * multiple lots me aa sakta hai (jaisa Postman sample me dikha) — is
     * liye sab lots ka Stock_Qty sum kiya jaata hai per item code.
     */
    private function checkStock(string $branchCode, array $itemCodes): array
    {
        $apiConfigService = app(ApiConfigService::class);

        $payload = [
            "Branch_Codes"     => $branchCode,
            "BranchShortNames" => "",
            "LogicUserCode"    => implode(',', $itemCodes),
            "AddlItemCode"     => "",
            "Godown_Name"      => "MAIN",
            "RequestDate"      => "",
        ];

        $result = $apiConfigService->call('BRANCH_WISE_STOCK', $payload);

        if (!($result['success'] ?? false)) {
            throw new \RuntimeException('BRANCH_WISE_STOCK API call failed');
        }

        $response = $result['response'];

        if (!($response['Status'] ?? false)) {
            throw new \RuntimeException('BRANCH_WISE_STOCK returned error: ' . ($response['Message'] ?? 'Unknown'));
        }

        $stockByItem = [];
        foreach ($response['GetData'] ?? [] as $row) {
            $code = $row['LogicUserCode'] ?? '';
            $stockByItem[$code] = ($stockByItem[$code] ?? 0) + (float) ($row['Stock_Qty'] ?? 0);
        }

        return $stockByItem;
    }

    // =========================================================================
    //  SAVE_RECEIPT — SHORT items ke liye stock receipt banata hai. Ye ab
    //  showStockComparison() se --auto-receipt flag ke saath call hoti hai.
    // =========================================================================
    private function createStockReceipt(string $branchCode, string $invoiceNo, array $shortItems): array
    {
        $apiConfigService = app(ApiConfigService::class);

        $payload = [
            "Branch_Code"  => (int) $branchCode,
            "Doc_Prefix"   => "REC",
            "IssueTo"      => "",
            "GodownName"   => "MAIN",
            "ReceivedFrom" => "m99POS Excess Stk",
            "Remarks"      => "{$branchCode}-{$invoiceNo}",
            "ListItems"    => array_map(fn($item) => [
                "EANCode"            => "",
                "ItemCode"           => $item['item_code'],
                "LotNo"              => "CB-1",
                "Quantity"           => (float) $item['shortfall_qty'],
                "Rate"               => (float) $item['rate'],
                "Mrp"                => 0.0,
                "Manufacturing_Date" => null,
                "Expiry_Date"        => null,
                "LotProductionUnit"  => "",
            ], $shortItems),
        ];

        // ── DEBUG: exact payload jo bhej rahe hain, terminal pe dikhao ──────
        $this->line('SAVE_RECEIPT payload:');
        $this->line(json_encode($payload, JSON_PRETTY_PRINT));

        try {
            $result = $apiConfigService->call('SAVE_RECEIPT', $payload);
        } catch (\Throwable $e) {
            // ApiConfigService::call() khud exception throw kar sakta hai
            // (jaise "config not found") — ye pakadna zaroori hai warna
            // generic "API call failed" hi milta rehta.
            return ['success' => false, 'message' => 'Exception: ' . $e->getMessage()];
        }

        // ── DEBUG: poora raw result dikhao — exact pata chalega kya aaya ────
        $this->line('SAVE_RECEIPT raw result:');
        $this->line(json_encode($result, JSON_PRETTY_PRINT));

        if (!($result['success'] ?? false)) {
            $detail = $result['response'] ?? $result['message'] ?? $result;
            return ['success' => false, 'message' => 'SAVE_RECEIPT API call failed — ' . json_encode($detail)];
        }

        $response = $result['response'] ?? [];

        if (!($response['Status'] ?? false)) {
            return ['success' => false, 'message' => $response['Message'] ?? 'SAVE_RECEIPT rejected — raw: ' . json_encode($response)];
        }

        return ['success' => true, 'message' => 'OK'];
    }

    // =========================================================================
    //  REBASE RATE = SUBTOTAL / QTY  (discount already baked in, fields zeroed)
    // =========================================================================
    //
    // Example: Qty=2, Rate=30, BOGO discount=30, Subtotal(Net Payable)=30
    //   -> New Rate = 30 / 2 = 15
    //   -> Qty x New Rate = 2 x 15 = 30 = Subtotal  ✓
    //
    // sl_transaction.subtotal already holds the correct post-discount net
    // amount for the line (same figure the printed receipt shows), so it's
    // used as-is rather than re-deriving it from CD_P/TD_P/Scheme_Rs — those
    // percentage/flat fields are exactly what was disagreeing with the ERP's
    // own tender-vs-bill-amount check in the first place.
       private function rebaseRatesToNetPayable(string $invoiceNo, array $payload, string $fyCode): array
        {
            $tranTable = "sl_transaction{$fyCode}";
    
            $transactionRows = DB::connection(self::DB_CONN)
                ->table($tranTable)
                ->where('invoice_no', $invoiceNo)
                ->orderBy('id')
                ->get();
    
            // Build lookup keyed by "item_code|rate" -> queue of matching rows
            $lookup = [];
            foreach ($transactionRows as $row) {
                $key = $row->item_code . '|' . number_format((float) $row->rate, 2, '.', '');
                $lookup[$key][] = $row;
            }
    
            $payload['LstItems'] = array_map(function ($item) use (&$lookup) {
                $itemCode    = $item['LogicUserCode'] ?? '';
                $originalRate = (float) ($item['Rate'] ?? 0);
                $qty         = (float) ($item['Quantity'] ?? 0);
    
                $key = $itemCode . '|' . number_format($originalRate, 2, '.', '');
    
                if (empty($lookup[$key]) || $qty <= 0) {
                    // Fallback: koi matching transaction row na mile to as-is
                    // chhod do, taaki silently galat data na bane.
                    return $item;
                }
    
                $txn = array_shift($lookup[$key]); // consume this exact row, won't be reused
    
                $netPayable = (float) $txn->subtotal;
                $newRate    = round($netPayable / $qty, 2);
    
                $item['Rate']           = $newRate;
                $item['CD_P']           = 0.0;
                $item['SPCD_P']         = 0.0;
                $item['TD_P']           = 0.0;
                $item['Scheme_Rs']      = 0.0;
                $item['AdjustItem_Rs']  = 0.0;
                $item['SchemePerUnit']  = 0.0;
    
                return $item;
            }, $payload['LstItems'] ?? []);
    
            return $payload;
        }

    private function savePayloadToFile(string $invoiceNo, array $payload): void
    {
        $filename  = storage_path("app/tender_mismatch_payloads/{$invoiceNo}_" . date('Y-m-d_H-i-s') . '.json');
        $directory = dirname($filename);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($filename, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->line("Saved: {$filename}");
    }

    /**
     * ApiConfigService::call() ka wahi pattern jo ProcessSaleBill aur
     * BillComparisonController::pushToErp() use karte hain.
     */
    private function pushToErp(string $invoiceNo, array $payload, string $fyCode): array
    {
        $apiConfigService = app(ApiConfigService::class);
        $result = $apiConfigService->call('ERP_SALE_BILL', $payload);

        if (!($result['success'] ?? false)) {
            return ['success' => false, 'message' => 'ERP HTTP error', 'erp_invoice_no' => null];
        }

        $response = $result['response'];

        if (!($response['Status'] ?? false)) {
            return ['success' => false, 'message' => $response['Message'] ?? 'ERP rejected the bill', 'erp_invoice_no' => null];
        }

        $headTable = "sl_head{$fyCode}";
        DB::connection(self::DB_CONN)->table($headTable)->where('invoice_no', $invoiceNo)->update([
            'erp_invoice_no'      => $response['Invoice_No'] ?? null,
            'erp_bill_code'       => $response['LastSavedCode'] ?? null,
            'erp_bill_message'    => $response['Message'] ?? null,
            'erp_bill_status'     => 1,
            'erp_bill_print_file' => $response['PrintFile'] ?? null,
            'synced'              => 1,
            'sync_status'         => 1,
            'sync_retry'          => 0,
            'sync_error'          => null,
            'sync_locked'         => 0,
            'sync_locked_at'      => null,
            'last_sync_at'        => now(),
            'updated_at'          => now(),
        ]);

        return ['success' => true, 'message' => 'OK', 'erp_invoice_no' => $response['Invoice_No'] ?? null];
    }

    private function getCurrentFinYearSuffix(): string
    {
        $now  = Carbon::now();
        $year = $now->month >= 4 ? $now->year : $now->year - 1;
        return "{$year}" . ($year + 1);
    }
}