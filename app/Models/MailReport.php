<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailReport extends Model
{
    protected $fillable = [

        'report_key',

        'report_name',

        'mail_group',

        'from_email',

        'from_name',

        'recipients',

        'cc',

        'bcc',

        'subject',

        'is_active',
    ];
}
