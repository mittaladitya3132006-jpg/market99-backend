<?php
// app/Console/Commands/TestSaleOrderBill.php

namespace App\Console\Commands;

use App\Jobs\ProcessSaleOrderAndBill;
use App\Services\ApiConfigService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TestSaleOrderBill extends Command
{
    protected $signature = 'sale:test
                            {--invoice= : Specific invoice_no test karo}
                            {--all-pending : Sab pending/failed records process karo}
                            {--limit=10 : Kitne records process karo}';

    protected $description = 'Sale Order & Bill sync directly test karo (queue bypass)';

    private const DB_CONN = 'sqlsrv';

    public function handle(ApiConfigService $apiConfigService): void
    {
        $finYearSuffix = $this->getFinYearSuffix();

        $slHeadTable = "sl_head{$finYearSuffix}";

        /*
        |--------------------------------------------------------------------------
        | Single Invoice Test
        |--------------------------------------------------------------------------
        */

        if ($invoiceNo = $this->option('invoice')) {

            $head = DB::connection(self::DB_CONN)
                ->table($slHeadTable . ' as h')
                ->leftJoin('branches as b', 'b.branch_code', '=', 'h.branch_code')
                ->select(
                    'h.*',
                    'b.accnt_user_code',
                    'b.tax_region as branch_tax_region'
                )
                ->where('h.invoice_no', $invoiceNo)
                ->first();

            if (! $head) {

                $this->error("Invoice not found: {$invoiceNo}");

                return;
            }

            $this->processRecord(
                $head,
                $slHeadTable,
                $apiConfigService
            );

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | All Pending / Failed Records
        |--------------------------------------------------------------------------
        */

        if ($this->option('all-pending')) {

            $limit = (int) $this->option('limit');

            $pending = DB::connection(self::DB_CONN)
                ->table($slHeadTable . ' as h')
                ->leftJoin('branches as b', 'b.branch_code', '=', 'h.branch_code')
                ->select(
                    'h.*',
                    'b.accnt_user_code',
                    'b.tax_region as branch_tax_region'
                )
                ->whereIn('h.sync_status', [0, 2])
                ->where('h.sync_locked', 0)
                ->where('h.sync_retry', '<', 3)
                ->orderBy('h.created_at', 'asc')
                ->limit($limit)
                ->get();

            if ($pending->isEmpty()) {

                $this->info('No pending record found...');

                return;
            }

            $this->info("Found {$pending->count()} records. Processing...");
            $this->newLine();

            foreach ($pending as $head) {

                $this->processRecord(
                    $head,
                    $slHeadTable,
                    $apiConfigService
                );
            }

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Help
        |--------------------------------------------------------------------------
        */

        $this->error('Option do: --invoice=INV001 ya --all-pending');

        $this->line('');
        $this->line('Examples:');
        $this->line('php artisan sale:test --invoice=S080A27000001');
        $this->line('php artisan sale:test --all-pending');
        $this->line('php artisan sale:test --all-pending --limit=5');
    }

    private function processRecord(
        object $head,
        string $slHeadTable,
        ApiConfigService $apiConfigService
    ): void {

        $invoiceNo = $head->invoice_no;

        $this->line("─────────────────────────────────────────");
        $this->info("Processing: {$invoiceNo}");

        $finYearSuffix      = $this->getFinYearSuffix();
        $slTransactionTable = "sl_transaction{$finYearSuffix}";
        $slMpmTable         = "sl_mpm{$finYearSuffix}";

        try {

            /*
            |--------------------------------------------------------------------------
            | Lock Record
            |--------------------------------------------------------------------------
            */

            DB::connection(self::DB_CONN)
                ->table($slHeadTable)
                ->where('invoice_no', $invoiceNo)
                ->update([
                    'sync_locked' => 1,
                    'updated_at'  => now(),
                ]);

            /*
            |--------------------------------------------------------------------------
            | Fetch Items
            |--------------------------------------------------------------------------
            */

            $items = DB::connection(self::DB_CONN)
                ->table($slTransactionTable)
                ->where('invoice_no', $invoiceNo)
                ->get();

            /*
            |--------------------------------------------------------------------------
            | Fetch Tenders
            |--------------------------------------------------------------------------
            */

            $tenders = DB::connection(self::DB_CONN)
                ->table($slMpmTable)
                ->where('invoice_no', $invoiceNo)
                ->get();

            /*
            |--------------------------------------------------------------------------
            | Validate Items
            |--------------------------------------------------------------------------
            */

            if ($items->isEmpty()) {

                DB::connection(self::DB_CONN)
                    ->table($slHeadTable)
                    ->where('invoice_no', $invoiceNo)
                    ->update([
                        'sync_status' => 2,
                        'sync_locked' => 0,
                        'sync_retry'  => DB::raw('sync_retry + 1'),
                        'sync_error'  => 'Items not found',
                        'updated_at'  => now(),
                    ]);

                $this->warn("Items not found for: {$invoiceNo}");

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | Build Payload
            |--------------------------------------------------------------------------
            */

            $orderData = $this->rebuildOrderData(
                $head,
                $items,
                $tenders
            );

            /*
            |--------------------------------------------------------------------------
            | Direct Process (Queue Bypass)
            |--------------------------------------------------------------------------
            */

            $job = new ProcessSaleOrderAndBill(
                $orderData,
                $head->user_id ?? 0
            );

            $result = $job->process($apiConfigService);

            /*
            |--------------------------------------------------------------------------
            | Success Update
            |--------------------------------------------------------------------------
            */

            DB::connection(self::DB_CONN)
                ->table($slHeadTable)
                ->where('invoice_no', $invoiceNo)
                ->update([
                    'sync_status' => 1,
                    'sync_locked' => 0,
                    'sync_error'  => null,
                    'last_sync_at'=> now(),
                    'updated_at'  => now(),
                ]);

            $this->info("SUCCESS");
            $this->info("Order No   : {$result['order_no']}");
            $this->info("Invoice No : {$result['invoice_no']}");

        } catch (\Throwable $e) {

            /*
            |--------------------------------------------------------------------------
            | Failure Update
            |--------------------------------------------------------------------------
            */

            DB::connection(self::DB_CONN)
                ->table($slHeadTable)
                ->where('invoice_no', $invoiceNo)
                ->update([
                    'sync_status' => 2,
                    'sync_locked' => 0,
                    'sync_retry'  => DB::raw('sync_retry + 1'),
                    'sync_error'  => substr($e->getMessage(), 0, 1000),
                    'updated_at'  => now(),
                ]);

            $this->error("FAILED");
            $this->error($e->getMessage());
        }

        $this->newLine();
    }

    private function rebuildOrderData(
        object $head,
        $items,
        $tenders
    ): array {

        return [

            'Branch_Code'     => $head->branch_code,

            'Order_Prefix'    => 'SO' . $head->branch_code,

            'Order_Date'      => Carbon::parse(
                $head->pos_bill_saved_at
            )->format('d/m/Y'),

            'Party_User_code' => (string) (
                $head->accnt_user_code ?? ''
            ),

            'Party_Order_No'  => $head->invoice_no,

            'Tax_Region'      => $head->branch_tax_region ?? '',

            'Payment_Method'  => $tenders->first()->mode ?? 'CREDIT',

            'terminal_code'   => $head->terminal_code ?? '',

            'ListItems' => $items->map(function ($item) {

                return [

                    'LogicUser_Code' => $item->item_code,

                    'Order_Qty'      => $item->qty,

                    'Rate'           => $item->rate,

                    'CD_P'           => 0,

                    'SPCD_P'         => 0,

                    'TD_P'           => 0,

                    'Scheme_Item'    => 0,

                    'Adjust_Item'    => 0,

                    'Lot_Number'     => '',

                    'AddlItemCode'   => '',
                ];

            })->toArray(),
        ];
    }

    private function getFinYearSuffix(): string
    {
        $now = Carbon::now();

        $year = $now->month >= 4
            ? $now->year
            : $now->year - 1;

        return "{$year}" . ($year + 1);
    }
}