<?php

namespace App\Services;

use App\Mail\ProgramRegistrationConfirmedMail;
use App\Mail\ProgramScheduleConfirmedMail;
use App\Mail\ProgramScheduleUpdatedMail;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\ProgramOccurrence;
use App\Models\User;
use App\Support\CourseDisplay;
use App\Support\InstructorInvitationMailData;
use App\Support\ProgramLinks;
use App\Support\RecipientLocalTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

/**
 * Builds the three program messages (schedule confirmed, schedule updated, registration confirmed) as plain data: every string a
 * recipient reads is worked out HERE, in the recipient's own timezone, so the queued mailable carries only strings (no models) and
 * what is mailed is exactly what the preview command renders.
 *
 * Rules the wording follows
 *   - time: the recipient's saved timezone, otherwise the Netherlands time with «بتوقيت هولندا» said out loud; the Netherlands time
 *     is also shown beside a local one, and a date that differs from the Netherlands date is flagged;
 *   - the external meeting link is NEVER in a message, a file or a URL built here: «انضم» is the EMC page;
 *   - Latin digits, 24-hour time, Gregorian dates.
 */
class ProgramMailBuilder
{
    public const MANUAL_CALENDAR_NOTE = 'إن كنت أضفت الموعد يدويًا من قبل فلن يتحدّث تلقائيًا؛ افتح ملف التحديث الجديد لاستبداله.';

    public const FALLBACK_NOTE = 'لم تحدّد منطقتك الزمنية في حسابك، لذلك نعرض المواعيد بتوقيت هولندا. يمكنك ضبطها من إعدادات حسابك.';

    // ── what kind of program, how it is attended ─────────────────────────────

    /** 'workshop' (one session) or 'course' (several meetings). */
    public static function kind(Course $course): string
    {
        return CourseDisplay::isOneSession($course->program_type, $course->session_format) ? 'workshop' : 'course';
    }

    public static function kindLabel(string $kind): string
    {
        return $kind === 'workshop' ? 'ورشة' : 'دورة';
    }

    /** online | offline | hybrid. A program with no stated mode is attended through EMC (online). */
    public static function mode(Course $course): string
    {
        $type = strtolower(trim((string) $course->location_type));
        if (in_array($type, ['online', 'offline', 'hybrid'], true)) {
            return $type;
        }
        if ($course->is_online) {
            return 'online';
        }

        return trim((string) $course->location) !== '' ? 'offline' : 'online';
    }

    /** The venue, only for an in-person / hybrid program that has one. */
    public static function venue(Course $course): ?string
    {
        $location = trim((string) $course->location);

        // a web address is never a venue (it is how an online meeting link ends up in the «location» column)
        $location = (string) \App\Support\ProgramAccess::concealText($location, 'location');   // same rule as the screens: mail, .ics LOCATION and the Google link reach people outside the join window
        if ($location === '') {
            return null;
        }

        return $location !== '' && in_array(self::mode($course), ['offline', 'hybrid'], true) ? $location : null;
    }

    /** How the program is delivered, as the calendar event says it. */
    public static function deliveryLabel(string $mode): string
    {
        return match ($mode) {
            'offline' => 'حضوري',
            'hybrid'  => 'حضوري وعن بُعد عبر EMC',
            default   => 'عن بُعد عبر EMC',
        };
    }

    /**
     * «ورشة التسويق الرقمي» / «دورة إدارة المشاريع»: the kind, then the name. A title that already starts with the kind («ورشة
     * التقويم») is not prefixed twice.
     */
    public static function heading(Course $course): string
    {
        $title = trim((string) $course->title);
        $label = self::kindLabel(self::kind($course));

        return self::startsWithLabel($title, $label) ? $title : trim($label.' '.$title);
    }

    /** Whether a title already begins with the kind word («ورشة ...», «دورة»). */
    public static function startsWithLabel(string $title, string $label): bool
    {
        return $title === $label || str_starts_with($title, $label.' ');
    }

    /**
     * The name of a calendar file: readable, from the program's name.
     *   Arabic title  → «ورشة-التسويق-الرقمي.ics»; a meeting of a course adds «-اللقاء-3», the schedule / update files «-الجدول» / «-تحديث»
     *   Latin title   → «digital-marketing.ics»; «-session-3», «-schedule» / «-update»
     *   nothing left  → the old «emc-program-{id}…ics»
     *
     * @param  ''|'schedule'|'update'  $suffix
     */
    public static function calendarFileName(Course $course, ?ProgramOccurrence $occurrence = null, string $suffix = ''): string
    {
        $title  = (string) $course->title;
        $arabic = \App\Support\ProgramSlug::hasArabic($title);
        $name   = \App\Support\ProgramSlug::fromTitle($arabic ? self::heading($course) : $title);
        if ($name === '') {
            return self::legacyCalendarFileName($course, $occurrence, $suffix);
        }

        if ($occurrence !== null && self::kind($course) === 'course') {
            $name .= ($arabic ? '-اللقاء-' : '-session-').(int) $occurrence->sequence;
        }
        $name .= match ($suffix) {
            'schedule' => $arabic ? '-الجدول' : '-schedule',
            'update'   => $arabic ? '-تحديث' : '-update',
            default    => '',
        };

        return $name.'.ics';
    }

    /** The old ASCII name, kept as the download's plain fallback (a client that cannot read a UTF-8 file name). */
    public static function legacyCalendarFileName(Course $course, ?ProgramOccurrence $occurrence = null, string $suffix = ''): string
    {
        $name = 'emc-program-'.$course->id;
        if ($occurrence !== null) {
            $name .= '-'.(int) $occurrence->sequence;
        }
        if ($suffix === 'schedule' || $suffix === 'update') {
            $name .= '-'.$suffix;
        }

        return $name.'.ics';
    }

    /** The EMC page of a meeting (one-session program: the program page). Never the external meeting link. */
    public static function linkFor(Course $course, ProgramOccurrence $occurrence): string
    {
        return self::kind($course) === 'workshop' ? ProgramLinks::programUrl($course) : ProgramLinks::sessionUrl($course, $occurrence);
    }

    /** @var \WeakMap<Course, array{0: int|null, 1: ?string}>|null  the instructor's name per Course OBJECT: one lookup per fan-out, not per mail */
    private static ?\WeakMap $instructorNames = null;

    public static function instructorName(Course $course): ?string
    {
        // the preview command builds an UNSAVED program and names its instructor this way (no database row)
        $preview = $course->getAttribute('_preview_instructor');
        if (is_string($preview) && $preview !== '') {
            return $preview;
        }
        if (! $course->instructor_id) {
            return null;
        }

        self::$instructorNames ??= new \WeakMap();
        $cached = self::$instructorNames[$course] ?? null;
        if ($cached !== null && $cached[0] === (int) $course->instructor_id) {
            return $cached[1];
        }

        $instructor = Instructor::query()->with('user:id,name')->find($course->instructor_id);
        $name = trim((string) ($instructor?->name ?: $instructor?->user?->name));
        $name = $name !== '' ? $name : null;
        self::$instructorNames[$course] = [(int) $course->instructor_id, $name];

        return $name;
    }

    // ── subjects ─────────────────────────────────────────────────────────────

    public static function confirmedSubject(string $kind, string $title, string $cause): string
    {
        $label = self::kindLabel($kind);
        $when  = $kind === 'workshop' ? 'موعدها' : 'جدولها';

        return match ($cause) {
            ProgramLifecycle::CAUSE_FINANCE_APPROVAL => "تم اعتماد {$label} «{$title}» وتأكيد {$when}",
            ProgramLifecycle::CAUSE_PUBLISH          => "تم نشر {$label} «{$title}» وتأكيد {$when}",
            ProgramLifecycle::CAUSE_INSTRUCTOR       => "تم إسنادك إلى {$label} «{$title}»، وهذا {$when} المؤكد",
            default                                  => "تم تأكيد {$when} {$label} «{$title}»",
        };
    }

    public static function updatedSubject(string $kind, string $title): string
    {
        return ($kind === 'workshop' ? 'تحديث موعد ورشة «' : 'تحديث جدول دورة «').$title.'»';
    }

    public static function registrationSubject(string $kind, string $title): string
    {
        return 'تأكيد تسجيلك في '.self::kindLabel($kind).' «'.$title.'»';
    }

    // ── the three messages ───────────────────────────────────────────────────

    /**
     * «اعتُمد الجدول» for the instructor.
     *
     * @param  Collection<int, ProgramOccurrence>  $occurrences  the live (scheduled) meetings, chronological
     */
    public function confirmed(Course $course, Collection $occurrences, ?User $instructor, string $name, string $cause, bool $withLinks = true): ProgramScheduleConfirmedMail
    {
        $kind  = self::kind($course);
        $label = self::kindLabel($kind);
        $when  = $kind === 'workshop' ? 'موعدها' : 'جدولها';
        $title = (string) $course->title;

        $intro = match ($cause) {
            ProgramLifecycle::CAUSE_FINANCE_APPROVAL => "تم اعتماد {$label} «{$title}» وتأكيد ".($kind === 'workshop' ? 'موعدها' : 'جدولها').'.',
            ProgramLifecycle::CAUSE_PUBLISH          => "تم نشر {$label} «{$title}» وتأكيد ".($kind === 'workshop' ? 'موعدها' : 'جدولها').'.',
            ProgramLifecycle::CAUSE_INSTRUCTOR       => "تم إسنادك إلى {$label} «{$title}»، وهذا {$when} المؤكد.",
            default                                  => 'تم تأكيد '.($kind === 'workshop' ? 'موعد ' : 'جدول ').$label." «{$title}».",
        };

        $data = $this->base($course, $occurrences, $instructor, self::confirmedSubject($kind, $title, $cause), $intro, $name, $withLinks, true);
        $data['mail_kind'] = 'confirmed';
        $data['closing']   = 'نشكر لك تعاونك، ونتمنى لك لقاءً مثمرًا مع المشاركين.';

        return new ProgramScheduleConfirmedMail($data, $this->icsFiles($course, $occurrences, $kind === 'workshop' ? self::calendarFileName($course) : self::calendarFileName($course, null, 'schedule')));
    }

    /**
     * «تغيّر الموعد» for the instructor and for the registrants: what it was (the stored snapshot) and what it is now, each in the
     * recipient's own zone.
     *
     * @param  Collection<int, ProgramOccurrence>  $all          every meeting of the program, cancelled ones included
     * @param  array<int, array<string, mixed>>|null  $previous  the snapshot stored when the schedule was last confirmed
     */
    public function updated(Course $course, Collection $all, ?array $previous, ?User $user, string $name, bool $isInstructor, bool $withLinks = true): ProgramScheduleUpdatedMail
    {
        $kind   = self::kind($course);
        $label  = self::kindLabel($kind);
        $title  = (string) $course->title;
        $active = $all->where('status', ProgramOccurrence::STATUS_SCHEDULED)->values();

        $intro = 'تغيّر '.($kind === 'workshop' ? 'موعد ' : 'جدول ').$label." «{$title}» ".($isInstructor ? 'الذي تقدّمه.' : 'الذي سجّلت فيه.');

        $data = $this->base($course, $active, $user, self::updatedSubject($kind, $title), $intro, $name, $withLinks, $isInstructor);
        $data['mail_kind']   = 'updated';
        $data['changes']     = $this->changes($course, $all, $previous, $user, $kind, $withLinks);
        $data['manual_note'] = self::MANUAL_CALENDAR_NOTE;
        $data['closing']     = $isInstructor ? 'يرجى مراجعة الموعد الجديد، وللاستفسار تواصل مع فريق البرامج.' : 'نعتذر عن أي إزعاج، ونتطلع إلى مشاركتك.';

        return new ProgramScheduleUpdatedMail($data, $this->icsFiles($course, $all, self::calendarFileName($course, null, 'update')));
    }

    /**
     * The participant's «تم تأكيد تسجيلك». A guest registration (no account, so no saved zone) gets the Netherlands time.
     *
     * @param  Collection<int, ProgramOccurrence>  $occurrences  the live meetings, chronological
     */
    public function registration(Course $course, Collection $occurrences, ?User $user, string $name, bool $courseIcsLink, bool $withLinks = true): ProgramRegistrationConfirmedMail
    {
        $kind  = self::kind($course);
        $label = self::kindLabel($kind);
        $title = (string) $course->title;

        $intro = "تم تأكيد تسجيلك في {$label} «{$title}». نسعد بانضمامك، وهذه تفاصيل ".($kind === 'workshop' ? 'الموعد' : 'اللقاءات').'.';

        $data = $this->base($course, $occurrences, $user, self::registrationSubject($kind, $title), $intro, $name, $withLinks, false, $courseIcsLink);
        $data['mail_kind'] = 'registration';
        $data['closing']   = 'نتمنى لك تجربة تعلّم مفيدة.';

        return new ProgramRegistrationConfirmedMail($data, $this->icsFiles($course, $occurrences, self::calendarFileName($course)));
    }

    // ── shared data ──────────────────────────────────────────────────────────

    /**
     * @param  Collection<int, ProgramOccurrence>  $occurrences  the meetings shown as «الجدول» (live ones)
     * @return array<string, mixed>
     */
    private function base(Course $course, Collection $occurrences, ?User $user, string $subject, string $intro, string $name, bool $withLinks, bool $forInstructor, bool $courseIcsLink = true): array
    {
        $kind       = self::kind($course);
        $instructor = self::instructorName($course);
        $meetings   = $occurrences->map(fn (ProgramOccurrence $o) => $this->row($course, $o, $user, $instructor, $withLinks))->values()->all();

        [$coverUrl, $coverEmbed] = InstructorInvitationMailData::cover($course->course_image);

        $buttons = [
            'details_url'   => ProgramLinks::programUrl($course),
            'details_label' => $kind === 'workshop' ? 'فتح صفحة الورشة' : 'فتح صفحة الدورة',
            'google_url'    => null,
            'ics_url'       => null,
        ];
        if ($withLinks && $occurrences->isNotEmpty()) {
            if ($kind === 'workshop' || $occurrences->count() === 1) {
                $first = $occurrences->first();
                $buttons['google_url'] = app(CalendarService::class)->programGoogleLink($course, $first, $instructor);
                $buttons['ics_url']    = $this->signedOccurrenceIcs($course, $first);
            } elseif ($courseIcsLink) {
                $buttons['ics_url'] = $this->signedCourseIcs($course);
            }
        }

        return [
            'subject'         => $subject,
            'kind'            => $kind,
            'kind_label'      => self::kindLabel($kind),
            'title'           => (string) $course->title,
            'intro'           => $intro,
            'greeting'        => trim($name) !== '' ? 'أهلًا '.trim($name).'،' : 'أهلًا بك،',
            'cover_url'       => $coverUrl,
            'cover_embed'     => $coverEmbed,
            'instructor_name' => $forInstructor ? null : $instructor,
            'meetings'        => $meetings,
            'multi'           => $kind === 'course' && count($meetings) > 1,
            'attend'          => $this->attend($course, $occurrences->first(), $forInstructor),
            'buttons'         => $buttons,
            'fallback_note'   => collect($meetings)->contains(fn (array $m) => $m['is_fallback']) ? self::FALLBACK_NOTE : null,
            'closing'         => null,
            'manual_note'     => null,
            'changes'         => [],
            'preheader'       => $intro,
        ];
    }

    /**
     * How the program is attended. Online: the EMC page (the meeting itself opens from there). In person: the venue of the course record.
     *
     * @return array{mode: string, mode_label: string, lines: list<string>, url: ?string}
     */
    private function attend(Course $course, ?ProgramOccurrence $first, bool $forInstructor): array
    {
        $mode  = self::mode($course);
        $venue = self::venue($course);
        $url   = ProgramLinks::programUrl($course);
        $lines = [];

        if ($mode === 'online' || $mode === 'hybrid') {
            $lines[] = $forInstructor
                ? 'يدخل المشاركون من صفحة البرنامج في EMC عند اقتراب الموعد.'
                : 'انضم من صفحة البرنامج في EMC';
        }
        if ($mode === 'offline' || $mode === 'hybrid') {
            $lines[] = $venue !== null ? 'المكان: '.$venue : 'سيُعلن المكان قريبًا.';
        }

        return [
            'mode'       => $mode,
            'mode_label' => ['online' => 'عن بُعد', 'offline' => 'حضوري', 'hybrid' => 'هجين'][$mode],
            'lines'      => $lines,
            'url'        => $mode === 'offline' ? null : $url,
        ];
    }

    /**
     * One meeting as ONE recipient reads it.
     *
     * @return array<string, mixed>
     */
    private function row(Course $course, ProgramOccurrence $occurrence, ?User $user, ?string $instructor, bool $withLinks): array
    {
        $t = RecipientLocalTime::for($occurrence, $user);

        $title = trim((string) $occurrence->title);
        if (self::kind($course) === 'course' && $title === '') {
            $title = 'اللقاء '.$occurrence->sequence;
        }

        $row = [
            'sequence'      => (int) $occurrence->sequence,
            'title'         => self::kind($course) === 'course' ? $title : null,
            'status'        => (string) $occurrence->status,
            'is_fallback'   => (bool) $t['is_fallback'],
            'line'          => self::line($t),
            'zone_label'    => (string) $t['timezone_label'],
            'reference'     => null,
            'date_differs'  => false,
            'google_url'    => null,
            'url'           => self::linkFor($course, $occurrence),
        ];

        // a recipient who reads a zone other than the Netherlands also gets the Netherlands time the program is defined in
        if (! $t['is_fallback'] && $t['timezone'] !== $t['nl']['timezone']) {
            $row['reference']    = self::line($t['nl'], true);
            $row['date_differs'] = (bool) $t['start_date_differs_from_nl'];
        }

        if ($withLinks && ! $occurrence->isCancelled() && $occurrence->id) {
            $row['google_url'] = app(CalendarService::class)->programGoogleLink($course, $occurrence, $instructor);
        }

        return $row;
    }

    /**
     * «الخميس 17 ديسمبر 2026، من 18:00 إلى 20:00 — توقيت الرياض»
     *
     * @param  array<string, mixed>  $t  a RecipientLocalTime array (or its `nl` part)
     */
    public static function line(array $t, bool $netherlandsOnly = false): string
    {
        $end  = $t['end_label'].($t['ends_next_day'] ? ' (اليوم التالي)' : '');
        $zone = $netherlandsOnly ? RecipientLocalTime::FALLBACK_LABEL : (string) $t['timezone_label'];

        return $t['day_name_ar'].' '.$t['date_label'].'، من '.$t['start_label'].' إلى '.$end.' — '.($netherlandsOnly ? 'بتوقيت هولندا' : $zone);
    }

    /**
     * What changed between the snapshot of the last confirmed schedule and the schedule now, for this recipient.
     *
     * @param  Collection<int, ProgramOccurrence>  $all
     * @param  array<int, array<string, mixed>>|null  $previous
     * @return list<array{type: string, label: ?string, previous: ?array<string, mixed>, current: ?array<string, mixed>}>
     */
    private function changes(Course $course, Collection $all, ?array $previous, ?User $user, string $kind, bool $withLinks): array
    {
        $instructor = self::instructorName($course);
        $prevById   = collect($previous ?? [])->filter(fn ($p) => ($p['status'] ?? 'scheduled') === ProgramOccurrence::STATUS_SCHEDULED)->keyBy(fn ($p) => (int) ($p['occurrence_id'] ?? 0));
        $hadPrev    = $prevById->isNotEmpty();
        $out        = [];
        $seen       = [];

        foreach ($all as $o) {
            $seen[(int) $o->id] = true;
            $p = $prevById->get((int) $o->id);
            $label = $kind === 'course' ? (trim((string) $o->title) !== '' ? (string) $o->title : 'اللقاء '.$o->sequence) : null;

            if ($o->isCancelled()) {
                if ($p) {
                    $out[] = ['type' => 'cancelled', 'label' => $label, 'previous' => $this->snapshotRow($course, $p, $user), 'current' => null, 'sort' => (int) $o->starts_at->getTimestamp()];
                }
                continue;
            }

            if (! $p) {
                $out[] = ['type' => $hadPrev ? 'added' : 'changed', 'label' => $label, 'previous' => null, 'current' => $this->row($course, $o, $user, $instructor, $withLinks), 'sort' => (int) $o->starts_at->getTimestamp()];
                continue;
            }

            $same = $this->ts($p['starts_at'] ?? null) === $o->starts_at->getTimestamp() && $this->ts($p['ends_at'] ?? null) === $o->ends_at->getTimestamp();
            if (! $same) {
                $out[] = ['type' => 'changed', 'label' => $label, 'previous' => $this->snapshotRow($course, $p, $user), 'current' => $this->row($course, $o, $user, $instructor, $withLinks), 'sort' => (int) $o->starts_at->getTimestamp()];
            }
        }

        // a meeting that was in the confirmed schedule and no longer exists at all
        foreach ($prevById as $id => $p) {
            if (! isset($seen[$id])) {
                $label = $kind === 'course' ? (trim((string) ($p['title'] ?? '')) !== '' ? (string) $p['title'] : 'اللقاء '.($p['sequence'] ?? '')) : null;
                $out[] = ['type' => 'cancelled', 'label' => $label, 'previous' => $this->snapshotRow($course, $p, $user), 'current' => null, 'sort' => $this->ts($p['starts_at'] ?? null)];
            }
        }

        usort($out, fn (array $a, array $b) => $a['sort'] <=> $b['sort']);

        return array_map(function (array $c) {
            unset($c['sort']);

            return $c;
        }, $out);
    }

    /** A stored snapshot row, read in the recipient's zone. @return array<string, mixed> */
    private function snapshotRow(Course $course, array $snap, ?User $user): array
    {
        $o = new ProgramOccurrence();
        $o->forceFill([
            'id'                => $snap['occurrence_id'] ?? null,
            'sequence'          => $snap['sequence'] ?? 1,
            'title'             => $snap['title'] ?? null,
            'starts_at'         => $snap['starts_at'],
            'ends_at'           => $snap['ends_at'],
            'status'            => ProgramOccurrence::STATUS_SCHEDULED,
            'schedule_timezone' => 'Europe/Amsterdam',
        ]);

        return $this->row($course, $o, $user, null, false);
    }

    private function ts(mixed $value): int
    {
        return $value ? (int) \Carbon\CarbonImmutable::parse((string) $value, 'UTC')->getTimestamp() : 0;
    }

    // ── calendar files + signed links ────────────────────────────────────────

    /**
     * @param  iterable<ProgramOccurrence>  $occurrences
     * @return array<string, string>  file name => ICS body
     */
    private function icsFiles(Course $course, iterable $occurrences, string $name): array
    {
        $list = collect($occurrences);
        if ($list->isEmpty()) {
            return [];
        }

        return [$name => app(CalendarService::class)->programIcs($course, $list, self::instructorName($course))];
    }

    public function signedOccurrenceIcs(Course $course, ProgramOccurrence $occurrence): string
    {
        return URL::signedRoute('programs.occurrence.ics', ['course' => $course->id, 'occurrence' => $occurrence->id]);
    }

    public function signedCourseIcs(Course $course): string
    {
        return URL::signedRoute('programs.course.ics', ['course' => $course->id]);
    }
}
