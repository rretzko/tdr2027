<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Pivots\SchoolTeacher;
use App\Models\Teacher;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To a teacher another teacher says they replaced. Their students move on
 * $transferDate unless they use $objectionUrl — see ReplacementTransferNotice.
 */
class ReplacedTeacherNoticeMail extends Mailable
{
    public function __construct(
        public SchoolTeacher $schoolTeacher,
        public Teacher $replacedTeacher,
        public string $objectionUrl,
        public CarbonInterface $transferDate,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Are you still teaching at '.$this->schoolTeacher->school->name.'?',
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.replaced-teacher-notice');
    }
}
