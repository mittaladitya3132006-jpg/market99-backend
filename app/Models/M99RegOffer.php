<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class M99RegOffer extends Model
{
    protected $table = 'm99_reg_offer';

    protected $fillable = [
        'schm_type',
        'schm_camp_nm',
        'schm_camp_grp',
        'group_name',
        'itm_code',
        'start_date',
        'start_day',
        'end_date',
        'end_day',
        'regStatus',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date'   => 'date',
    ];
}
