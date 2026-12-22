<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PcmMail extends Mailable
{
    use Queueable;

    public function __construct(public string $title, public string $body) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[M99 PCM] ' . $this->title);
    }

    public function content(): Content
    {
        return new Content(view: 'pcm.mail');
    }
}
