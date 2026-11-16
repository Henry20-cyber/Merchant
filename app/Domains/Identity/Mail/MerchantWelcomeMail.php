<?php

namespace App\Domains\Identity\Mail;

use App\Domains\Organization\Models\Business;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class MerchantWelcomeMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly User $user,
        public readonly Business $business,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Welcome to Account');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.merchant-welcome',
            text: 'emails.merchant-welcome-text',
            with: [
                'user' => $this->user,
                'business' => $this->business,
                'loginUrl' => config('registration.frontend_url').'/login',
                'helpUrl' => config('registration.frontend_url').'/help',
                'supportEmail' => config('registration.support_email'),
                'supportWhatsapp' => config('registration.support_whatsapp'),
            ],
        );
    }
}
