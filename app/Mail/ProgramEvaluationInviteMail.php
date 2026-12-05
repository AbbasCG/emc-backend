<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The post-program evaluation invitation: the program, one short text and ONE button to the secure evaluation page. The link carries a
 * one-time-use token in the URL FRAGMENT (`/evaluate#t=…`), so it never reaches a server access log. No meeting link, no schedule.
 */
class ProgramEvaluationInviteMail extends Mailable
{
    use SerializesModels;

    public function __construct(
        public readonly string $programTitle,
        public readonly string $kind,            // workshop | course
        public readonly string $evaluateUrl,
        public readonly int $expiresDays,
        public readonly ?string $recipientName = null,
        public readonly ?string $coverUrl = null,
        public readonly ?string $coverEmbedPath = null,
        public readonly ?string $excerpt = null,
        private readonly ?string $logoUrl = null,
    ) {}

    public static function kindLabel(string $kind): string
    {
        return $kind === 'workshop' ? 'الورشة' : 'الدورة';
    }

    public static function subjectFor(string $programTitle, string $kind): string
    {
        return 'قيّم '.self::kindLabel($kind).' «'.$programTitle.'» — مركز EMC';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: self::subjectFor($this->programTitle, $this->kind));
    }

    /** @return array<string, mixed> */
    public function viewData(): array
    {
        $noun = self::kindLabel($this->kind);

        return [
            'programTitle'  => $this->programTitle,
            'kind'          => $this->kind,
            'noun'          => $noun,
            'buttonLabel'   => 'تقييم '.$noun,
            'evaluateUrl'   => $this->evaluateUrl,
            'expiresDays'   => $this->expiresDays,
            'recipientName' => $this->recipientName,
            'coverUrl'      => $this->coverUrl,
            'coverEmbed'    => $this->coverEmbedPath,
            'excerpt'       => $this->excerpt,
            'logoUrl'       => $this->logoUrl ?: rtrim((string) config('app.frontend_url', config('app.url')), '/').'/brand/logos/logo_full_white.png',
        ];
    }

    public function content(): Content
    {
        return new Content(view: 'emails.program-evaluation-invite', with: $this->viewData());
    }
}
