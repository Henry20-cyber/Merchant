<?php

namespace App\Domains\Identity\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class RegistrationOtpMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Verify your email for Account');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.registration-otp',
            text: 'emails.registration-otp-text',
            with: ['code' => $this->code],
        );
    }
}
