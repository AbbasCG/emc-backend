<?php

namespace App\Services\ProgramDetails;

use App\Enums\RegistrationStatus;
use App\Models\Course;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Support\ProgramAccess;
use App\Support\ProgramDashboardPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The programs manager's attendance overview (GET /api/admin/programs-attendance/overview). Read-only.
 *
 * One fixed set of grouped queries whatever the number of programs: candidates (courses + their non-cancelled meeting window), the
 * workshop classification (ProgramAccess::oneSessionCourseIds, bulk), registrations, attendance, not-joined, pending sheets and
 * evaluation invitations are each ONE whereIn + groupBy query over every filtered program (the totals need them all); the per-meeting
 * breakdown is two more queries over the courses of the current page only. Nothing is queried per program or per meeting.
 *
 * Meaning (r4 contract, decisions 1–3):
 *   - a program is listed when it has at least one non-cancelled meeting starting inside [from 00:00, to 23:59:59] of the local days of
 *     `tz` (PMD-1; Europe/Amsterdam when no tz is sent);
 *   - `registered` = active enrollments, people counted through the roster's effective-user mapping (ProgramAccess::effectiveUserIds);
 *   - `present` = registered effective users present / late in at least one non-cancelled meeting (never above `registered`);
 *   - `not_joined` (workshops only) = registered effective users with no present / late row;
 *   - `absences` = absent rows in non-cancelled course meetings; `sheets_pending` = course meetings that started, not cancelled, sheet
 *     not approved (= not confirmed);
 *   - evaluations: sent = sent_at set, answered = answered_at set.
 */
final class ProgramAttendanceOverviewService
{
    public const PER_PAGE = 20;

    public const TIMEZONE = 'Europe/Amsterdam';

    public const TYPES = ['workshop', 'course'];

    /**
     * `focus` narrows the program LIST over every match, before pagination (the same definitions the page used on the client):
     *   pending     = sheets_pending > 0
     *   not_joined  = a workshop with not_joined > 0
     *   absences    = a course with at least one absent row in a non-cancelled meeting (= a meeting with absent > 0)
     *   evaluations = evaluations.sent > 0
     *   upcoming    = (PMD-1) at least one non-cancelled meeting starting after now (the dashboard's «برامج قادمة» card)
     * The totals are computed from ALL programs matching from / to / program_type / instructor_id: never from the focus or the page.
     */
    public const FOCUSES = ['pending', 'not_joined', 'absences', 'evaluations', 'upcoming'];

    /**
     * @param  array{from?: ?string, to?: ?string, tz?: ?string, program_type?: ?string, instructor_id?: int|string|null, page?: int|string|null, focus?: ?string}  $filters
     */
    public function overview(array $filters): array
    {
        $page  = max(1, (int) ($filters['page'] ?? 1));
        $focus = isset($filters['focus']) && in_array($filters['focus'], self::FOCUSES, true) ? $filters['focus'] : null;

        $a = $this->aggregate($filters);
        [
            'from' => $from, 'to' => $to, 'program_type' => $type, 'instructor_id' => $instructorId, 'now' => $now,
            'candidates' => $candidates, 'workshops' => $workshops, 'registered' => $registered, 'attendance' => $attendance,
            'present' => $presentBy, 'not_joined' => $notJoined, 'pending' => $pending, 'evaluation' => $evaluation, 'upcoming' => $upcoming,
        ] = $a;
        $instructors = $this->instructors();

        // the focus narrows the LIST only (the totals below stay those of every match); pure PHP over the grouped results above
        $listed = $focus === null ? $candidates : $candidates->filter(function (Course $c) use ($focus, $workshops, $pending, $notJoined, $attendance, $evaluation, $upcoming) {
            $id = (int) $c->id;

            return match ($focus) {
                'pending'     => ! isset($workshops[$id]) && (int) ($pending[$id] ?? 0) > 0,
                'not_joined'  => isset($workshops[$id]) && (int) ($notJoined[$id] ?? 0) > 0,
                'absences'    => ! isset($workshops[$id]) && (int) ($attendance[$id]['absences'] ?? 0) > 0,
                'evaluations' => (int) ($evaluation[$id]['sent'] ?? 0) > 0,
                'upcoming'    => isset($upcoming[$id]),
            };
        });

        $total    = $listed->count();
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $pageRows = $listed->values()->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();

        $pageCourseIds = $pageRows->map(fn (Course $c) => (int) $c->id)->filter(fn ($id) => ! isset($workshops[$id]))->values()->all();
        $meetings      = $this->meetings($pageCourseIds, $registered, $now);

        $programs = $pageRows->map(function (Course $c) use ($workshops, $registered, $presentBy, $notJoined, $pending, $evaluation, $instructors, $meetings, $now) {
            $id         = (int) $c->id;
            $isWorkshop = isset($workshops[$id]);
            $reg        = (int) ($registered[$id]['registered'] ?? 0);
            $present    = (int) ($presentBy[$id] ?? 0);
            $sent       = (int) ($evaluation[$id]['sent'] ?? 0);
            $answered   = (int) ($evaluation[$id]['answered'] ?? 0);
            $lastEndsAt = $this->utc($c->last_ends_at);

            return [
                'course_id'       => $id,
                'title'           => $c->title,
                'kind'            => $isWorkshop ? 'workshop' : 'course',
                'instructor'      => $c->instructor_id !== null && isset($instructors[(int) $c->instructor_id])
                    ? ['id' => (int) $c->instructor_id, 'name' => $instructors[(int) $c->instructor_id]]
                    : null,
                'first_starts_at' => $this->iso($c->first_starts_at),
                'last_ends_at'    => $lastEndsAt?->toIso8601ZuluString(),
                'ended'           => $lastEndsAt !== null && $lastEndsAt->lessThanOrEqualTo($now),
                'registered'      => $reg,
                'present'         => $present,
                'attendance_rate' => $this->rate($present, $reg),
                'not_joined'      => $isWorkshop ? (int) ($notJoined[$id] ?? 0) : null,
                'meetings'        => $isWorkshop ? [] : ($meetings[$id] ?? []),
                'sheets_pending'  => $isWorkshop ? 0 : (int) ($pending[$id] ?? 0),
                'evaluations'     => ['sent' => $sent, 'answered' => $answered, 'response_rate' => $this->rate($answered, $sent)],
                'details_path'    => "/dashboard/admin/programs/{$id}",
            ];
        })->all();

        $echo = [
            'from'          => $from,
            'to'            => $to,
            'program_type'  => $type,
            'instructor_id' => $instructorId,
            'focus'         => $focus,
        ];
        // PMD-1: the viewer's timezone is echoed only when it was sent, so a request without it gets exactly the old payload
        if ($a['tz'] !== null) {
            $echo['tz'] = $a['tz'];
        }

        return [
            'filters'     => $echo,
            'instructors' => collect($instructors)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values()->all(),
            'totals'      => $a['totals'],
            'programs'   => $programs,
            'pagination' => ['page' => $page, 'per_page' => self::PER_PAGE, 'total' => $total, 'last_page' => $lastPage],
        ];
    }

    /**
     * THE code path behind the overview's totals, shared with the programs manager dashboard (PMD-1 §2: its quick cards must equal these
     * totals for the same filters): the programs matching from / to (local days in `tz`, Europe/Amsterdam without it) / program_type /
     * instructor_id and every grouped per-program figure the totals are summed from. A fixed number of grouped queries.
     *
     * `upcoming` = programs of the set with at least one non-cancelled meeting starting after `now` (id => true).
     *
     * @param  array{from?: ?string, to?: ?string, tz?: ?string, program_type?: ?string, instructor_id?: int|string|null}  $filters
     * @return array<string, mixed>
     */
    public function aggregate(array $filters, ?CarbonImmutable $now = null): array
    {
        $from         = $filters['from'] ?? null;
        $to           = $filters['to'] ?? null;
        $tz           = isset($filters['tz']) && $filters['tz'] !== '' ? (string) $filters['tz'] : null;
        $type         = $filters['program_type'] ?? null;
        $instructorId = isset($filters['instructor_id']) && $filters['instructor_id'] !== null ? (int) $filters['instructor_id'] : null;
        $now        ??= CarbonImmutable::now('UTC');

        $candidates = $this->candidates($from, $to, $tz, $instructorId);

        $ids       = $candidates->keys()->all();
        $workshops = array_flip(ProgramAccess::oneSessionCourseIds($ids, $candidates->all()));
        if ($type !== null) {
            $candidates = $candidates->filter(fn (Course $c) => isset($workshops[(int) $c->id]) === ($type === 'workshop'));
            $ids        = $candidates->keys()->all();
        }
        $courseIds   = array_values(array_filter($ids, fn ($id) => ! isset($workshops[$id])));
        $workshopIds = array_values(array_filter($ids, fn ($id) => isset($workshops[$id])));

        $registered = $this->registered($ids);
        $attendance = $this->attendance($ids);
        [$presentBy, $notJoined] = $this->presence($ids, $workshopIds, $registered, $attendance);
        $pending    = $this->pendingSheets($courseIds, $now);
        $evaluation = $this->evaluations($ids);

        $upcoming = [];
        foreach ($candidates as $id => $c) {
            $last = $this->utc($c->last_starts_at);
            if ($last !== null && $last->greaterThan($now)) {
                $upcoming[(int) $id] = true;
            }
        }

        $sum = fn (array $rows, string $key, ?array $only = null) => array_sum(array_map(
            fn ($row) => (int) ($row[$key] ?? 0),
            $only === null ? $rows : array_intersect_key($rows, array_flip($only)),
        ));

        $totRegistered = $sum($registered, 'registered');
        $totPresent    = array_sum($presentBy);
        $totSent       = $sum($evaluation, 'sent');
        $totAnswered   = $sum($evaluation, 'answered');

        return [
            'from'          => $from,
            'to'            => $to,
            'tz'            => $tz,
            'program_type'  => $type,
            'instructor_id' => $instructorId,
            'now'           => $now,
            'candidates'    => $candidates,
            'ids'           => $ids,
            'workshops'     => $workshops,
            'registered'    => $registered,
            'attendance'    => $attendance,
            'present'       => $presentBy,
            'not_joined'    => $notJoined,
            'pending'       => $pending,
            'evaluation'    => $evaluation,
            'upcoming'      => $upcoming,
            'totals'        => [
                'programs'             => count($ids),
                'registered'           => $totRegistered,
                'present'              => $totPresent,
                'attendance_rate'      => $this->rate($totPresent, $totRegistered),
                'workshops_not_joined' => array_sum(array_map('intval', $notJoined)),
                'absences'             => $sum($attendance, 'absences', $courseIds),
                'sheets_pending'       => array_sum(array_map('intval', $pending)),
                'evaluations_sent'     => $totSent,
                'evaluations_answered' => $totAnswered,
                'response_rate'        => $this->rate($totAnswered, $totSent),
            ],
        ];
    }

    /**
     * Registered / present / not-joined of a few given programs with exactly the overview's definitions (the dashboard's «الآن والقادم»
     * and per-program report). Three grouped queries whatever the number of ids.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $workshopIds
     * @return array{registered: array, attendance: array, present: array<int, int>, not_joined: array<int, int>}
     */
    public function programCounts(array $ids, array $workshopIds): array
    {
        $registered = $this->registered($ids);
        $attendance = $this->attendance($ids);
        [$present, $notJoined] = $this->presence($ids, $workshopIds, $registered, $attendance);

        return ['registered' => $registered, 'attendance' => $attendance, 'present' => $present, 'not_joined' => $notJoined];
    }

    /**
     * The programs in scope, keyed by id, newest first: every live course with at least one non-cancelled meeting (inside the period
     * when one is given), with the window of ALL its non-cancelled meetings. One query.
     *
     * @return Collection<int, Course>
     */
    private function candidates(?string $from, ?string $to, ?string $tz, ?int $instructorId): Collection
    {
        $window = DB::table('program_occurrences')
            ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->groupBy('course_id')
            ->selectRaw('course_id, MIN(starts_at) as first_starts_at, MAX(ends_at) as last_ends_at, MAX(starts_at) as last_starts_at');

        $query = Course::query()
            ->joinSub($window, 'pw', 'pw.course_id', '=', 'courses.id')
            ->select(['courses.id', 'courses.title', 'courses.slug', 'courses.status', 'courses.program_type', 'courses.session_format', 'courses.instructor_id', 'pw.first_starts_at', 'pw.last_ends_at', 'pw.last_starts_at']);

        if ($from !== null || $to !== null) {
            // local days of the viewer's timezone (PMD-1 §1; Europe/Amsterdam without one), compared as UTC instants
            $start = ProgramDashboardPeriod::start($from, $tz)?->format('Y-m-d H:i:s');
            $end   = ProgramDashboardPeriod::end($to, $tz)?->format('Y-m-d H:i:s');
            $query->whereExists(function ($q) use ($start, $end) {
                $q->selectRaw('1')->from('program_occurrences as po')
                    ->whereColumn('po.course_id', 'courses.id')
                    ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
                    ->when($start !== null, fn ($w) => $w->where('po.starts_at', '>=', $start))
                    ->when($end !== null, fn ($w) => $w->where('po.starts_at', '<=', $end));
            });
        }

        if ($instructorId !== null) {
            $query->where('courses.instructor_id', $instructorId);
        }

        return $query->orderByDesc('pw.first_starts_at')->orderByDesc('courses.id')->get()->keyBy(fn (Course $c) => (int) $c->id);
    }

    /**
     * Active enrollments per program, with the SAME effective-user mapping as the roster (ProgramAccess::effectiveUserIds: the
     * registration's user, else the one verified account with that e-mail): `registered` (people: distinct effective users + rows
     * that map to no account), `with_account` (distinct effective users) and `users` (effective user id => true). One registrations
     * query for every program, plus at most one users query for the e-mail-only rows; nothing per program.
     */
    public function registered(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = Registration::query()
            ->whereIn('course_id', $ids)
            ->whereIn('status', RegistrationStatus::activeEnrollment())
            ->get(['id', 'course_id', 'user_id', 'email']);
        $effective = ProgramAccess::effectiveUserIds($rows);

        $out = [];
        foreach ($rows as $r) {
            $courseId = (int) $r->course_id;
            $out[$courseId] ??= ['users' => [], 'guests' => 0];
            $userId = $effective[(int) $r->id] ?? null;
            if ($userId === null) {
                $out[$courseId]['guests']++;
            } else {
                $out[$courseId]['users'][$userId] = true;
            }
        }

        return array_map(fn (array $c) => [
            'registered'   => count($c['users']) + $c['guests'],
            'with_account' => count($c['users']),
            'users'        => $c['users'],
        ], $out);
    }

    /**
     * Per program: `attended` (user id => true: present / late in a non-cancelled meeting, whoever recorded it) and the absent rows.
     * Two grouped queries over every program.
     */
    private function attendance(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $out = [];
        DB::table('program_attendances as pa')
            ->join('program_occurrences as po', 'po.id', '=', 'pa.occurrence_id')
            ->whereIn('po.course_id', $ids)
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->whereIn('pa.status', ProgramAttendance::ATTENDED)
            ->distinct()
            ->get(['po.course_id', 'pa.user_id'])
            ->each(function ($r) use (&$out) {
                $out[(int) $r->course_id]['attended'][(int) $r->user_id] = true;
            });

        DB::table('program_attendances as pa')
            ->join('program_occurrences as po', 'po.id', '=', 'pa.occurrence_id')
            ->whereIn('po.course_id', $ids)
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->where('pa.status', ProgramAttendance::ABSENT)
            ->groupBy('po.course_id')
            ->selectRaw('po.course_id, COUNT(*) as c')
            ->get()
            ->each(function ($r) use (&$out) {
                $out[(int) $r->course_id]['absences'] = (int) $r->c;
            });

        return $out;
    }

    /**
     * `present` per program = registered effective users who attended (so the rate never passes 100: a row of someone no longer
     * enrolled does not count), and, for workshops, `not_joined` = registered effective users who did not. Pure PHP over the two
     * results above.
     *
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private function presence(array $ids, array $workshopIds, array $registered, array $attendance): array
    {
        $present   = [];
        $notJoined = [];
        $workshops = array_flip($workshopIds);
        foreach ($ids as $id) {
            $users    = $registered[$id]['users'] ?? [];
            $attended = $attendance[$id]['attended'] ?? [];
            $hits     = count(array_intersect_key($users, $attended));
            $present[$id] = $hits;
            if (isset($workshops[$id])) {
                $notJoined[$id] = count($users) - $hits;
            }
        }

        return [$present, $notJoined];
    }

    /** Courses: meetings that started, not cancelled, whose sheet is not approved (no sheet = not confirmed). */
    private function pendingSheets(array $courseIds, CarbonImmutable $now): array
    {
        if ($courseIds === []) {
            return [];
        }

        return DB::table('program_occurrences as po')
            ->leftJoin('program_attendance_sheets as s', 's.occurrence_id', '=', 'po.id')
            ->whereIn('po.course_id', $courseIds)
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->where('po.starts_at', '<=', $now->format('Y-m-d H:i:s'))
            ->where(fn ($q) => $q->whereNull('s.status')->orWhere('s.status', '!=', ProgramAttendanceSheet::APPROVED))
            ->groupBy('po.course_id')
            ->selectRaw('po.course_id, COUNT(*) as c')
            ->pluck('c', 'course_id')
            ->mapWithKeys(fn ($c, $id) => [(int) $id => (int) $c])
            ->all();
    }

    private function evaluations(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('program_evaluation_invitations')
            ->whereIn('course_id', $ids)
            ->groupBy('course_id')
            ->selectRaw('course_id, SUM(CASE WHEN sent_at IS NOT NULL THEN 1 ELSE 0 END) as sent, SUM(CASE WHEN answered_at IS NOT NULL THEN 1 ELSE 0 END) as answered')
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->course_id => ['sent' => (int) $r->sent, 'answered' => (int) $r->answered]])
            ->all();
    }

    /**
     * The non-cancelled meetings of the page's courses with their sheet state and counts. Two queries.
     *   present = present + late rows; absent = absent rows; unmarked = registered users with an account minus every marked row.
     *
     * @return array<int, list<array>>
     */
    private function meetings(array $courseIds, array $registered, CarbonImmutable $now): array
    {
        if ($courseIds === []) {
            return [];
        }

        $occurrences = DB::table('program_occurrences as po')
            ->leftJoin('program_attendance_sheets as s', 's.occurrence_id', '=', 'po.id')
            ->whereIn('po.course_id', $courseIds)
            ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->orderBy('po.course_id')->orderBy('po.starts_at')->orderBy('po.sequence')
            ->get(['po.id', 'po.course_id', 'po.sequence', 'po.title', 'po.starts_at', 'po.ends_at', 'po.status', 's.status as sheet_status']);

        $counts = DB::table('program_attendances')
            ->whereIn('occurrence_id', $occurrences->pluck('id')->all() ?: [0])
            ->groupBy('occurrence_id', 'status')
            ->selectRaw('occurrence_id, status, COUNT(*) as c')
            ->get()
            ->groupBy('occurrence_id');

        $out = [];
        foreach ($occurrences as $o) {
            $byStatus = ($counts[$o->id] ?? collect())->pluck('c', 'status')->map(fn ($c) => (int) $c);
            $present  = (int) ($byStatus[ProgramAttendance::PRESENT] ?? 0) + (int) ($byStatus[ProgramAttendance::LATE] ?? 0);
            $absent   = (int) ($byStatus[ProgramAttendance::ABSENT] ?? 0);
            $marked   = (int) $byStatus->sum();
            $starts   = $this->utc($o->starts_at);
            $approved = $o->sheet_status === ProgramAttendanceSheet::APPROVED;

            $out[(int) $o->course_id][] = [
                'occurrence_id' => (int) $o->id,
                'sequence'      => (int) $o->sequence,
                'title'         => $o->title,
                'starts_at'     => $starts?->toIso8601ZuluString(),
                'ends_at'       => $this->iso($o->ends_at),
                'status'        => $o->status,
                'sheet_status'  => $o->sheet_status ?? ProgramAttendanceSheet::DRAFT,
                'awaiting_save' => $starts !== null && $starts->lessThanOrEqualTo($now) && ! $approved,
                'present'       => $present,
                'absent'        => $absent,
                'unmarked'      => max(0, (int) ($registered[(int) $o->course_id]['with_account'] ?? 0) - $marked),
            ];
        }

        return $out;
    }

    /** Instructors of every program that has a non-cancelled meeting (the filter list), id => display name. One query. */
    public function instructors(): array
    {
        return DB::table('instructors as i')
            ->leftJoin('users as u', 'u.id', '=', 'i.user_id')
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('courses as c')
                    ->whereColumn('c.instructor_id', 'i.id')
                    ->whereNull('c.deleted_at')
                    ->whereExists(fn ($o) => $o->selectRaw('1')->from('program_occurrences as po')
                        ->whereColumn('po.course_id', 'c.id')
                        ->where('po.status', '!=', ProgramOccurrence::STATUS_CANCELLED));
            })
            ->orderBy('i.name')
            ->get(['i.id', 'i.name', 'u.name as user_name'])
            ->mapWithKeys(fn ($r) => [(int) $r->id => (string) ($r->name ?: $r->user_name)])
            ->all();
    }

    private function rate(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    private function utc(mixed $value): ?CarbonImmutable
    {
        return $value === null || $value === '' ? null : CarbonImmutable::parse((string) $value, 'UTC');
    }

    private function iso(mixed $value): ?string
    {
        return $this->utc($value)?->toIso8601ZuluString();
    }
}
