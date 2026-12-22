<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory;

    protected $table = 'customers';

    protected $fillable = [
        'customer_code',
        'customer_type',
        'name',
        'mobile',
        'at_branch',
        'is_active'
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function address()
    {
        return $this->hasOne(\App\Models\CustomerAddress::class, 'customer_id');
    }

    public function taxProfile()
    {
        return $this->hasOne(\App\Models\CustomerTaxProfile::class, 'customer_id');
    }
}