<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovementLine extends Model
{
    protected $table = 'stock_movement_lines';

    public const STATUS_PENDING   = 'PENDING';
    public const STATUS_PUSHED    = 'PUSHED';
    public const STATUS_FAILED    = 'FAILED';
    public const STATUS_CANCELLED = 'CANCELLED';

    protected $fillable = [
        'movement_id',
        'on_hand_stock_id',
        'item_code',
        'item_description',
        'lot_no',
        'from_subinventory',
        'from_locator',
        'to_subinventory',
        'to_locator',
        'qty',
        'uom',
        'status',
        'error_message',
    ];

    protected $casts = [
        'movement_id'      => 'integer',
        'on_hand_stock_id' => 'integer',
        'qty'              => 'decimal:3',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $l) {
            if (empty($l->status)) {
                $l->status = self::STATUS_PENDING;
            }
        });
    }

    // ---------- Normalizers (OnHandStock wale hi, taaki ek hi rule rahe) ----------

    public function setLotNoAttribute($value): void
    {
        $this->attributes['lot_no'] = OnHandStock::normalizeLot($value);
    }

    public function setFromLocatorAttribute($value): void
    {
        $this->attributes['from_locator'] = OnHandStock::normalizeLocator($value);
    }

    public function setToLocatorAttribute($value): void
    {
        $this->attributes['to_locator'] = OnHandStock::normalizeLocator($value);
    }

    // ---------- Relations ----------

    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'movement_id');
    }

    /** Source row jisme reserved_qty badha tha */
    public function onHandStock(): BelongsTo
    {
        return $this->belongsTo(OnHandStock::class, 'on_hand_stock_id');
    }

    // ---------- Helpers ----------

    /** Retry / push ke liye sirf PENDING aur FAILED lines uthani hain */
    public function isRetryable(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_FAILED], true);
    }

    /** Source aur destination bilkul same to nahi (DB CHECK ke saath code level guard) */
    public function isSameLocation(): bool
    {
        return $this->from_subinventory === $this->to_subinventory
            && OnHandStock::normalizeLocator($this->from_locator) === OnHandStock::normalizeLocator($this->to_locator);
    }

    public function getFromLocatorLabelAttribute(): string
    {
        return $this->from_locator === '' ? OnHandStock::NO_LOCATOR_LABEL : $this->from_locator;
    }

    public function getToLocatorLabelAttribute(): string
    {
        return $this->to_locator === '' ? OnHandStock::NO_LOCATOR_LABEL : $this->to_locator;
    }
}