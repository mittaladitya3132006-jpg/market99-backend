<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerTaxProfile extends Model
{
    protected $table = 'customer_tax_profiles';

    protected $fillable = [
        'customer_id',
        'gstin',
        'pan',
        'company_name',
        'place_of_supply',
        'registration_type',
        'effective_from'
    ];

    public function customer()
    {
        return $this->belongsTo(\App\Models\Customer::class, 'customer_id');
    }
}