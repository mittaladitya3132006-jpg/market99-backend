<?php
// app/Models/License.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class License extends Model
{
    protected $table = 'licenses';
    
    protected $fillable = [
        'license_key',
        'device_id',
        'device_name',
        'customer_name',
        'customer_email',
        'customer_phone',
        'is_active',
        'expires_at',
        'activated_at',
        'last_validated_at',
        'validation_count',
        'renewal_count',
        'license_type',
        'notes'
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'activated_at' => 'datetime',
        'last_validated_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    // Relationships
    public function history()
    {
        return $this->hasMany(LicenseHistory::class);
    }

    public function renewals()
    {
        return $this->hasMany(LicenseRenewal::class);
    }

    public function activations()
    {
        return $this->hasMany(LicenseActivation::class);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeExpired($query)
    {
        return $query->where('expires_at', '<', Carbon::now());
    }

    public function scopeValid($query)
    {
        return $query->where('is_active', true)
                     ->where(function($q) {
                         $q->whereNull('expires_at')
                           ->orWhere('expires_at', '>', Carbon::now());
                     });
    }

    public function scopeByLicenseKey($query, $licenseKey)
    {
        return $query->where('license_key', $licenseKey);
    }

    // Accessors
    public function getIsExpiredAttribute()
    {
        if (!$this->expires_at) {
            return false;
        }
        return $this->expires_at->isPast();
    }

    public function getDaysLeftAttribute()
    {
        if (!$this->expires_at) {
            return null;
        }
        return Carbon::now()->diffInDays($this->expires_at, false);
    }

    public function getStatusAttribute()
    {
        if (!$this->is_active) {
            return 'inactive';
        }
        
        if ($this->expires_at && $this->expires_at->isPast()) {
            return 'expired';
        }
        
        if (is_null($this->device_id)) {
            return 'pending_activation';
        }
        
        return 'active';
    }

    // Helper methods
    public function markAsValidated()
    {
        $this->validation_count++;
        $this->last_validated_at = Carbon::now();
        $this->save();
    }

    public function incrementRenewalCount()
    {
        $this->renewal_count++;
        $this->save();
    }

    public function activate($deviceId, $deviceName = null, $ip = null)
    {
        $this->device_id = $deviceId;
        $this->device_name = $deviceName;
        $this->activated_at = Carbon::now();
        $this->is_active = true;
        $this->save();

        // Create activation record
        $this->activations()->create([
            'device_id' => $deviceId,
            'device_name' => $deviceName,
            'ip_address' => $ip,
            'activated_at' => Carbon::now(),
            'is_active' => true
        ]);

        return $this;
    }
}