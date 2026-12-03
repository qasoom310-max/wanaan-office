<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A short office email: a heading, a few lines or a list, and one button into the office.
 */
class OfficeMail extends Mailable
{
    use Queueable;

    /**
     * @param  list<string>  $lines
     * @param  list<string>  $items
     */
    public function __construct(
        public string $title,
        public array $lines,
        public array $items = [],
        public ?string $button = null,
        public ?string $link = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.office');
    }
}
