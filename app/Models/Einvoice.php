<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Einvoice extends Model
{
    protected $table = 'einvoices';

    protected $fillable = [
        'bill_id',
        'invoice_no',
        'invoice_date',
        'customer_gstin',
        'customer_email',
        'request_payload',
        'response_payload',
        'irn',
        'ack_no',
        'ack_date',
        'signed_invoice',
        'signed_qr_code',
        'pdf_path',
        'status',
        'error_message',
        'emailed_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'emailed_at' => 'datetime',
    ];
}