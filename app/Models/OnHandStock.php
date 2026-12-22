<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OnHandStock extends Model
{
    protected $table = 'On_Hand_Stock';

    protected $fillable = [
        'org_id',
        'org_code',
        'branch_id',
        'item_code',
        'item_description',
        'subinventory_code',
        'locator_code',
        'lot_no',
        'onhand_qty',
        'reserved_qty',
        'uom',
        'last_synced_at',
    ];

    protected $casts = [
        'org_id'         => 'integer',
        'branch_id'      => 'integer',
        'onhand_qty'     => 'decimal:3',
        'reserved_qty'   => 'decimal:3',
        'last_synced_at' => 'datetime',
    ];

    /** Oracle jab locator nahi hota to ye string bhejta hai */
    public const NO_LOCATOR_LABEL = '-NO LOCATOR-';

    // ---------- Normalizers (sync aur movement dono yahi use karein) ----------

    public static function normalizeLocator(?string $locator): string
    {
        $locator = trim((string) $locator);

        return strcasecmp($locator, self::NO_LOCATOR_LABEL) === 0 ? '' : $locator;
    }

    public static function normalizeLot(?string $lot): string
    {
        return trim((string) $lot);
    }

    // Model se save karte waqt bhi NULL / "-NO LOCATOR-" kabhi DB me na jaye
    public function setLocatorCodeAttribute($value): void
    {
        $this->attributes['locator_code'] = self::normalizeLocator($value);
    }

    public function setLotNoAttribute($value): void
    {
        $this->attributes['lot_no'] = self::normalizeLot($value);
    }

    // ---------- Accessors ----------

    /** Available = onhand - reserved (alag column nahi, taaki out-of-sync na ho) */
    public function getAvailableQtyAttribute(): float
    {
        return round((float) $this->onhand_qty - (float) $this->reserved_qty, 3);
    }

    /** UI me locator khali ho to dikhane ke liye label */
    public function getLocatorLabelAttribute(): string
    {
        return $this->locator_code === '' ? self::NO_LOCATOR_LABEL : $this->locator_code;
    }

    // ---------- Scopes ----------

    public function scopeForOrg(Builder $q, string $orgCode): Builder
    {
        return $q->where('org_code', $orgCode);
    }

    public function scopeInLocation(Builder $q, string $subinventory, ?string $locator = null): Builder
    {
        return $q->where('subinventory_code', $subinventory)
                 ->where('locator_code', self::normalizeLocator($locator));
    }

    /** Sirf wahi rows jinme move karne layak stock bacha hai */
    public function scopeAvailable(Builder $q): Builder
    {
        return $q->whereRaw('(onhand_qty - reserved_qty) > 0');
    }
}