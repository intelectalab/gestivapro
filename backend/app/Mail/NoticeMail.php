<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Correo de aviso con la marca de la organización: título, párrafos y un botón opcional.
 * Lo usan invitaciones, recuperación de contraseña y códigos de ingreso.
 */
class NoticeMail extends Mailable
{
    use Queueable;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public string $subjectLine,
        public string $title,
        public array $lines,
        public ?string $actionText = null,
        public ?string $actionUrl = null,
        public string $brandName = 'TaskFlow Audit',
        public string $brandColor = '#0A3A73',
        public ?string $code = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.notice');
    }
}
