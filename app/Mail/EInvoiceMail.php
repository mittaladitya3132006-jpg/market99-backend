<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class EInvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $invoiceNo;
    public string $pdfPath;

    public function __construct(string $invoiceNo, string $pdfPath)
    {
        $this->invoiceNo = $invoiceNo;
        $this->pdfPath = $pdfPath;
    }

    public function build()
    {
        return $this->subject("E-Invoice - {$this->invoiceNo}")
            ->view('emails.einvoice')
            ->with(['invoiceNo' => $this->invoiceNo])
            ->attach($this->pdfPath, [
                'as'   => "Invoice_{$this->invoiceNo}.pdf",
                'mime' => 'application/pdf',
            ]);
    }
}