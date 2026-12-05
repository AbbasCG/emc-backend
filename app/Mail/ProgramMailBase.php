<?php

namespace App\Mail;

use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The common body of the program messages. It carries ONLY plain strings and arrays (built by App\Services\ProgramMailBuilder in the
 * recipient's own timezone), so a queued message renders exactly what was decided when it was created, however long it waits.
 *
 * Two bodies: HTML (the shared EMC layout with the logo and the centre's name as text) and a plain-text alternative, so the message
 * still reads with images blocked. The calendar file(s) travel as attachments built at the same moment.
 */
abstract class ProgramMailBase extends Mailable
{
    use SerializesModels;

    /**
     * @param  array<string, mixed>   $program   the data built by ProgramMailBuilder (subject, intro, meetings, buttons ...)
     * @param  array<string, string>  $icsFiles  file name => ICS body
     */
    public function __construct(
        public array $program,
        public array $icsFiles = [],
        protected ?string $logoUrl = null,
    ) {}

    /** The blade view of the HTML body; the text body is `<view>-text`. */
    abstract protected function viewName(): string;

    public function envelope(): Envelope
    {
        return new Envelope(subject: (string) $this->program['subject']);
    }

    /** @return array<string, mixed> */
    public function viewData(): array
    {
        return [
            'd'            => $this->program,
            'logoUrl'      => $this->logoUrl ?: rtrim((string) config('app.frontend_url', config('app.url')), '/').'/brand/logos/logo_full_white.png',
            'supportEmail' => (string) config('mail.support_email', 'support@edumc.nl'),
            'supportName'  => (string) config('mail.support_name', 'EMC Support'),
        ];
    }

    public function content(): Content
    {
        return new Content(view: $this->viewName(), text: $this->viewName().'-text', with: $this->viewData());
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        $files = [];
        foreach ($this->icsFiles as $name => $body) {
            $files[] = Attachment::fromData(fn () => $body, $name)->withMime('text/calendar; charset=UTF-8; method=PUBLISH');
        }

        return $files;
    }

    /** The plain-text body (for tests and the preview command). */
    public function renderText(): string
    {
        return view($this->viewName().'-text', $this->viewData())->render();
    }
}
