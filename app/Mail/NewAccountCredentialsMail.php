<?php

namespace App\Mail;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class NewAccountCredentialsMail extends Mailable
{
    use Queueable;

    public ?string $loginUrl;

    public string $expiresAtFormatted;

    /**
     * Queueable trait is present for Laravel Mailable compatibility, but callers MUST use Mail::send()
     * synchronously so plaintext temporary passwords are NEVER serialized into a database queue/jobs table.
     */
    public function __construct(
        public User $user,
        public string $temporaryPassword,
        ?string $loginUrl = null,
        public bool $isReset = false,
        ?CarbonInterface $expiresAt = null
    ) {
        $this->loginUrl = $loginUrl ?: (rtrim((string) config('app.frontend_url'), '/') . '/login');
        $expiry = ($expiresAt ?? $user->temp_password_expires_at ?? now()->addHours((int) config('auth.temp_password_expiry_hours', 72)))
            ->copy()
            ->setTimezone('Asia/Colombo');
        $this->expiresAtFormatted = $expiry->format('j M Y, g:i A') . ' (Sri Lanka time)';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->isReset
                ? 'Your GIAM Temporary Password Has Been Reset'
                : 'Your GIAM Account Is Ready',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.new-account-credentials',
            text: 'emails.new-account-credentials-text',
        );
    }
}
