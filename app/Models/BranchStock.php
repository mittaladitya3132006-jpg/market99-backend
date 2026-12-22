<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BranchStock extends Model
{
    protected $table = 'branch_stock';

    protected $fillable = [
        'branch_code',
        'item_code',
        'lot_code',
        'lot_number',
        'godown_name',
        'stock_qty',
        'saleable_qty',
        'lot_mrp',
        'sale_rate',
        'bin_code',
        'bin_name',
        'synced_at',
    ];

    protected $casts = [
        'stock_qty'    => 'decimal:2',
        'saleable_qty' => 'decimal:2',
        'lot_mrp'      => 'decimal:2',
        'sale_rate'    => 'decimal:2',
        'synced_at'    => 'datetime',
    ];
}
