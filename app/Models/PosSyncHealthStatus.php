<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosSyncHealthStatus extends Model
{
    protected $table = 'pos_sync_health_status';

    protected $fillable = [
        'device_uid',
        'branch_code',
        'pending_count',
        'processing_count',
        'failed_count',
        'dead_count',
        'stuck_count',
        'oldest_stuck_at',
        'stuck_rows',
        'reported_at',
        'last_heartbeat_at',
    ];

    protected $casts = [
        'stuck_rows'        => 'array',
        'oldest_stuck_at'   => 'datetime',
        'reported_at'       => 'datetime',
        'last_heartbeat_at' => 'datetime',
    ];
}