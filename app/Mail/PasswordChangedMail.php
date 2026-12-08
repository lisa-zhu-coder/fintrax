<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordChangedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $accountName,
        public string $username,
        public string $recoveryUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Tu contraseña de Fintrax se ha modificado');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.password-changed');
    }
}
