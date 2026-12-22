<?php
// app/Models/LicenseRenewal.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicenseRenewal extends Model
{
    protected $table = 'license_renewals';
    
    protected $fillable = [
        'license_id',
        'duration_months',
        'old_expiry_date',
        'new_expiry_date',
        'amount_paid',
        'payment_method',
        'transaction_id',
        'notes'
    ];

    protected $casts = [
        'old_expiry_date' => 'datetime',
        'new_expiry_date' => 'datetime',
        'amount_paid' => 'decimal:2',
    ];

    public function license()
    {
        return $this->belongsTo(License::class);
    }
}