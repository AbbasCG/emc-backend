<?php

namespace App\Services\ProgramDetails;

use App\Models\Course;
use App\Models\InstructorCourseInvitation;
use App\Models\LmsSession;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Services\ProgramEvaluationControlService;
use App\Services\ProgramEvaluationService;
use App\Services\ProgramJoinService;
use App\Support\ProgramAccess;
use App\Support\ProgramDashboardPeriod;
use App\Support\ProgramLinks;
use App\Support\ProgramPublication;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The programs manager dashboard (PMD-1, page /dashboard/programs-manager). Read-only; no e-mail / phone anywhere; every instant is
 * ISO-8601 UTC (`Z`), the frontend formats it in the viewer's zone.
 *
 *   summary()      GET /api/admin/programs-dashboard/summary
 *     kpis           = ProgramAttendanceOverviewService::aggregate() totals for the SAME filters (one shared code path), plus
 *                      upcoming_programs = programs of that set with a non-cancelled meeting starting after now (the overview's
 *                      `upcoming` focus);
 *     now_next       = type + instructor filters, never the period: the live meeting of a published program, and the next meeting;
 *     attention      = type + instructor filters, never the period: missing join link / instructor invitation / pending sheet /
 *                      evaluation mail whose delivery failed (never a deliberate withhold); at most ATTENTION_LIMIT items, `total` = all of them;
 *     last_finished  = the program of the filtered set (period included) whose last non-cancelled meeting ended most recently.
 *   performance()  GET /api/admin/programs-dashboard/programs/{course}/performance
 *     a course: per-meeting attendance over APPROVED sheets only, retention between consecutive approved meetings, unique attendees;
 *     a workshop: automatic presence, not joined, the suggestion funnel (ProgramSuggestionImpactService) and the registration sources.
 *
 * Every list is a fixed number of grouped queries (nothing per program or per meeting); the few per-item reads are bounded (≤ 2 items in
 * now_next, one program in last_finished / performance).
 */
final class ProgramsManagerDashboardService
{
    public const ATTENTION_LIMIT = 20;

    /** Rows read per step while looking for the first live / next meeting of the requested program type. */
    private const SCAN_CHUNK = 50;

    /** At most this many rows are read while looking for it; past that the answer is null (no unbounded scan). */
    private const SCAN_LIMIT = 1000;

    private const SEVERITY_RANK = ['high' => 0, 'medium' => 1];

    public function __construct(
        private readonly ProgramAttendanceOverviewService $overview,
        private readonly ProgramSuggestionImpactService $suggestions,
        private readonly ProgramEvaluationControlService $controls,
        private readonly ProgramJoinService $join,
    ) {
    }

    // ── endpoint A ───────────────────────────────────────────────────────────

    /**
     * @param  array{from?: ?string, to?: ?string, tz?: ?string, program_type?: ?string, instructor_id?: int|string|null}  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $tz  = ProgramDashboardPeriod::zone($filters['tz'] ?? null);

        // THE overview code path: same candidates, same grouped counts, same totals (never a copy of the formulas)
        $agg    = $this->overview->aggregate(array_merge($filters, ['tz' => $tz]), $now);
        $totals = $agg['totals'];
        $names  = $this->overview->instructors();

        return [
            'filters' => [
                'from'          => $agg['from'],
                'to'            => $agg['to'],
                'tz'            => $tz,
                'program_type'  => $agg['program_type'],
                'instructor_id' => $agg['instructor_id'],
            ],
            'range' => [
                'start_utc' => ProgramDashboardPeriod::start($agg['from'], $tz)?->toIso8601ZuluString(),
                'end_utc'   => ProgramDashboardPeriod::end($agg['to'], $tz)?->toIso8601ZuluString(),
            ],
            'now'  => $now->toIso8601ZuluString(),
            'kpis' => [
                'upcoming_programs' => [
                    'count'         => count($agg['upcoming']),
                    'definition_ar' => 'البرامج القادمة = برامج الفترة المطابقة للفلاتر التي لها لقاء واحد على الأقل (غير ملغى) لم يبدأ بعد.',
                ],
                'confirmed_registrations' => [
                    'count'         => (int) $totals['registered'],
                    'definition_ar' => 'التسجيلات المؤكَّدة = المسجّلون بتسجيل فعّال في البرامج المطابقة للفلاتر، كل شخص مرة واحدة في كل برنامج.',
                ],
                'attendance' => [
                    'present'       => (int) $totals['present'],
                    'registered'    => (int) $totals['registered'],
                    'rate'          => $totals['attendance_rate'],
                    'definition_ar' => 'نسبة الحضور = الحاضرون ÷ المسجّلون المؤكَّدون في البرامج المطابقة للفلاتر (الحاضر: مسجّل حضر أو تأخّر في لقاء واحد على الأقل).',
                ],
                'evaluation_response' => [
                    'answered'      => (int) $totals['evaluations_answered'],
                    'sent'          => (int) $totals['evaluations_sent'],
                    'rate'          => $totals['response_rate'],
                    'definition_ar' => 'نسبة الاستجابة للتقييم = الإجابات المستلمة ÷ دعوات التقييم المرسلة في البرامج المطابقة للفلاتر.',
                ],
            ],
            'now_next'      => $this->nowNext($agg['program_type'], $agg['instructor_id'], $now, $names),
            'attention'     => $this->attention($agg['program_type'], $agg['instructor_id'], $now),
            'last_finished' => $this->lastFinished($agg, $now, $names),
        ];
    }

    // ── endpoint B ───────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function performance(Course $course, ?string $tz = null, ?CarbonImmutable $now = null): array
    {
        $now      ??= CarbonImmutable::now('UTC');
        $id         = (int) $course->id;
        $isWorkshop = ProgramAccess::oneSessionCourseIds([$id], [$id => $course]) !== [];
        $counts     = $this->overview->programCounts([$id], $isWorkshop ? [$id] : []);
        $reg        = $counts['registered'][$id] ?? ['registered' => 0, 'with_account' => 0, 'users' => []];

        $courseBlock   = null;
        $workshopBlock = null;
        if ($isWorkshop) {
            $row = $this->suggestions->workshop($course);
            $workshopBlock = [
                'registered'   => (int) $reg['registered'],
                'present_auto' => $this->presentAuto($id, $reg['users']),
                'not_joined'   => (int) ($counts['not_joined'][$id] ?? 0),
                'suggestions'  => [
                    'seen'                      => (int) $row['viewers'],
                    'engaged'                   => (int) $row['engaged'],
                    'registered_via_suggestion' => (int) $row['registered_via_suggestion'],
                    'pending_via_suggestion'    => (int) $row['pending_via_suggestion'],
                    'joined_after'              => (int) $row['joined_after'],
                ],
                'sources' => $row['by_source'],
            ];
        } else {
            $courseBlock = ['registered' => (int) $reg['registered']] + $this->courseReport($id, $reg, $now);
        }

        return [
            'filters'     => ['tz' => ProgramDashboardPeriod::zone($tz)],
            'program'     => ['course_id' => $id, 'slug' => $course->slug, 'title' => $course->title, 'kind' => $isWorkshop ? 'workshop' : 'course'],
            'course'      => $courseBlock,
            'workshop'    => $workshopBlock,
            'definitions' => $this->definitions(),
        ];
    }

    // ── now / next ───────────────────────────────────────────────────────────

    /**
     * live = a non-cancelled meeting of a PUBLISHED program with starts_at ≤ now < ends_at (earliest start first); next = the
     * non-cancelled meeting with the smallest starts_at > now (any program not deleted / cancelled: its readiness says whether it is
     * published). Program type + instructor apply, the period does not.
     *
     * @param  array<int, string>  $names  instructor id => name
     * @return array{live: ?array, next: ?array}
     */
    private function nowNext(?string $type, ?int $instructorId, CarbonImmutable $now, array $names): array
    {
        $at   = $now->format('Y-m-d H:i:s');
        $base = fn () => $this->scoped(DB::table('program_occurrences as po'), 'po.course_id', $instructorId)
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->select(['po.id', 'po.course_id']);

        $liveId = $this->firstOfType(
            $base()->where('po.starts_at', '<=', $at)->where('po.ends_at', '>', $at)
                ->whereIn('po.course_id', fn (Builder $q) => $q->select('id')->from('courses')->whereNull('deleted_at')
                    ->whereIn(DB::raw('LOWER(TRIM(status))'), ProgramPublication::PUBLISHED_STATUSES))
                ->orderBy('po.starts_at')->orderBy('po.id'),
            $type,
        );
        $nextId = $this->firstOfType($base()->where('po.starts_at', '>', $at)->orderBy('po.starts_at')->orderBy('po.id'), $type);

        $ids = array_values(array_filter([$liveId, $nextId]));
        if ($ids === []) {
            return ['live' => null, 'next' => null];
        }

        $occurrences = ProgramOccurrence::query()->with('courseSession:id,meeting_link')->whereIn('id', $ids)->get()->keyBy('id');
        $courseIds   = $occurrences->pluck('course_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $courses     = Course::query()->whereIn('id', $courseIds)->get()->keyBy(fn (Course $c) => (int) $c->id);
        $workshops   = array_flip(ProgramAccess::oneSessionCourseIds($courseIds, $courses->all()));
        $registered  = $this->overview->registered($courseIds);
        $instructor  = $this->instructorStates($courses);

        $item = function (?int $occurrenceId) use ($occurrences, $courses, $workshops, $registered, $instructor, $names): ?array {
            $occurrence = $occurrenceId !== null ? $occurrences->get($occurrenceId) : null;
            $course     = $occurrence !== null ? $courses->get((int) $occurrence->course_id) : null;
            if ($occurrence === null || $course === null) {
                return null;
            }

            $id        = (int) $course->id;
            $count     = (int) ($registered[$id]['registered'] ?? 0);
            $published = ProgramPublication::isPublished((string) $course->status);
            $state     = $instructor[$id];
            $checks    = [
                ['key' => 'join_link', 'ok' => $this->join->meetingUrl($occurrence, $course) !== null],
                ['key' => 'instructor', 'ok' => $state['ok']],
                ['key' => 'published', 'ok' => $published],
                ['key' => 'registration', 'ok' => $count > 0],
            ];
            $labels = [
                'join_link'    => ['رابط الانضمام جاهز', 'لم يُضَف رابط الانضمام بعد'],
                'instructor'   => ['المدرّب محدّد', $this->instructorLabel($state['state'])],
                'published'    => ['البرنامج منشور', 'البرنامج غير منشور'],
                'registration' => ["مسجّلون مؤكَّدون: {$count}", 'لا يوجد مسجّلون مؤكَّدون بعد'],
            ];
            $checks = array_map(fn (array $c) => $c + ['label_ar' => $labels[$c['key']][$c['ok'] ? 0 : 1]], $checks);

            return [
                'course_id'  => $id,
                'slug'       => $course->slug,
                'title'      => $course->title,
                'kind'       => isset($workshops[$id]) ? 'workshop' : 'course',
                'instructor' => $this->instructorOf($course, $names),
                'occurrence' => [
                    'id'             => (int) $occurrence->id,
                    'code'           => (string) $occurrence->code,
                    'sequence'       => (int) $occurrence->sequence,
                    'title'          => $occurrence->title,
                    'starts_at'      => self::iso($occurrence->starts_at),
                    'ends_at'        => self::iso($occurrence->ends_at),
                    // the window the join path enforces (ProgramJoinService::joinability): opensAt() until the meeting ends
                    'join_opens_at'  => $occurrence->isCancelled() ? null : $this->join->opensAt($occurrence)->toIso8601ZuluString(),
                    'join_closes_at' => $occurrence->isCancelled() ? null : self::iso($occurrence->ends_at),
                    'status'         => (string) $occurrence->status,
                ],
                'registered'   => $count,
                'readiness'    => ['ready' => ! in_array(false, array_column($checks, 'ok'), true), 'checks' => $checks],
                // the public EMC page of the program (never the external meeting link); only a published program has one
                'share_url'    => $published ? ProgramLinks::programUrl($course) : null,
                'details_path' => "/dashboard/admin/programs/{$id}",
            ];
        };

        return ['live' => $item($liveId), 'next' => $item($nextId)];
    }

    /**
     * The first row of an ordered (id, course_id) query whose program is of the requested type. Without a type: the first row. With
     * one: read in chunks, each classified in bulk (ProgramAccess::oneSessionCourseIds), never per row.
     */
    private function firstOfType(Builder $query, ?string $type): ?int
    {
        if ($type === null) {
            $row = $query->first();

            return $row !== null ? (int) $row->id : null;
        }

        for ($offset = 0; $offset < self::SCAN_LIMIT; $offset += self::SCAN_CHUNK) {
            $rows = (clone $query)->offset($offset)->limit(self::SCAN_CHUNK)->get();
            if ($rows->isEmpty()) {
                return null;
            }
            $workshops = array_flip(ProgramAccess::oneSessionCourseIds($rows->pluck('course_id')->all()));
            foreach ($rows as $row) {
                if (isset($workshops[(int) $row->course_id]) === ($type === 'workshop')) {
                    return (int) $row->id;
                }
            }
            if ($rows->count() < self::SCAN_CHUNK) {
                return null;
            }
        }

        return null;
    }

    // ── attention ────────────────────────────────────────────────────────────

    /**
     * What needs a follow-up now, whatever the period (program type + instructor apply). Sorted: high first, then the nearest due_at.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function attention(?string $type, ?int $instructorId, CarbonImmutable $now): array
    {
        $at    = $now->format('Y-m-d H:i:s');
        $hours = max(1, (int) config('program_journey.dashboard_link_warning_hours', 72));

        // 1) meetings of published programs that start within the warning window (or are running) without an effective join link
        $soon = ProgramOccurrence::query()
            ->with('courseSession:id,meeting_link')
            ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->where('starts_at', '<=', $now->addHours($hours)->format('Y-m-d H:i:s'))
            ->where('ends_at', '>', $at)
            ->whereIn('course_id', fn (Builder $q) => $this->scoped($q->select('id')->from('courses as c'), 'c.id', $instructorId)
                ->whereIn(DB::raw('LOWER(TRIM(c.status))'), ProgramPublication::PUBLISHED_STATUSES))
            ->get(['id', 'course_id', 'code', 'sequence', 'title', 'starts_at', 'ends_at', 'status', 'course_session_id', 'lms_session_id']);
        $lmsUrls = $soon->pluck('lms_session_id')->filter()->isEmpty() ? collect()
            : LmsSession::query()->whereIn('id', $soon->pluck('lms_session_id')->filter()->unique()->values()->all())->pluck('meeting_url', 'id');

        // 2) programs with a meeting that has not ended: the start of the nearest one (instructor check below)
        $open = $this->scoped(DB::table('program_occurrences as po'), 'po.course_id', $instructorId)
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->where('po.ends_at', '>', $at)
            ->groupBy('po.course_id')
            ->selectRaw('po.course_id, MIN(po.starts_at) as next_starts_at')
            ->pluck('next_starts_at', 'course_id');

        // 3) ended, not cancelled COURSE meetings whose sheet is not approved (the overview's «pending sheet», limited to ended meetings),
        //    only those that ended within the lookback (config program_journey.dashboard_sheet_lookback_days): history backfilled by
        //    programs:backfill-occurrences must never flood the list. One-session workshops are excluded in SQL (their attendance is
        //    the automatic join presence, they have no sheet); the bulk classification below stays the final word for the legacy
        //    program_type = 'workshop' shape, which is a workshop only when it has a single meeting.
        $lookback = max(1, (int) config('program_journey.dashboard_sheet_lookback_days', 30));
        $sheets = $this->scoped(DB::table('program_occurrences as po'), 'po.course_id', $instructorId)
            ->join('courses as sc', 'sc.id', '=', 'po.course_id')
            ->leftJoin('program_attendance_sheets as s', 's.occurrence_id', '=', 'po.id')
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->where('po.ends_at', '<=', $at)
            ->where('po.ends_at', '>=', $now->subDays($lookback)->format('Y-m-d H:i:s'))
            ->whereRaw("LOWER(TRIM(COALESCE(sc.program_type, ''))) NOT IN ('one_session', 'workshop_one_session')")
            ->whereRaw("LOWER(TRIM(COALESCE(sc.session_format, ''))) NOT LIKE '%one_session%'")
            ->whereRaw("LOWER(TRIM(COALESCE(sc.session_format, ''))) <> 'workshop_single_session'")
            ->whereRaw("COALESCE(sc.session_format, '') NOT LIKE ?", ['%لقاء واحد%'])
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('workshops as w')->whereColumn('w.course_id', 'po.course_id'))
            ->where(fn ($q) => $q->whereNull('s.status')->orWhere('s.status', '!=', ProgramAttendanceSheet::APPROVED))
            ->get(['po.id', 'po.course_id', 'po.starts_at', 'po.ends_at']);

        // 4) evaluation invitations whose mail delivery failed (a deliberate withhold never counts, see evaluationFailures())
        $failures = $this->evaluationFailures($instructorId);

        $courseIds = collect([...$soon->pluck('course_id')->all(), ...$open->keys()->all(), ...$sheets->pluck('course_id')->all(), ...array_keys($failures)])
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($courseIds === []) {
            return ['items' => [], 'total' => 0];
        }
        $courses   = Course::query()->whereIn('id', $courseIds)->get(['id', 'title', 'slug', 'status', 'program_type', 'session_format', 'instructor_id', 'meeting_link'])
            ->keyBy(fn (Course $c) => (int) $c->id);
        $workshops = array_flip(ProgramAccess::oneSessionCourseIds($courses->keys()->all(), $courses->all()));
        // (an Eloquent collection's only() matches primary keys and re-indexes: filter keeps the id keys)
        $openIds = $open->keys()->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        $instructorStates = $this->instructorStates($courses->filter(fn (Course $c, int $id) => isset($openIds[$id])));

        $items = [];
        $add = function (string $kind, string $severity, int $courseId, ?int $occurrenceId, ?CarbonImmutable $occurrenceStart, CarbonImmutable $due, ?int $count, string $label, ?string $tab) use (&$items, $courses, $workshops, $type) {
            $course = $courses->get($courseId);
            $isWorkshop = isset($workshops[$courseId]);
            if ($course === null || ($type !== null && $isWorkshop !== ($type === 'workshop'))) {
                return;
            }
            $items[] = [
                'type'                 => $kind,
                'severity'             => $severity,
                'course_id'            => $courseId,
                'title'                => $course->title,
                'kind'                 => $isWorkshop ? 'workshop' : 'course',
                'occurrence_id'        => $occurrenceId,
                'occurrence_starts_at' => $occurrenceStart?->toIso8601ZuluString(),
                'due_at'               => $due->toIso8601ZuluString(),
                'count'                => $count,
                'label_ar'             => $label,
                'target'               => ['path' => "/dashboard/admin/programs/{$courseId}", 'tab' => $tab, 'occurrence_id' => $occurrenceId],
            ];
        };

        foreach ($soon as $o) {
            $course = $courses->get((int) $o->course_id);
            $link = ProgramJoinService::effectiveUrl($o->courseSession?->meeting_link, $o->lms_session_id !== null ? ($lmsUrls[$o->lms_session_id] ?? null) : null, $course?->meeting_link);
            if ($course === null || $link !== null) {
                continue;
            }
            $starts  = CarbonImmutable::instance($o->starts_at)->utc();
            $running = $starts->lessThanOrEqualTo($now);
            $add('missing_join_link', $starts->lessThan($now->addHours(24)) ? 'high' : 'medium', (int) $o->course_id, (int) $o->id, $starts, $starts, null,
                $running ? 'اللقاء يجري الآن ولم يُضَف له رابط انضمام' : 'لم يُضَف رابط الانضمام لهذا اللقاء بعد', null);
        }

        foreach ($open as $courseId => $nextStarts) {
            $state = $instructorStates[(int) $courseId] ?? null;
            if ($state === null || $state['ok']) {
                continue;
            }
            $due = self::utc($nextStarts);
            $add('instructor_invitation_pending', $due->lessThan($now->addHours(72)) ? 'high' : 'medium', (int) $courseId, null, null, $due, null,
                $this->instructorLabel($state['state']), null);
        }

        foreach ($sheets as $o) {
            if (isset($workshops[(int) $o->course_id])) {
                continue;   // a workshop has no sheet: its attendance is the automatic join presence
            }
            $ends = self::utc($o->ends_at);
            $add('sheet_pending', $ends->lessThan($now->subHours(48)) ? 'high' : 'medium', (int) $o->course_id, (int) $o->id, self::utc($o->starts_at), $ends, null,
                'انتهى اللقاء ولم يُعتمد كشف حضوره بعد', 'attendance');
        }

        foreach ($failures as $courseId => $f) {
            $add('evaluation_send_failed', 'high', (int) $courseId, null, null, $f['latest'], $f['count'],
                "تعذّر إرسال {$f['count']} من دعوات التقييم", 'evaluations');
        }

        usort($items, fn (array $a, array $b) => [self::SEVERITY_RANK[$a['severity']], abs(self::utc($a['due_at'])->diffInSeconds($now)), $a['course_id'], $a['occurrence_id'] ?? 0]
            <=> [self::SEVERITY_RANK[$b['severity']], abs(self::utc($b['due_at'])->diffInSeconds($now)), $b['course_id'], $b['occurrence_id'] ?? 0]);

        return ['items' => array_slice($items, 0, self::ATTENTION_LIMIT), 'total' => count($items)];
    }

    /**
     * Evaluation invitations (unanswered) whose mail REALLY failed to be delivered, per program. Only the delivery failure counts: the
     * invitation's ledger row (program_notifications, type program_evaluation_invite) whose notification_logs row has status `failed`
     * (the ProgramNotificationSender::refresh mapping), or, with no log, whose ledger row itself is `failed` (the dispatch threw);
     * time = notification_logs.failed_at, else the ledger row's updated_at.
     *
     * A WITHHELD mail is never a failure: program_evaluation_invitations.mail_withheld_reason (evaluation_paused / _cancelled /
     * _expired, not_eligible, program_unavailable, an EmailDeliveryPolicy opt-out source) is a deliberate decision, so those rows are not
     * counted, and an invitation withheld since an earlier failed send is not counted either (its latest outcome is the withhold).
     * count = distinct invitations (course, person); latest = the most recent failure. One query.
     *
     * @return array<int, array{count: int, latest: CarbonImmutable}>
     */
    private function evaluationFailures(?int $instructorId): array
    {
        $out = [];
        $note = function (int $courseId, string $person, mixed $at) use (&$out) {
            $at = $at !== null ? self::utc($at) : null;
            $out[$courseId]['people'][$person] = true;
            if ($at !== null && (! isset($out[$courseId]['latest']) || $at->greaterThan($out[$courseId]['latest']))) {
                $out[$courseId]['latest'] = $at;
            }
        };

        $this->scoped(DB::table('program_notifications as n'), 'n.course_id', $instructorId)
            ->leftJoin('notification_logs as l', 'l.id', '=', 'n.notification_log_id')
            ->where('n.type', ProgramEvaluationService::TYPE)
            ->where(fn ($q) => $q->where('l.status', 'failed')
                ->orWhere(fn ($w) => $w->whereNull('l.id')->where('n.status', ProgramNotification::FAILED)))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('program_evaluation_invitations as i')
                ->whereColumn('i.course_id', 'n.course_id')->whereColumn('i.user_id', 'n.recipient_user_id')
                ->whereNull('i.answered_at')->whereNull('i.mail_withheld_reason'))
            ->get(['n.id', 'n.course_id', 'n.recipient_user_id', 'l.failed_at', 'n.updated_at'])
            ->each(fn ($r) => $note((int) $r->course_id, 'u'.$r->recipient_user_id, $r->failed_at ?? $r->updated_at));

        return array_map(fn (array $c) => ['count' => count($c['people']), 'latest' => $c['latest'] ?? CarbonImmutable::now('UTC')], $out);
    }

    // ── last finished ────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $agg  ProgramAttendanceOverviewService::aggregate()
     * @param  array<int, string>  $names
     */
    private function lastFinished(array $agg, CarbonImmutable $now, array $names): ?array
    {
        /** @var Course|null $course */
        $course = null;
        $lastEnd = null;
        foreach ($agg['candidates'] as $c) {
            $end = $c->last_ends_at !== null ? self::utc($c->last_ends_at) : null;
            if ($end === null || $end->greaterThan($now)) {
                continue;
            }
            if ($lastEnd === null || $end->greaterThan($lastEnd) || ($end->equalTo($lastEnd) && (int) $c->id > (int) $course->id)) {
                [$course, $lastEnd] = [$c, $end];
            }
        }
        if ($course === null) {
            return null;
        }

        $id         = (int) $course->id;
        $isWorkshop = isset($agg['workshops'][$id]);
        $reg        = $agg['registered'][$id] ?? ['registered' => 0, 'with_account' => 0, 'users' => []];
        $sent       = (int) ($agg['evaluation'][$id]['sent'] ?? 0);
        $answered   = (int) ($agg['evaluation'][$id]['answered'] ?? 0);

        $control = $this->controls->find($id);
        $state   = $this->controls->effectiveState($control, $now);

        $courseBlock = null;
        if (! $isWorkshop) {
            $report = $this->courseReport($id, $reg, $now);
            $courseBlock = [
                'meetings'         => array_map(fn (array $m) => array_intersect_key($m, array_flip(['occurrence_id', 'sequence', 'title', 'starts_at', 'ends_at', 'confirmed', 'present', 'absent'])), $report['meetings']),
                'unique_attendees' => $report['unique_attendees'],
                'sheets_pending'   => $report['sheets_pending'],
                'partial'          => $report['partial'],
            ];
        }

        return [
            'course_id'       => $id,
            'slug'            => $course->slug,
            'title'           => $course->title,
            'kind'            => $isWorkshop ? 'workshop' : 'course',
            'instructor'      => $this->instructorOf($course, $names),
            'first_starts_at' => self::iso($course->first_starts_at),
            'last_ends_at'    => $lastEnd->toIso8601ZuluString(),
            'registered'      => (int) $reg['registered'],
            'workshop'        => $isWorkshop ? [
                'present_auto' => $this->presentAuto($id, $reg['users']),
                'not_joined'   => (int) ($agg['not_joined'][$id] ?? 0),
            ] : null,
            'course'          => $courseBlock,
            'evaluation'      => [
                'sent'           => $sent,
                'answered'       => $answered,
                'rate'           => $sent > 0 ? round($answered / $sent * 100, 1) : null,
                'state'          => $state,
                'state_label_ar' => ProgramEvaluationControlService::STATE_LABELS_AR[$state] ?? $state,
                'ends_at'        => ProgramEvaluationControlService::iso($this->controls->expiresOf($control)),
            ],
            'details_path'    => "/dashboard/admin/programs/{$id}",
        ];
    }

    // ── shared pieces ────────────────────────────────────────────────────────

    /**
     * A course's meetings (non-cancelled) with attendance from APPROVED sheets only, retention between consecutive approved meetings and
     * unique attendees. Two queries.
     *   ONE population: the program's active registered people (effective users); a row of someone no longer enrolled never counts;
     *   per meeting: present = registered people present / late, absent = registered people absent, unmarked = registered with an
     *                account minus registered people marked; all null while the sheet is not approved (confirmed = false);
     *   retention[n]: base = people present at the previous approved meeting, retained = of those, present at meeting n;
     *   unique_attendees = distinct REGISTERED people present / late in at least one approved meeting;
     *   attended_all_confirmed = registered people present / late in every approved meeting (0 when none is approved);
     *   sheets_pending = meetings that started and whose sheet is not approved (the overview's definition); partial = sheets_pending > 0.
     *
     * @param  array{registered: int, with_account: int, users: array<int, true>}  $reg
     * @return array<string, mixed>
     */
    private function courseReport(int $courseId, array $reg, CarbonImmutable $now): array
    {
        $occurrences = DB::table('program_occurrences as po')
            ->leftJoin('program_attendance_sheets as s', 's.occurrence_id', '=', 'po.id')
            ->where('po.course_id', $courseId)
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->orderBy('po.starts_at')->orderBy('po.sequence')
            ->get(['po.id', 'po.sequence', 'po.title', 'po.starts_at', 'po.ends_at', 's.status as sheet_status']);

        $rows = DB::table('program_attendances')
            ->whereIn('occurrence_id', $occurrences->pluck('id')->all() ?: [0])
            ->get(['occurrence_id', 'user_id', 'status'])
            ->groupBy('occurrence_id');

        $users      = $reg['users'] ?? [];
        $meetings   = [];
        $retention  = [];
        $unique     = [];
        $everyone   = null;
        $previous   = null;
        $confirmedN = 0;
        $pending    = 0;
        foreach ($occurrences as $o) {
            $starts    = self::utc($o->starts_at);
            $confirmed = $o->sheet_status === ProgramAttendanceSheet::APPROVED;
            if (! $confirmed && $starts->lessThanOrEqualTo($now)) {
                $pending++;
            }

            // ONE population everywhere (per meeting, retention, unique attendees): the program's active registered people; a row of
            // someone no longer enrolled is not counted
            $attended = [];
            $absentees = [];
            $marked   = [];
            foreach ($rows->get($o->id, collect()) as $r) {
                $userId = (int) $r->user_id;
                if (! isset($users[$userId])) {
                    continue;
                }
                $marked[$userId] = true;
                if (in_array($r->status, ProgramAttendance::ATTENDED, true)) {
                    $attended[$userId] = true;
                } elseif ($r->status === ProgramAttendance::ABSENT) {
                    $absentees[$userId] = true;
                }
            }

            $meetings[] = [
                'occurrence_id' => (int) $o->id,
                'sequence'      => (int) $o->sequence,
                'title'         => $o->title,
                'starts_at'     => $starts->toIso8601ZuluString(),
                'ends_at'       => self::iso($o->ends_at),
                'confirmed'     => $confirmed,
                'present'       => $confirmed ? count($attended) : null,
                'absent'        => $confirmed ? count($absentees) : null,
                'unmarked'      => $confirmed ? max(0, (int) ($reg['with_account'] ?? 0) - count($marked)) : null,
            ];

            if (! $confirmed) {
                continue;
            }
            $confirmedN++;
            $unique   += $attended;
            $everyone  = $everyone === null ? $attended : array_intersect_key($everyone, $attended);
            if ($previous !== null) {
                $base     = count($previous);
                $retained = count(array_intersect_key($previous, $attended));
                $retention[] = [
                    'occurrence_id' => (int) $o->id,
                    'sequence'      => (int) $o->sequence,
                    'base'          => $base,
                    'retained'      => $retained,
                    'rate'          => $base > 0 ? round($retained / $base * 100, 1) : null,
                ];
            }
            $previous = $attended;
        }

        return [
            'meetings'               => $meetings,
            'retention'              => $retention,
            'unique_attendees'       => count($unique),
            'attended_all_confirmed' => $everyone === null ? 0 : count($everyone),
            'confirmed_meetings'     => $confirmedN,
            'total_meetings'         => count($meetings),
            'sheets_pending'         => $pending,
            'partial'                => $pending > 0,
        ];
    }

    /** Registered people of a workshop recorded present by the automatic EMC join presence (source emc). One query. */
    private function presentAuto(int $courseId, array $users): int
    {
        if ($users === []) {
            return 0;
        }

        $joined = DB::table('program_attendances as pa')
            ->join('program_occurrences as po', 'po.id', '=', 'pa.occurrence_id')
            ->where('po.course_id', $courseId)
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->whereIn('pa.status', ProgramAttendance::ATTENDED)
            ->where('pa.source', ProgramAttendance::SOURCE_EMC)
            ->distinct()
            ->pluck('pa.user_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();

        return count(array_intersect_key($users, $joined));
    }

    /**
     * Per program: is the instructor ready? ok = an instructor is set AND no invitation of the course is still open (pending / needs
     * review). Otherwise `state` = the latest invitation's displayed state (pending / needs_review / expired / cancelled / completed) or
     * `none` (no instructor, never invited). One query for every program.
     *
     * @param  Collection<int, Course>  $courses
     * @return array<int, array{ok: bool, state: ?string}>
     */
    private function instructorStates(Collection $courses): array
    {
        if ($courses->isEmpty()) {
            return [];
        }

        $latest = InstructorCourseInvitation::query()
            ->whereIn('course_id', $courses->keys()->all())
            ->orderByDesc('id')
            ->get(['id', 'course_id', 'state', 'expires_at'])
            ->unique('course_id')
            ->keyBy(fn (InstructorCourseInvitation $i) => (int) $i->course_id);

        $out = [];
        foreach ($courses as $id => $course) {
            $inv  = $latest->get((int) $id);
            $open = $inv !== null && $inv->isOpen();
            $ok   = $course->instructor_id !== null && ! $open;
            $out[(int) $id] = ['ok' => $ok, 'state' => $ok ? null : ($inv !== null ? $inv->displayState() : 'none')];
        }

        return $out;
    }

    private function instructorLabel(?string $state): string
    {
        return match ($state) {
            'pending'      => 'دعوة المدرّب بانتظار القبول',
            'needs_review' => 'دعوة المدرّب بحاجة إلى مراجعة',
            'expired'      => 'انتهت صلاحية دعوة المدرّب دون قبول',
            'cancelled'    => 'أُلغيت دعوة المدرّب ولم يُحدَّد مدرّب',
            default        => 'لم يُحدَّد مدرّب للبرنامج',
        };
    }

    /** @param  array<int, string>  $names */
    private function instructorOf(Course $course, array $names): ?array
    {
        $id = $course->instructor_id !== null ? (int) $course->instructor_id : null;

        return $id !== null && isset($names[$id]) ? ['id' => $id, 'name' => $names[$id]] : null;
    }

    /**
     * Narrow a query to programs that are not deleted and not cancelled, of the given instructor when one is set.
     */
    private function scoped(Builder $query, string $courseColumn, ?int $instructorId): Builder
    {
        return $query->whereIn($courseColumn, fn (Builder $q) => $q->select('id')->from('courses')
            ->whereNull('deleted_at')
            ->whereRaw("LOWER(COALESCE(status, '')) <> 'cancelled'")
            ->when($instructorId !== null, fn (Builder $w) => $w->where('instructor_id', $instructorId)));
    }

    /** @return array<string, string> */
    private function definitions(): array
    {
        return [
            'registered'             => 'المسجّلون: التسجيلات الفعّالة (المؤكَّدة) في البرنامج، كل شخص مرة واحدة.',
            'present_per_meeting'    => 'الحاضرون في كل لقاء: من سُجّل حاضرًا أو متأخرًا في كشف ذلك اللقاء بعد اعتماده. يُحسب الشخص في كل لقاء حضره.',
            'unique_attendees'       => 'أشخاص فريدون في الدورة: المسجّلون الذين حضروا لقاءً معتمدًا واحدًا على الأقل، كل شخص مرة واحدة مهما تكرّر حضوره.',
            'attended_all_confirmed' => 'حضروا كل اللقاءات المعتمدة: المسجّلون الحاضرون في كل لقاء اعتُمد كشفه.',
            'retention'              => 'الاستمرار: من حضروا اللقاء المعتمد السابق، كم منهم حضر هذا اللقاء (اللقاءات المعتمدة فقط).',
            'unconfirmed'            => 'بانتظار حفظ الكشف: لقاء لم يُعتمد كشف حضوره بعد، فلا تُعرض أرقامه.',
            'partial'                => 'بيانات جزئية: بعض اللقاءات التي بدأت لم يُعتمد كشفها بعد، فالأرقام لا تشملها.',
            'present_auto'           => 'حاضر تلقائيًا: مسجّلون انضموا إلى الورشة عبر زر «انضمام» في المنصّة، فسُجّل حضورهم تلقائيًا.',
            'not_joined'             => 'لم ينضم: مسجّلون لم يُسجَّل لهم حضور في الورشة.',
            'seen'                   => 'شاهدوا: حسابات ظهرت لها بطاقة اقتراح الورشة في لوحتها.',
            'pending_via_suggestion' => 'بانتظار الدفع: تسجيلات عبر الاقتراح لم يكتمل دفعها بعد، ولا تدخل في «أكمل التسجيل».',
        ] + $this->suggestions->definitions();
    }

    private static function utc(mixed $value): CarbonImmutable
    {
        return $value instanceof \DateTimeInterface ? CarbonImmutable::instance($value)->utc() : CarbonImmutable::parse((string) $value, 'UTC');
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : self::utc($value)->toIso8601ZuluString();
    }
}
