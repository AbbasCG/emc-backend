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
            'details' => $this->programDescription($course, $occurrence, $instructorName, false),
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
            'DESCRIPTION:'.$this->programDescription($course, $occurrence, $instructorName, true),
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

    private function programSummary(Course $course, ProgramOccurrence $occurrence): string
    {
        $title = (string) $course->title;
        if (ProgramMailBuilder::kind($course) === 'workshop') {
            return $title;
        }

        return $title.' — '.(trim((string) $occurrence->title) !== '' ? $occurrence->title : 'اللقاء '.$occurrence->sequence);
    }

    /** The DESCRIPTION value. `$escaped` = ready for an ICS line (escaped line breaks), otherwise plain text with real newlines. */
    private function programDescription(Course $course, ProgramOccurrence $occurrence, ?string $instructorName, bool $escaped): string
    {
        $parts = ['البرنامج: '.$course->title];
        if ($instructorName !== null && trim($instructorName) !== '') {
            $parts[] = 'المدرّب: '.$instructorName;
        }
        $parts[] = 'صفحة البرنامج في EMC: '.ProgramMailBuilder::linkFor($course, $occurrence);

        $text = implode("\n", $parts);

        return $escaped ? $this->escapeText($text) : $text;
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
