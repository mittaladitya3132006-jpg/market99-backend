<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesHourlySummary extends Model
{
    protected $table = 'sales_hourly_summaries';

    protected $fillable = [
        'branch_code',
        'terminal_code',
        'summary_hour',
        'bill_count',
        'total_qty',
        'total_amount',
        'total_discount',
        'total_tax',
        'total_sgst',
        'total_cgst',
        'total_igst',
        'received_at',
    ];

    protected $casts = [
        'summary_hour'   => 'datetime',
        'received_at'    => 'datetime',
        'total_qty'      => 'float',
        'total_amount'   => 'float',
        'total_discount' => 'float',
        'total_tax'      => 'float',
        'total_sgst'     => 'float',
        'total_cgst'     => 'float',
        'total_igst'     => 'float',
    ];
}