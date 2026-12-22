<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    protected $table = 'branches';

    protected $fillable = [
        'branch_code',
        'branch_name',
        'short_name',
        'wh_store_code',

        'state',
        'gst_state_code',
        'city',
        'pin_code',

        'store_grade',
        'tax_region',

        'gst_number',
        'gst_date',

        'accnt_name',
        'accnt_user_code',

        'branch_phone_number',
        'mobile_no',

        'address',

        'opn_date',
        'cls_date',

        'is_active',
    ];

    protected $casts = [
        'gst_date' => 'date',
        'opn_date' => 'date',
        'cls_date' => 'date',
        'is_active' => 'boolean',
    ];

    // 🔗 Reverse mapping
    public function userBranchRoles()
    {
        return $this->hasMany(UserBranchRole::class);
    }
}
