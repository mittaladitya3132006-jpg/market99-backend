<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MstEdc extends Model
{
    protected $connection = 'sqlsrv'; 

    protected $table = 'mst_edc';

    protected $fillable = [
        'branch_code','terminal_code','provider','terminal_name',
        'tid','mid','vpa','is_active','merchant_key','paytm_base_url',
        'ecr_channel_id','ecr_app_version','created_by','updated_by'
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    // TODO: 5-10 store pe testing hone ke baad merchant_key ko wapas encrypt/decrypt
    // karna hai — pehle yahan set-mutator tha jo Crypt::encryptString() karta tha,
    // abhi ke liye hata diya hai taaki value plain hi save ho (controller bhi
    // ab decrypt nahi karta, as-is DB value return karta hai).
}