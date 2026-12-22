<?php

namespace App\Services;

use App\Jobs\ProcessSaleOrderAndBill;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SaleOrderAndSaleBillSyncService
{
    private const DB_CONN = 'sqlsrv';

    /**
     * MSSQL-safe current datetime string.
     */
    private function nowStr(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    public function syncPending(int $limit = 20): void
    {
        $finYearSuffix = $this->getFinYearSuffix();

        $slHeadTable        = "sl_head{$finYearSuffix}";
        $slTransactionTable = "sl_transaction{$finYearSuffix}";
        $slMpmTable         = "sl_mpm{$finYearSuffix}";

        $pending = DB::connection(self::DB_CONN)
            ->table($slHeadTable . ' as h')
            ->leftJoin('branches as b', 'b.branch_code', '=', 'h.branch_code')
            ->select(
                'h.*',
                'b.accnt_user_code',
                'b.tax_region as branch_tax_region'
            )
            ->where('h.sync_status', 0)
            ->where('h.sync_locked', 0)
            ->where('h.sync_retry', '<', 3)
            ->orderBy('h.created_at', 'asc')
            ->limit($limit)
            ->get();

        if ($pending->isEmpty()) {
            return;
        }

        foreach ($pending as $head) {

            $invoiceNo = $head->invoice_no;

            try {

                // ── Lock Record ─────────────────────────────
                DB::connection(self::DB_CONN)
                    ->table($slHeadTable)
                    ->where('invoice_no', $invoiceNo)
                    ->update([
                        'sync_locked' => 1,
                        'updated_at'  => $this->nowStr(),
                    ]);

                // ── Fetch Items ─────────────────────────────
                $items = DB::connection(self::DB_CONN)
                    ->table($slTransactionTable)
                    ->where('invoice_no', $invoiceNo)
                    ->get();

                if ($items->isEmpty()) {

                    DB::connection(self::DB_CONN)
                        ->table($slHeadTable)
                        ->where('invoice_no', $invoiceNo)
                        ->update([
                            'sync_locked' => 0,
                            'sync_error'  => 'Items not found',
                            'updated_at'  => $this->nowStr(),
                        ]);

                    continue;
                }

                // ── Fetch Tenders ───────────────────────────
                $tenders = DB::connection(self::DB_CONN)
                    ->table($slMpmTable)
                    ->where('invoice_no', $invoiceNo)
                    ->get();

                // ── Build Payload ───────────────────────────
                $orderData = [
                    'Branch_Code'     => $head->branch_code,
                    'Order_Prefix'    => 'SO' . $head->branch_code,
                    'Order_Date'      => Carbon::parse($head->pos_bill_saved_at)->format('d/m/Y'),
                    'Party_User_code' => (string) ($head->accnt_user_code ?? ''),
                    'Party_Order_No'  => $invoiceNo,
                    'Tax_Region'      => $head->branch_tax_region ?? '',
                    'Payment_Method'  => $tenders->first()->mode ?? 'CREDIT',
                    'terminal_code'   => $head->terminal_code ?? '',

                    'ListItems' => $items->map(function ($item) {

                        return [
                            'LogicUser_Code' => $item->item_code,
                            'Order_Qty'      => $item->qty,
                            'Rate'           => $item->rate,
                            'CD_P'           => $item->discount ?? 0,
                            'SPCD_P'         => 0,
                            'TD_P'           => 0,
                            'Scheme_Item'    => 0,
                            'Adjust_Item'    => 0,
                            'Lot_Number'     => '',
                            'AddlItemCode'   => '',
                        ];

                    })->toArray(),
                ];

                // ── Dispatch Queue ─────────────────────────
                ProcessSaleOrderAndBill::dispatch(
                    $orderData,
                    $head->user_id ?? 0
                )->onQueue('sale_order_sync');

            } catch (\Throwable $e) {

                DB::connection(self::DB_CONN)
                    ->table($slHeadTable)
                    ->where('invoice_no', $invoiceNo)
                    ->update([
                        'sync_locked' => 0,
                        'sync_retry'  => DB::raw('sync_retry + 1'),
                        'sync_error'  => substr($e->getMessage(), 0, 1000),
                        'updated_at'  => $this->nowStr(),
                    ]);
            }
        }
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