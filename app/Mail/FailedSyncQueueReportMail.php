<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class FailedSyncQueueReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $filePath;
    public int $rowCount;

    public function __construct(string $filePath, int $rowCount)
    {
        $this->filePath = $filePath;
        $this->rowCount = $rowCount;
    }

    public function build()
    {
        return $this->subject("POS Failed Sync Report ({$this->rowCount} rows)")
            ->view('emails.failed_sync_queue_report')
            ->with([
                'rowCount' => $this->rowCount,
            ])
            ->attach($this->filePath, [
                'as' => 'failed_sync_queue_report.xlsx',
                'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
    }
}