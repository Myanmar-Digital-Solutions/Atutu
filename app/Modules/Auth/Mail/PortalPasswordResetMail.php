<?php

namespace App\Modules\Auth\Mail;

use App\Modules\Users\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PortalPasswordResetMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $resetUrl,
        public readonly string $portalLabel,
        public readonly int $expiresInMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Reset your '.$this->portalLabel.' password',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.portal-password-reset',
            with: [
                'name' => $this->user->name ?: 'there',
                'url' => $this->resetUrl,
                'portal' => $this->portalLabel,
                'minutes' => $this->expiresInMinutes,
            ],
        );
    }
}
