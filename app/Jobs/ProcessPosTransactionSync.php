<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class ProcessPosTransactionSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries   = 3;
    public $backoff = [30, 60];
    public $payload;

    public function __construct($payload)
    {
        $this->payload = $payload;
    }

    public function handle()
    {
        $data = $this->payload;

        $fyCode    = preg_replace('/\D/', '', (string) $data['fy_code']);
        $headTable = "sl_head{$fyCode}";
        $tranTable = "sl_transaction{$fyCode}";
        $mpmTable  = "sl_mpm{$fyCode}";

        $now = now()->format('Y-m-d H:i:s');
        $data['head']['created_at'] = $now;
        $data['head']['updated_at'] = $now;

        $data['items'] = array_map(function ($item) use ($now) {
            $item['created_at'] = $now;
            $item['updated_at'] = $now;

            $item['taxable_amount']      = round((float) ($item['taxable_amount'] ?? 0), 2);
            $item['tax_amount']          = round((float) ($item['tax_amount'] ?? 0), 2);
            $item['discount']            = round((float) ($item['discount'] ?? 0), 2);
            $item['subtotal']            = round((float) ($item['subtotal'] ?? 0), 2);
            $item['scheme_value']        = round((float) ($item['scheme_value'] ?? 0), 2);
            $item['rate']                = round((float) ($item['rate'] ?? 0), 2);
            $item['mrp']                 = round((float) ($item['mrp'] ?? 0), 2);
            $item['qty']                 = (float) ($item['qty'] ?? 0);
            $item['tax_percent']         = round((float) ($item['tax_percent'] ?? 0), 2);
            $item['coupon_discount_amt'] = round((float) ($item['coupon_discount_amt'] ?? 0), 2);
            $item['coupon_offer_type']   = (int) ($item['coupon_offer_type'] ?? 0);
            $item['sgst_amount']         = round((float) ($item['sgst_amount'] ?? 0), 2);
            $item['cgst_amount']         = round((float) ($item['cgst_amount'] ?? 0), 2);
            $item['igst_amount']         = round((float) ($item['igst_amount'] ?? 0), 2);

            return array_intersect_key($item, array_flip([
                'invoice_no', 'branch_code', 'terminal_code', 'customer_id',
                'financial_year', 'fin_year', 'fy_code', 'month_range', 'hour_range',
                'item_code', 'item_name', 'print_desc', 'scheme_code',
                'qty', 'rate', 'mrp', 'tax_percent', 'discount',
                'subtotal', 'taxable_amount', 'tax_amount',
                'scheme_value', 'schm_type', 'group_name',
                'offer_type', 'ref_invoice_no',
                'pos_scanned_at', 'pos_bill_saved_at',
                'created_at', 'updated_at',
                'vouch_code', 'txn_code',
                'coupon_discount_amt', 'coupon_offer_type', 'sgst_amount', 'cgst_amount', 'igst_amount',
            ]));
        }, $data['items']);

        $data['payments'] = array_map(function ($payment) use ($now) {
            $payment['created_at'] = $now;
            $payment['updated_at'] = $now;
            return $payment;
        }, $data['payments']);

        DB::connection('sqlsrv')->transaction(function () use (
            $data, $headTable, $tranTable, $mpmTable
        ) {
            $exists = DB::connection('sqlsrv')
                ->table($headTable)
                ->where('invoice_no', $data['invoice_no'])
                ->exists();

            if ($exists) return;

            DB::connection('sqlsrv')->table($headTable)->insert($data['head']);
            DB::connection('sqlsrv')->table($tranTable)->insert($data['items']);
            DB::connection('sqlsrv')->table($mpmTable)->insert($data['payments']);
        });
    }
}