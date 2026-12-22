<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosFailedSyncQueue extends Model
{
    protected $table = 'pos_failed_sync_queue';

    protected $guarded = [];
}