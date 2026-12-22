<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Models\UserBranchRole;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'user_uid',
    ];

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id', 'id');
    }

    public function branchRoles()
    {
        return $this->hasMany(UserBranchRole::class, 'user_id', 'id');
    }

    public function activeBranchRole()
    {
        return $this->hasOne(UserBranchRole::class, 'user_id', 'id')
            ->where('is_active', 1)
            ->latestOfMany();
    }
}
