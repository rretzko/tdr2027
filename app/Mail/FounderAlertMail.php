<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A short "needs your attention" email to the Founder (config
 * billing.founder_email), with one button to the page where it's handled.
 */
class FounderAlertMail extends Mailable
{
    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public string $alertSubject,
        public string $heading,
        public array $lines,
        public string $actionUrl,
        public string $actionText,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->alertSubject);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.founder-alert');
    }
}
