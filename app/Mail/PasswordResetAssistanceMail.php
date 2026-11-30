<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PasswordResetAssistanceMail extends Mailable
{
    use Queueable;

    public function __construct(
        public User $user,
        public string $temporaryPassword,
        public string $loginUrl
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'GIAM Password Reset Assistance Approved',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.password-reset-assistance',
        );
    }
}
