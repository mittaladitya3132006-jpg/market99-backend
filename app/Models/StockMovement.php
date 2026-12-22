<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class StockMovement extends Model
{
    protected $table = 'stock_movements';

    public const STATUS_PENDING   = 'PENDING';
    public const STATUS_PUSHED    = 'PUSHED';
    public const STATUS_PARTIAL   = 'PARTIAL';
    public const STATUS_FAILED    = 'FAILED';
    public const STATUS_CANCELLED = 'CANCELLED';

    protected $fillable = [
        'uuid',
        'movement_no',
        'org_code',
        'org_id',
        'branch_id',
        'status',
        'remarks',
        'attempts',
        'oracle_ref',
        'error_message',
        'created_by',
        'pushed_at',
    ];

    protected $casts = [
        'org_id'     => 'integer',
        'branch_id'  => 'integer',
        'attempts'   => 'integer',
        'created_by' => 'integer',
        'pushed_at'  => 'datetime',
    ];

    protected static function booted(): void
    {
        // uuid na diya ho to auto-generate (client se aaye to wahi rahega: double submit block ke liye)
        static::creating(function (self $m) {
            if (empty($m->uuid)) {
                $m->uuid = (string) Str::uuid();
            }
            if (empty($m->status)) {
                $m->status = self::STATUS_PENDING;
            }
        });
    }

    // ---------- Relations ----------

    public function lines(): HasMany
    {
        return $this->hasMany(StockMovementLine::class, 'movement_id');
    }

    // ---------- State helpers ----------

    /** Retry sirf FAILED / PARTIAL pe (sirf failed lines dobara jayengi) */
    public function canRetry(): bool
    {
        return in_array($this->status, [self::STATUS_FAILED, self::STATUS_PARTIAL], true);
    }

    /** Cancel tabhi jab Oracle me kuch push nahi hua (PENDING ya poora FAILED) */
    public function canCancel(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_FAILED], true);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, [self::STATUS_PUSHED, self::STATUS_CANCELLED], true);
    }

    // ---------- Scopes ----------

    public function scopeForOrg(Builder $q, string $orgCode): Builder
    {
        return $q->where('org_code', $orgCode);
    }

    public function scopeWithStatus(Builder $q, string $status): Builder
    {
        return $q->where('status', $status);
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('status', [self::STATUS_PENDING, self::STATUS_PARTIAL, self::STATUS_FAILED]);
    }
}