<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Invites a NEW instructor to complete their profile for one course: the course name, the one link that does it, and the human text of how
 * long that link stays valid. NEVER a password (the person chooses theirs on the page). The link is the only secret in the message.
 *
 * Two bodies: the HTML one (the shared EMC layout) and a plain-text alternative, so the invitation still reads with images off or in a
 * client that shows text only.
 */
class InstructorCourseInvitationMail extends Mailable
{
    use SerializesModels;

    public function __construct(
        public readonly string $courseTitle,
        public readonly string $inviteUrl,
        public readonly string $expiresText,
        private readonly ?string $supportEmail = null,
        private readonly ?string $supportName = null,
    ) {}

    public static function subjectFor(string $courseTitle): string
    {
        return 'دعوة لإكمال ملفك التدريبي في EMC — '.$courseTitle;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::subjectFor($this->courseTitle));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.instructor-course-invitation',
            text: 'emails.instructor-course-invitation-text',
            with: [
                'supportEmail' => $this->supportEmail ?: (string) config('mail.support_email', 'support@edumc.nl'),
                'supportName'  => $this->supportName ?: (string) config('mail.support_name', 'EMC Support'),
            ],
        );
    }
}
