<?php

namespace App\Mail;

use App\Support\InstructorInvitationMailData;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Invites a NEW instructor to present one program (workshop / course / …): what it is, when it is, the one link that completes the
 * profile, and the human text of how long that link stays valid. NEVER a password (the person chooses theirs on the page) and never the
 * meeting link. The invitation link is the only secret in the message.
 *
 * Two bodies: the HTML one (the shared EMC layout with its own header) and a plain-text alternative, so the invitation still reads with
 * images off or in a client that shows text only. The program facts come from InstructorInvitationMailData (built from the Course).
 */
class InstructorCourseInvitationMail extends Mailable
{
    use SerializesModels;

    /**
     * @param  array<string, mixed>|null  $program  InstructorInvitationMailData::fromCourse() / ::build(); null = only the title is known
     */
    public function __construct(
        public readonly string $courseTitle,
        public readonly string $inviteUrl,
        public readonly string $expiresText,
        private readonly ?string $supportEmail = null,
        private readonly ?string $supportName = null,
        private readonly ?array $program = null,
        private readonly ?string $logoUrl = null,
    ) {}

    public static function subjectFor(string $courseTitle, string $kindLabel = 'دورة'): string
    {
        return InstructorInvitationMailData::subject($courseTitle, $kindLabel);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::subjectFor($this->courseTitle, (string) $this->programData()['kind_label']));
    }

    /** The variables both bodies (HTML and text) are rendered with. @return array<string, mixed> */
    public function viewData(): array
    {
        return [
            'program'      => $this->programData(),
            'logoUrl'      => $this->logoUrl ?: rtrim((string) config('app.frontend_url', config('app.url')), '/').'/brand/logos/logo_full_white.png',
            'supportEmail' => $this->supportEmail ?: (string) config('mail.support_email', 'support@edumc.nl'),
            'supportName'  => $this->supportName ?: (string) config('mail.support_name', 'EMC Support'),
        ];
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.instructor-course-invitation',
            text: 'emails.instructor-course-invitation-text',
            with: $this->viewData(),
        );
    }

    /** @return array<string, mixed> */
    private function programData(): array
    {
        return $this->program ?? InstructorInvitationMailData::build($this->courseTitle);
    }
}
