<?php
// app/Models/LicenseActivation.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicenseActivation extends Model
{
    protected $table = 'license_activations';
    
    protected $fillable = [
        'license_id',
        'device_id',
        'device_name',
        'ip_address',
        'user_agent',
        'activated_at',
        'deactivated_at',
        'is_active',
        'updated_at',
        'created_at'
    ];

    protected $casts = [
        'activated_at' => 'datetime',
        'deactivated_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function license()
    {
        return $this->belongsTo(License::class);
    }
}