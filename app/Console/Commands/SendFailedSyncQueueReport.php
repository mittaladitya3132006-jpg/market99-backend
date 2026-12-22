<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

use App\Exports\FailedSyncQueueExport;
use App\Mail\FailedSyncQueueReportMail;
use App\Models\PosFailedSyncQueue;
use App\Services\MailReportService;

class SendFailedSyncQueueReport extends Command
{
    /*
    |--------------------------------------------------------------------------
    | Command Signature
    |--------------------------------------------------------------------------
    */

    protected $signature = 'pos:send-failed-sync-report';

    /*
    |--------------------------------------------------------------------------
    | Command Description
    |--------------------------------------------------------------------------
    */

    protected $description = 'Send Excel report for unsent failed sync queue rows';

    /*
    |--------------------------------------------------------------------------
    | Handle Command
    |--------------------------------------------------------------------------
    */

    public function handle()
    {
        /*
        |--------------------------------------------------------------------------
        | Get Pending Rows
        |--------------------------------------------------------------------------
        */

        $rows = PosFailedSyncQueue::where('mail_sent', 0)
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {

            $this->info(
                'No unsent failed sync rows found.'
            );

            return 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Get Mail Configuration
        |--------------------------------------------------------------------------
        */

        $config = MailReportService::getConfig(
            'failed_sync_queue'
        );

        if (!$config) {

            $this->error(
                'Mail configuration not found.'
            );

            return 1;
        }

        /*
        |--------------------------------------------------------------------------
        | Generate Excel File
        |--------------------------------------------------------------------------
        */

        $fileName =
            'failed_sync_queue_report_' .
            now()->format('Ymd_His') .
            '.xlsx';

        Excel::store(
            new FailedSyncQueueExport($rows),
            $fileName,
            'local'
        );

        /*
        |--------------------------------------------------------------------------
        | Get Full File Path
        |--------------------------------------------------------------------------
        */

        $filePath = Storage::disk('local')
            ->path($fileName);

        $this->info(
            "Generated file path: {$filePath}"
        );

        /*
        |--------------------------------------------------------------------------
        | Validate File Exists
        |--------------------------------------------------------------------------
        */

        if (!file_exists($filePath)) {

            $this->error(
                "Excel file not found: {$filePath}"
            );

            return 1;
        }

        /*
        |--------------------------------------------------------------------------
        | Prepare Emails
        |--------------------------------------------------------------------------
        */

        $to = MailReportService::emails(
            $config->recipients
        );

        $cc = MailReportService::emails(
            $config->cc
        );

        $bcc = MailReportService::emails(
            $config->bcc
        );

        /*
        |--------------------------------------------------------------------------
        | Send Mail
        |--------------------------------------------------------------------------
        */

        Mail::to($to)
            ->cc($cc)
            ->bcc($bcc)
            ->send(
                (
                    new FailedSyncQueueReportMail(
                        $filePath,
                        $rows->count(),
                        $config->subject
                    )
                )->from(
                    $config->from_email,
                    $config->from_name
                )
            );

        /*
        |--------------------------------------------------------------------------
        | Update Rows
        |--------------------------------------------------------------------------
        */

        PosFailedSyncQueue::whereIn(
            'id',
            $rows->pluck('id')->all()
        )->update([

            'mail_sent' => 1,

            'mail_sent_at' => now(),

            'updated_at' => now(),
        ]);

        /*
        |--------------------------------------------------------------------------
        | Success Message
        |--------------------------------------------------------------------------
        */

        $this->info(
            "Mail sent successfully for {$rows->count()} rows."
        );

        return 0;
    }
}