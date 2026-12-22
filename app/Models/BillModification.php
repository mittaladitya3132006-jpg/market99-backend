<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillModification extends Model
{
    protected $table = 'bill_modifications';

    // Central MSSQL default connection. If central uses a named connection, set it here:
    // protected $connection = 'sqlsrv';

    public const ACTION_EDIT_ITEMS    = 'EDIT_ITEMS';
    public const ACTION_EDIT_CUSTOMER = 'EDIT_CUSTOMER';
    public const ACTION_EDIT_TENDER   = 'EDIT_TENDER';
    public const ACTION_CANCEL        = 'CANCEL';

    public const STATUS_APPLIED = 'APPLIED';
    public const STATUS_FAILED  = 'FAILED';

    // Only these sync_status values are modifiable
    public const MODIFIABLE_SYNC_STATUS = [2, 3];
    public const CANCELLED_SYNC_STATUS  = 9;

    protected $fillable = [
        'fy', 'head_id', 'branch_code', 'terminal_code', 'invoice_no', 'doc_type',
        'action', 'reason', 'before_json', 'after_json',
        'sync_status_before', 'sync_status_after',
        'status', 'error_message',
        'requested_by', 'applied_at',
    ];

    protected $casts = [
        'before_json' => 'array',
        'after_json'  => 'array',
        'applied_at'  => 'datetime',
    ];

    /**
     * Dynamic FY table names, e.g. fy = '20262027'.
     * FY is validated (8 digits) before it is ever used in a table name.
     */
    public static function fyTables(string $fy): array
    {
        if (!preg_match('/^\d{8}$/', $fy)) {
            throw new \InvalidArgumentException('Invalid FY: ' . $fy);
        }

        return [
            'head'  => "sl_head{$fy}",
            'trans' => "sl_transaction{$fy}",
            'mpm'   => "sl_mpm{$fy}",
        ];
    }

    public static function isModifiableStatus($status): bool
    {
        return $status !== null && in_array((int) $status, self::MODIFIABLE_SYNC_STATUS, true);
    }
}