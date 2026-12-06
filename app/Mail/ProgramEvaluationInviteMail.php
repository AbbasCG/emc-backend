<?php

namespace App\Mail;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The post-program evaluation invitation: the program, one short text and ONE button to the secure evaluation page. The link carries a
 * one-time-use token in the URL FRAGMENT (`/evaluate#t=…`), so it never reaches a server access log. No meeting link, no schedule.
 *
 * Round 6: the validity line is the PROGRAM's real end (`validUntil`, UTC, shown in Amsterdam time) or «بدون موعد انتهاء» when the
 * program's evaluation never expires. The link only works for the account it was sent to (sign-in required).
 */
class ProgramEvaluationInviteMail extends Mailable
{
    use SerializesModels;

    public function __construct(
        public readonly string $programTitle,
        public readonly string $kind,            // workshop | course
        public readonly string $evaluateUrl,
        public readonly ?DateTimeInterface $validUntil = null,   // null = no end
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

    /** «10/01/2027 13:30» in Amsterdam time (24h; the mail adds «بتوقيت هولندا»), or null when the evaluation has no end. */
    public static function validUntilText(?DateTimeInterface $at): ?string
    {
        return $at === null ? null : Carbon::instance($at)->setTimezone('Europe/Amsterdam')->format('d/m/Y H:i');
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
            'validUntilText' => self::validUntilText($this->validUntil),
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
