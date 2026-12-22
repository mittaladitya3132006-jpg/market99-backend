<?php

namespace App\Services;

use App\Models\MailReport;

class MailReportService
{
    /*
    |--------------------------------------------------------------------------
    | Get Mail Config
    |--------------------------------------------------------------------------
    */

    public static function getConfig(string $reportKey)
    {
        return MailReport::where('report_key', $reportKey)
            ->where('is_active', 1)
            ->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Convert Emails String To Array
    |--------------------------------------------------------------------------
    */

    public static function emails(?string $emails): array
    {
        return collect(explode(',', $emails ?? ''))
            ->map(fn($mail) => trim($mail))
            ->filter()
            ->values()
            ->all();
    }
}