<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserDeviceLockSetting extends Model
{
    protected $fillable = [
        'user_id',
        'role_id',
        'can_force_terminate',
        'allow_multi_device',
    ];

    protected $casts = [
        'can_force_terminate' => 'boolean',
        'allow_multi_device'  => 'boolean',
    ];

    // ── Scopes ────────────────────────────────────────────────────────────

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId)->whereNull('role_id');
    }

    public function scopeForRole($query, int $roleId)
    {
        return $query->whereNull('user_id')->where('role_id', $roleId);
    }

    public function scopeGlobal($query)
    {
        return $query->whereNull('user_id')->whereNull('role_id');
    }
}