<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class BranchSaleReportUrlMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $mailSubject,
        public string $bodyText,
    ) {}

    public function build()
    {
        return $this->subject($this->mailSubject)
            ->view('emails.branch-sale-report-url')
            ->with(['bodyText' => $this->bodyText]);
    }
}