<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\Course;
use App\Models\ProgramOccurrence;

/**
 * Calendar event management and ICS generation.
 *
 * Supports:
 * - Creating CalendarEvent records from polymorphic sources.
 * - Generating RFC 5545-compliant ICS strings for download.
 * - Future Google / Outlook sync hooks (stubbed).
 */
class CalendarService
{
    /**
     * Create a calendar event from any Eloquent model (session, meeting, task, etc.).
     */
    public function createFromModel(
        \Illuminate\Database\Eloquent\Model $model,
        string $title,
        \DateTimeInterface $startAt,
        ?\DateTimeInterface $endAt = null,
        ?int $userId = null,
        array $extra = [],
    ): CalendarEvent {
        return CalendarEvent::create([
            'user_id'          => $userId,
            'eventable_type'   => get_class($model),
            'eventable_id'     => $model->getKey(),
            'title'            => $title,
            'description'      => $extra['description'] ?? null,
            'start_at'         => $startAt,
            'end_at'           => $endAt,
            'location'         => $extra['location'] ?? null,
            'meeting_url'      => $extra['meeting_url'] ?? null,
            'external_provider' => null,
            'sync_status'      => 'pending',
        ]);
    }

    /**
     * Generate an RFC 5545-compliant ICS string for a CalendarEvent.
     */
    public function toIcs(CalendarEvent $event): string
    {
        $now = $this->formatIcsDate(now());

        $lines = array_merge(
            $this->vcalendarHeader(),
            $this->eventLines($event, $now),
            ['END:VCALENDAR'],
        );

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Generate a single RFC 5545-compliant ICS string containing all given events.
     * Used by GET /api/calendar/export.ics for bulk calendar download.
     *
     * @param  iterable<CalendarEvent>  $events
     */
    public function toBulkIcs(iterable $events): string
    {
        $now   = $this->formatIcsDate(now());
        $lines = $this->vcalendarHeader();

        foreach ($events as $event) {
            array_push($lines, ...$this->eventLines($event, $now));
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Stub: sync event to Google Calendar.
     * Activate by configuring GOOGLE_CALENDAR_* env vars.
     */
    public function syncToGoogle(CalendarEvent $event): void
    {
        // TODO: integrate google/apiclient when GOOGLE_CALENDAR_CREDENTIALS is set.
        $event->update(['sync_status' => 'pending', 'external_provider' => 'google']);
    }

    // ── Program journey (workshops + courses) ───────────────────────────────

    /** The calendar identity of a program meeting. NEVER changes (not when the meeting moves, not when it is cancelled). */
    public static function programUid(ProgramOccurrence $occurrence): string
    {
        return 'emc-program-'.$occurrence->id.'@emc.sa';
    }

    /**
     * One RFC 5545 calendar for the given meetings of a program (one meeting, or every meeting of a course).
     *
     * - UID is stable (`emc-program-{occurrence.id}@emc.sa`) and SEQUENCE is the meeting's revision, so a moved or cancelled meeting
     *   REPLACES the one a calendar already holds instead of being added twice (a calendar ignores a same-SEQUENCE change).
     * - Times are UTC instants. A cancelled meeting is STATUS:CANCELLED.
     * - URL is the program's page in EMC. The external meeting link never appears in the file; LOCATION is only the venue of an
     *   in-person / hybrid program.
     *
     * @param  iterable<ProgramOccurrence>  $occurrences
     */
    public function programIcs(Course $course, iterable $occurrences, ?string $instructorName = null): string
    {
        $now     = $this->formatIcsDate(now());
        $lines   = $this->vcalendarHeader();
        $lines[] = 'X-WR-CALNAME:'.$this->escapeText((string) $course->title);

        foreach ($occurrences as $occurrence) {
            array_push($lines, ...$this->programEventLines($course, $occurrence, $now, $instructorName));
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(fn (string $l) => $this->foldLine($l), $lines))."\r\n";
    }

    /** «Add to Google Calendar»: a prefilled event (no meeting link; the EMC page is in the details). */
    public function programGoogleLink(Course $course, ProgramOccurrence $occurrence, ?string $instructorName = null): string
    {
        $query = [
            'action'  => 'TEMPLATE',
            'text'    => $this->programSummary($course, $occurrence),
            'dates'   => $this->formatIcsDate($occurrence->starts_at).'/'.$this->formatIcsDate($occurrence->ends_at),
            'details' => $this->googleDetails($course, $occurrence, $instructorName),
        ];
        $venue = ProgramMailBuilder::venue($course);
        if ($venue !== null) {
            $query['location'] = $venue;
        }

        return 'https://calendar.google.com/calendar/render?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return list<string> */
    private function programEventLines(Course $course, ProgramOccurrence $occurrence, string $now, ?string $instructorName): array
    {
        $cancelled = $occurrence->isCancelled();
        $lines = [
            'BEGIN:VEVENT',
            'UID:'.self::programUid($occurrence),
            'DTSTAMP:'.$now,
            'SEQUENCE:'.(int) $occurrence->revision,
            'DTSTART:'.$this->formatIcsDate($occurrence->starts_at),
            'DTEND:'.$this->formatIcsDate($occurrence->ends_at),
            'SUMMARY:'.$this->escapeText(($cancelled ? 'ملغى: ' : '').$this->programSummary($course, $occurrence)),
            'DESCRIPTION:'.$this->escapeText($this->programDescription($course, $occurrence, $instructorName)),
            'URL:'.ProgramMailBuilder::linkFor($course, $occurrence),
            'STATUS:'.($cancelled ? 'CANCELLED' : 'CONFIRMED'),
            'TRANSP:'.($cancelled ? 'TRANSPARENT' : 'OPAQUE'),
        ];
        $venue = ProgramMailBuilder::venue($course);
        if ($venue !== null) {
            $lines[] = 'LOCATION:'.$this->escapeText($venue);
        }
        $lines[] = 'END:VEVENT';

        return $lines;
    }

    /** The event title (SUMMARY / Google `text`): «ورشة · {title}», «دورة · {title} — {meeting}». Not direction-wrapped. */
    public function programSummary(Course $course, ProgramOccurrence $occurrence): string
    {
        $title = trim((string) $course->title);
        $kind  = ProgramMailBuilder::kind($course);
        $label = ProgramMailBuilder::kindLabel($kind);
        $named = ProgramMailBuilder::startsWithLabel($title, $label) ? $title : $label.' · '.$title;

        return $kind === 'workshop' ? $named : $named.' — '.$this->meetingName($occurrence);
    }

    /** The ICS DESCRIPTION, as plain text with real line breaks (escaped by the caller). */
    public function programDescription(Course $course, ProgramOccurrence $occurrence, ?string $instructorName = null): string
    {
        return $this->renderDescription($this->programDescriptionLines($course, $occurrence, $instructorName), false);
    }

    /**
     * The Google Calendar `details`: the same lines as the .ics, with the first line an HTML link to the EMC page (Google renders it;
     * checked live) and the plain URL still on the last line, so it works where the HTML is stripped. The ONE place to change the
     * Google format.
     */
    public function googleDetails(Course $course, ProgramOccurrence $occurrence, ?string $instructorName = null): string
    {
        return $this->renderDescription($this->programDescriptionLines($course, $occurrence, $instructorName), true);
    }

    /**
     * The description, line by line (empty values already left out):
     *   ورشة التسويق الرقمي / اللقاء — … / المدرّب — … / طريقة التقديم — … / المكان — … / (blank) / what to do / the EMC URL
     *
     * @return array{heading: string, details: list<string>, action: string, url: string}
     */
    private function programDescriptionLines(Course $course, ProgramOccurrence $occurrence, ?string $instructorName): array
    {
        $kind    = ProgramMailBuilder::kind($course);
        $mode    = ProgramMailBuilder::mode($course);
        $venue   = ProgramMailBuilder::venue($course);
        $details = [];

        if ($kind === 'course') {
            $details[] = 'اللقاء — '.$this->meetingName($occurrence);
        }
        if ($instructorName !== null && trim($instructorName) !== '') {
            $details[] = 'المدرّب — '.trim($instructorName);
        }
        $details[] = 'طريقة التقديم — '.ProgramMailBuilder::deliveryLabel($mode);
        if ($venue !== null) {
            $details[] = 'المكان — '.$venue;
        }

        $page   = $kind === 'workshop' ? 'صفحة الورشة' : 'صفحة اللقاء';
        $action = $mode === 'offline'
            ? 'افتح '.$page.' في EMC لتفاصيل الحضور.'
            : 'افتح '.$page.' في EMC، ثم اضغط «انضم الآن» عند إتاحة الدخول.';

        return [
            'heading' => ProgramMailBuilder::heading($course),
            'details' => $details,
            'action'  => $action,
            'url'     => ProgramMailBuilder::linkFor($course, $occurrence),
        ];
    }

    /** RLE … PDF around one line: lays an Arabic line out right to left inside a left-to-right box. */
    public const RTL_OPEN = "\u{202B}";

    public const RTL_CLOSE = "\u{202C}";

    /**
     * Join the lines. Every Arabic text line is wrapped in RLE (U+202B) … PDF (U+202C): Google's description box is left to right and
     * scrambles a line that mixes Arabic and Latin (checked live); the wrap makes each line read right to left. The same text goes in
     * the .ics. The bare URL line and the blank line are never wrapped.
     *
     * `$html` (Google): Google renders the details as HTML, so EVERY value is HTML-escaped (title, meeting title, instructor, venue,
     * instruction, URL: all of them can carry text an admin typed) and only the heading becomes a link, built here from the escaped
     * URL and name. Plain (.ics): the text as is; the caller applies the RFC 5545 escaping.
     *
     * @param  array{heading: string, details: list<string>, action: string, url: string}  $parts
     */
    private function renderDescription(array $parts, bool $html): string
    {
        $esc = $html ? fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8') : fn (string $s) => $s;
        $rtl = fn (string $line) => self::RTL_OPEN.$line.self::RTL_CLOSE;

        $lines = [$rtl($html ? '<a href="'.$esc($parts['url']).'">'.$esc($parts['heading']).'</a>' : $parts['heading'])];
        foreach ($parts['details'] as $line) {
            $lines[] = $rtl($esc($line));
        }
        $lines[] = '';
        $lines[] = $rtl($esc($parts['action']));
        $lines[] = $esc($parts['url']);

        return implode("\n", $lines);
    }

    /** The meeting's own title, else «اللقاء {n}». */
    private function meetingName(ProgramOccurrence $occurrence): string
    {
        return trim((string) $occurrence->title) !== '' ? trim((string) $occurrence->title) : 'اللقاء '.$occurrence->sequence;
    }

    /** RFC 5545 TEXT escaping (backslash first, then semicolon, comma and line breaks). */
    private function escapeText(string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'], $text);
    }

    /** Fold a content line at 75 octets (never inside a UTF-8 character): continuation lines start with one space. */
    private function foldLine(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $out     = '';
        $current = '';
        $limit   = 75;
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $out    .= $current."\r\n ";
                $current = '';
                $limit   = 74;   // the leading space counts
            }
            $current .= $char;
        }

        return $out.$current;
    }

    // -----------------------------------------------------------------------

    private function vcalendarHeader(): array
    {
        return [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//EMC Platform//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        ];
    }

    private function eventLines(CalendarEvent $event, string $now): array
    {
        $uid   = 'emc-event-' . $event->id . '@emc.sa';
        $start = $this->formatIcsDate($event->start_at);
        $end   = $event->end_at
            ? $this->formatIcsDate($event->end_at)
            : $this->formatIcsDate($event->start_at->copy()->addHour());

        $lines = [
            'BEGIN:VEVENT',
            "UID:{$uid}",
            "DTSTAMP:{$now}",
            "DTSTART:{$start}",
            "DTEND:{$end}",
            'SUMMARY:' . $this->escapeIcs($event->title),
        ];

        if ($event->description) {
            $lines[] = 'DESCRIPTION:' . $this->escapeIcs($event->description);
        }
        if ($event->location) {
            $lines[] = 'LOCATION:' . $this->escapeIcs($event->location);
        }
        if ($event->meeting_url) {
            $lines[] = 'URL:' . $event->meeting_url;
        }

        $lines[] = 'END:VEVENT';

        return $lines;
    }

    private function formatIcsDate(\DateTimeInterface $dt): string
    {
        return (new \DateTime('@' . $dt->getTimestamp()))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Ymd\THis\Z');
    }

    private function escapeIcs(string $text): string
    {
        return str_replace(["\n", "\r", ',', ';', '\\'], ['\\n', '', '\\,', '\\;', '\\\\'], $text);
    }
}
