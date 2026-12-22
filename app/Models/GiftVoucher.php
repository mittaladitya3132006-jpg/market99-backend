<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GiftVoucher extends Model
{
    protected $connection = 'sqlsrv';
    protected $table      = 'gift_vouchers';

    protected $fillable = [
        'voucher_no',
        'amount',
        'balance',
        'issued_by',
        'issued_at',
        'issued_branch',
        'status',
        'used_in_invoice',
        'used_at',
        'used_branch',
        'expiry_date',
        'sync_status',
    ];

    protected $casts = [
        'amount'      => 'float',
        'balance'     => 'float',
        'issued_at'   => 'datetime',
        'used_at'     => 'datetime',
        'expiry_date' => 'date',
        'sync_status' => 'integer',
    ];

    // Active + unexpired scope
    public function scopeUsable($query)
    {
        return $query->where('status', 'active')
                     ->where(function ($q) {
                         $q->whereNull('expiry_date')
                           ->orWhere('expiry_date', '>=', now()->toDateString());
                     });
    }
}