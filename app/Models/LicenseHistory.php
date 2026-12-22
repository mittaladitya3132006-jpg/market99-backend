<?php
// app/Models/LicenseHistory.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicenseHistory extends Model
{
    protected $table = 'license_histories';
    
    protected $fillable = [
        'license_id',
        'action',
        'ip_address',
        'user_agent',
        'details'
    ];

    protected $casts = [
        'details' => 'array',
    ];

    public function license()
    {
        return $this->belongsTo(License::class);
    }
}