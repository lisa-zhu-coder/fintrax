<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EmployeeChangeDecidedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $fieldLabel,
        public string $result,
        public string $statusUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Tu solicitud de ficha ya tiene respuesta');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.employee-change-decided');
    }
}
