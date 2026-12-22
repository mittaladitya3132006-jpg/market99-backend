<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserBranchRole extends Model
{
    protected $table = 'user_branch_roles';

    protected $fillable = [
        'user_id',
        'branch_code',
        'role_id',
        'is_active',
        'assigned_at',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_code', 'branch_code');
    }

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id', 'id');
    }
}
