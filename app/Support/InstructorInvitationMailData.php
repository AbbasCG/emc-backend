<?php

namespace App\Support;

use App\Models\Course;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * What the instructor-invitation message says about the program it invites to: its kind (workshop / course / program / track), the
 * cover, a short excerpt and the schedule rows of the «تفاصيل الورشة» card. Built in ONE place from the Course, for the real send AND for
 * the preview command, so what staff preview is exactly what is mailed.
 *
 * Only plain strings and arrays come out (the mailable is queued). The meeting link and the instructor's own details never appear here.
 */
class InstructorInvitationMailData
{
    public const EXCERPT_LENGTH = 220;

    /** kind => [label, «this …», card title, feminine?] */
    private const KINDS = [
        'workshop' => ['ورشة', 'هذه الورشة', 'تفاصيل الورشة', true],
        'course'   => ['دورة', 'هذه الدورة', 'تفاصيل الدورة', true],
        'program'  => ['برنامج', 'هذا البرنامج', 'تفاصيل البرنامج', false],
        'track'    => ['مسار', 'هذا المسار', 'تفاصيل المسار', false],
    ];

    /** @return array<string, mixed> */
    public static function fromCourse(Course $course): array
    {
        $kind = self::kindOf($course->program_type, $course->session_format);
        $oneSession = $kind === 'workshop';

        [$coverUrl, $coverEmbed] = self::cover($course->course_image);

        return self::build(
            title: (string) $course->title,
            kind: $kind,
            coverUrl: $coverUrl,
            coverEmbedPath: $coverEmbed,
            description: (string) ($course->description ?: $course->short_description),
            rows: self::scheduleRows($course, $oneSession),
        );
    }

    /**
     * @param  list<array{label: string, value: string}>  $rows
     * @return array<string, mixed>
     */
    public static function build(string $title, string $kind = 'course', ?string $coverUrl = null, ?string $coverEmbedPath = null, string $description = '', array $rows = []): array
    {
        $kind = isset(self::KINDS[$kind]) ? $kind : 'course';
        [$label, $this_, $detailsTitle, $feminine] = self::KINDS[$kind];

        $def = 'ال'.$label;           // الورشة
        $it  = $feminine ? 'ها' : 'ه';   // «موعدها» / «موعده»
        $has = static fn (string $key): bool => collect($rows)->contains(fn (array $r) => ($r['key'] ?? '') === $key);

        // the welcome: who invites, to what, and what is below (only what is really below)
        $intro = 'يسرّ فريق البرامج في مركز EMC دعوتك لتقديم '.$label.' «'.$title.'» ضمن برامج المركز التدريبية. نتطلع إلى مشاركتك خبرتك مع المشاركين.';
        if ($has('date')) {
            $intro .= ' تجد أدناه تفاصيل '.$def.' وموعد'.$it.' لمراجعت'.$it.' قبل إكمال الدعوة.';
        } elseif ($rows !== []) {
            $intro .= ' تجد أدناه تفاصيل '.$def.' لمراجعت'.$it.' قبل إكمال الدعوة.';
        } else {
            $intro .= ' لم يُحدَّد موعد '.$def.' بعد.';
        }

        // What REALLY happens when the invitation is completed (InstructorInvitationService::accept): in one transaction an active,
        // email-verified instructor account + profile are created and the person is assigned to this program; the program itself stays
        // a draft, publishing it is a separate action of an authorised admin. Nothing is promised beyond that.
        $completion = 'بعد إكمال الدعوة يُنشأ لك حساب مدرّب ويُعيَّن اسمك على '.$this_.' تلقائيًا، '
            .($feminine ? 'وتبقى ' : 'ويبقى ').$def.' في وضع المسودة إلى أن يعتمد المسؤولون في المركز نشر'.$it.'.';

        return [
            'kind'            => $kind,
            'kind_label'      => $label,
            'kind_def'        => $def,
            'kind_this'       => $this_,
            'kind_feminine'   => $feminine,
            'details_title'   => $detailsTitle,
            'title'           => $title,
            'cover_url'       => $coverUrl,
            'cover_embed'     => $coverEmbedPath,
            'excerpt'         => self::excerpt($description),
            'rows'            => $rows,
            'has_times'       => $has('time'),
            'intro'           => $intro,
            'completion_note' => $completion,
        ];
    }

    /** The kind from the stored classification: one-session → workshop; course; full_program → program; track; anything else → course. */
    public static function kindOf(?string $programType, ?string $sessionFormat): string
    {
        if (CourseDisplay::isOneSession($programType, $sessionFormat) || strtolower(trim((string) $programType)) === 'workshop') {
            return 'workshop';
        }

        return match (strtolower(trim((string) $programType))) {
            'full_program', 'program' => 'program',
            'track'                   => 'track',
            default                   => 'course',
        };
    }

    public static function subject(string $title, string $kindLabel = 'دورة'): string
    {
        return 'دعوة من مركز EMC لتقديم '.$kindLabel.' «'.$title.'»';
    }

    /** Plain text: tags and entities out, whitespace folded, cut at a word near the limit. */
    public static function excerpt(string $description): ?string
    {
        $text = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>'], ' ', $description)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) <= self::EXCERPT_LENGTH) {
            return $text;
        }

        $cut = mb_substr($text, 0, self::EXCERPT_LENGTH);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > (int) (self::EXCERPT_LENGTH * 0.6)) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " \t\n\r.,;:،؛-").'…';
    }

    /**
     * The cover as an absolute public URL (an already-absolute value as is; a stored path through the public storage URL, only when the
     * file really exists). When the app's own address is a local one nobody outside can reach, the file path is also returned so the real
     * send can embed the picture in the message instead.
     *
     * @return array{0: ?string, 1: ?string}  [url, local file to embed]
     */
    private static function cover(?string $stored): array
    {
        $stored = trim((string) $stored);
        if ($stored === '') {
            return [null, null];
        }
        if (preg_match('#^https?://#i', $stored) === 1) {
            return [$stored, null];
        }

        try {
            $disk = Storage::disk('public');
            if (! $disk->exists($stored)) {
                return [null, null];
            }
            $url = asset('storage/'.ltrim($stored, '/'));
            $path = $disk->path($stored);
        } catch (Throwable) {
            return [null, null];
        }

        return [$url, self::isLocalHost((string) parse_url($url, PHP_URL_HOST)) && is_file($path) ? $path : null];
    }

    private static function isLocalHost(string $host): bool
    {
        $host = strtolower($host);

        return $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.test') || str_ends_with($host, '.local');
    }

    // ── schedule ──────────────────────────────────────────────────────────────

    /** @return list<array{key: string, label: string, value: string}> */
    private static function scheduleRows(Course $course, bool $oneSession): array
    {
        $rows = [];
        $start = $course->start_date ? Carbon::parse($course->start_date)->format('Y-m-d') : null;
        $end = $course->end_date ? Carbon::parse($course->end_date)->format('Y-m-d') : null;
        $from = self::hm($course->start_time);
        $to = self::hm($course->end_time);
        $showTimes = $from !== null;

        if ($start !== null) {
            if ($oneSession || $end === null || $end === $start) {
                $rows[] = ['key' => 'date', 'label' => 'التاريخ', 'value' => self::longDate($start)];
            } else {
                $rows[] = ['key' => 'date', 'label' => 'التاريخ', 'value' => 'من '.self::longDate($start).' إلى '.self::longDate($end)];
            }
        }

        if ($showTimes) {
            $rows[] = ['key' => 'time', 'label' => 'الوقت', 'value' => $to !== null && $to > $from ? 'من '.$from.' إلى '.$to : 'يبدأ الساعة '.$from];

            if ($oneSession && $to !== null && $to > $from) {
                $minutes = ((int) substr($to, 0, 2) * 60 + (int) substr($to, 3, 2)) - ((int) substr($from, 0, 2) * 60 + (int) substr($from, 3, 2));
                $rows[] = ['key' => 'duration', 'label' => 'المدة', 'value' => self::humanDuration($minutes)];
            }
        }

        $mode = self::mode($course);
        if ($mode !== null) {
            $rows[] = ['key' => 'mode', 'label' => 'طريقة الحضور', 'value' => $mode];
            $location = trim((string) $course->location);
            if ($location !== '' && in_array($mode, ['حضوري', 'هجين'], true)) {
                $rows[] = ['key' => 'location', 'label' => 'المكان', 'value' => $location];
            }
        }

        if ($showTimes) {
            $rows[] = ['key' => 'timezone', 'label' => 'التوقيت', 'value' => self::timezoneLabel($start)];
        }

        return $rows;
    }

    private static function hm(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : substr($value, 0, 5);
    }

    private static function mode(Course $course): ?string
    {
        foreach ([$course->location_type, $course->session_format] as $candidate) {
            $v = strtolower(trim((string) $candidate));
            if ($v === 'online') {
                return 'عن بُعد';
            }
            if ($v === 'offline') {
                return 'حضوري';
            }
            if ($v === 'hybrid') {
                return 'هجين';
            }
        }

        return null;
    }

    /** «الخميس، 12 ديسمبر 2026» */
    public static function longDate(string $ymd): string
    {
        return Carbon::createFromFormat('Y-m-d', $ymd)->locale('ar')->translatedFormat('l، j F Y');
    }

    /** «توقيت أمستردام (CET)»: the abbreviation follows the date (CET in winter, CEST in summer). */
    private static function timezoneLabel(?string $ymd): string
    {
        $tz = (string) config('app.booking_timezone', 'Europe/Amsterdam');
        $abbr = Carbon::parse($ymd ?? 'now', $tz)->format('T');

        return ($tz === 'Europe/Amsterdam' ? 'توقيت أمستردام' : 'توقيت '.str_replace('_', ' ', (string) last(explode('/', $tz)))).' ('.$abbr.')';
    }

    /** 120 → «ساعتان», 90 → «ساعة ونصف», 45 → «45 دقيقة». */
    public static function humanDuration(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        $hours = match (true) {
            $h === 1           => 'ساعة واحدة',
            $h === 2           => 'ساعتان',
            $h >= 3 && $h <= 10 => $h.' ساعات',
            default            => $h.' ساعة',
        };
        $mins = match (true) {
            $m === 1            => 'دقيقة واحدة',
            $m === 2            => 'دقيقتان',
            $m >= 3 && $m <= 10 => $m.' دقائق',
            default             => $m.' دقيقة',
        };

        if ($h === 0) {
            return $mins;
        }
        if ($m === 0) {
            return $hours;
        }
        if ($m === 30) {
            return ($h === 1 ? 'ساعة' : $hours).' ونصف';
        }

        return $hours.' و'.$mins;
    }
}
