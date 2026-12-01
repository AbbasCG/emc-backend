<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an approved ambassador that an account was created for them and gives the one link that completes it. Carries the greeting
 * name, the invitation URL and the human text of how long it stays valid. NEVER a password: the person chooses theirs on the page.
 */
class AmbassadorAccountInvitationMail extends Mailable
{
    use SerializesModels;

    public function __construct(
        public readonly string $name,
        public readonly string $inviteUrl,
        public readonly string $expiresText,
        public readonly ?string $ambassadorNumber = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'تم إنشاء حسابك كسفير في منصة EMC — أكمل الدعوة');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.ambassador-account-invitation');
    }
}
