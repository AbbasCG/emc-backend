<?php

namespace App\Services\ProgramDetails;

use App\Enums\RegistrationStatus;
use App\Models\Course;
use App\Models\ProgramAttendance;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Support\ProgramAccess;
use App\Support\ProgramDashboardPeriod;
use App\Support\RegistrationSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «أثر اقتراحات الورش» (GET /api/admin/programs-suggestions/overview). Read-only, aggregates only (no per-user list).
 *
 * Listed: one-session workshops with at least one suggestion view, one suggestion click (round 8) or one ATTESTED dashboard_suggestion
 * registration (active or pending), optionally narrowed to a workshop whose meeting starts inside [from 00:00, to 23:59:59] of the local
 * days of `tz` (PMD-1; Europe/Amsterdam without it) and to the instructor `instructor_id` (PMD-1).
 *
 * Round 8, defence in depth: a registration counts as «اقتراح اللوحة» (registered / pending / joined_after / by_source.dashboard_suggestion)
 * only when its source is dashboard_suggestion AND the same account has a recorded click on that workshop's suggestion card
 * (program_suggestion_views.engaged_at). A legacy self-claimed row without one is counted as `unknown` in by_source and nowhere else.
 * Every count is of PEOPLE, unique per workshop (a registration is mapped to its account, else the verified account with its e-mail,
 * ProgramAccess::effectiveUserIds; a row mapping to none counts as one person):
 *   viewers                    users with a recorded view (times > 0; a row created by a click alone is not a view)
 *   engaged                    round 8: users with a recorded click on the suggestion card (engaged_at)
 *   registered_via_suggestion  people whose ACTIVE registration has source dashboard_suggestion
 *   pending_via_suggestion     people whose pending (awaiting payment) registration has source dashboard_suggestion
 *   joined_after               of registered_via_suggestion: users with an accepted join on the workshop (a join-attempt row, or a
 *                              present row recorded by the join, source emc)
 *   by_source                  active registrations per source (dashboard_suggestion / whatsapp / share_link / other / unknown = NULL)
 * `totals` are summed over EVERY listed workshop, never over the page only. A fixed number of grouped queries, nothing per workshop.
 */
final class ProgramSuggestionImpactService
{
    public const PER_PAGE = 20;

    public const MAX_PER_PAGE = 100;

    public const TIMEZONE = 'Europe/Amsterdam';

    private const PENDING = [RegistrationStatus::PENDING_PAYMENT->value, 'Pending Payment'];

    /** @param array{from?: ?string, to?: ?string, tz?: ?string, instructor_id?: int|string|null, page?: int|string|null, per_page?: int|string|null} $filters */
    public function overview(array $filters): array
    {
        $from    = $filters['from'] ?? null;
        $to      = $filters['to'] ?? null;
        $tz      = isset($filters['tz']) && $filters['tz'] !== '' ? (string) $filters['tz'] : null;
        $instructorId = isset($filters['instructor_id']) && $filters['instructor_id'] !== null ? (int) $filters['instructor_id'] : null;
        $page    = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($filters['per_page'] ?? self::PER_PAGE)));

        // ── workshops in scope ──
        $viewed = DB::table('program_suggestion_views')->where('times', '>', 0)->groupBy('course_id')->selectRaw('course_id, COUNT(DISTINCT user_id) as c')
            ->pluck('c', 'course_id')->mapWithKeys(fn ($c, $id) => [(int) $id => (int) $c])->all();
        $engagedCount = DB::table('program_suggestion_views')->whereNotNull('engaged_at')->groupBy('course_id')->selectRaw('course_id, COUNT(DISTINCT user_id) as c')
            ->pluck('c', 'course_id')->mapWithKeys(fn ($c, $id) => [(int) $id => (int) $c])->all();
        // an attested suggestion registration: the same account clicked that workshop's suggestion card
        $suggested = Registration::query()->where('acquisition_source', RegistrationSource::DASHBOARD_SUGGESTION)
            ->whereIn('status', [...RegistrationStatus::activeEnrollment(), ...self::PENDING])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('program_suggestion_views as e')
                ->whereColumn('e.course_id', 'registrations.course_id')->whereColumn('e.user_id', 'registrations.user_id')->whereNotNull('e.engaged_at'))
            ->distinct()->pluck('course_id')->map(fn ($id) => (int) $id)->all();

        $ids = array_values(array_unique([...array_keys($viewed), ...array_keys($engagedCount), ...$suggested]));
        $courses = $ids === [] ? collect() : Course::query()->whereIn('id', $ids)->get(['id', 'title', 'slug', 'program_type', 'session_format', 'instructor_id'])
            ->keyBy(fn (Course $c) => (int) $c->id);
        $workshops = ProgramAccess::oneSessionCourseIds($courses->keys()->all(), $courses->all());
        if ($instructorId !== null) {
            // PMD-1: the attendance overview's instructor filter (the program's instructor profile)
            $workshops = array_values(array_filter($workshops, fn (int $id) => (int) ($courses[$id]->instructor_id ?? 0) === $instructorId));
        }

        $startsAt = $this->firstStarts($workshops);

        if ($from !== null || $to !== null) {
            // local days of the viewer's timezone (PMD-1 §1; Europe/Amsterdam without one)
            $start = ProgramDashboardPeriod::start($from, $tz);
            $end   = ProgramDashboardPeriod::end($to, $tz);
            $workshops = array_values(array_filter($workshops, function (int $id) use ($startsAt, $start, $end) {
                $at = $startsAt[$id] ?? null;

                return $at !== null && ($start === null || $at->greaterThanOrEqualTo($start)) && ($end === null || $at->lessThanOrEqualTo($end));
            }));
        }

        $list = $this->rows($workshops, $courses->all(), $startsAt, $viewed, $engagedCount);

        // newest workshop first; a workshop without a meeting last
        usort($list, fn (array $a, array $b) => [$b['starts_at'] !== null, $b['starts_at'], $b['course']['id']] <=> [$a['starts_at'] !== null, $a['starts_at'], $a['course']['id']]);

        $totals = ['workshops' => count($list), 'viewers' => 0, 'engaged' => 0, 'registered_via_suggestion' => 0, 'pending_via_suggestion' => 0, 'joined_after' => 0,
            'by_source' => array_fill_keys([...RegistrationSource::ALLOWED, 'unknown'], 0)];
        foreach ($list as $row) {
            foreach (['viewers', 'engaged', 'registered_via_suggestion', 'pending_via_suggestion', 'joined_after'] as $key) {
                $totals[$key] += $row[$key];
            }
            foreach ($row['by_source'] as $key => $count) {
                $totals['by_source'][$key] += $count;
            }
        }

        $total = count($list);

        $echo = ['from' => $from, 'to' => $to];
        if ($tz !== null) {
            $echo['tz'] = $tz;
        }
        if ($instructorId !== null) {
            $echo['instructor_id'] = $instructorId;
        }

        return [
            'filters'          => $echo,
            'attribution_days' => RegistrationSource::attributionDays(),
            'definitions'      => $this->definitions(),
            'totals'           => $totals,
            'workshops'  => array_slice($list, ($page - 1) * $perPage, $perPage),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ];
    }

    /**
     * Round 8: what each number means, in the words the admin screen shows («كيف تُحسب هذه الأرقام»).
     *
     * @return array<string, string>
     */
    public function definitions(): array
    {
        $days   = RegistrationSource::attributionDays();
        $window = match (true) {
            $days === 1             => 'خلال يوم واحد',
            $days === 2             => 'خلال يومين',
            $days >= 3 && $days <= 10 => "خلال {$days} أيام",
            default                 => "خلال {$days} يومًا",
        };

        return [
            'viewers'              => 'شاهدوا الاقتراح: حسابات ظهرت لها بطاقة الورشة في لوحتها.',
            'engaged'              => 'نقروا على الاقتراح: حسابات نقرت زرًّا في بطاقة الورشة، ويسجّل الخادم النقرة.',
            'dashboard_suggestion' => $days === 0
                ? 'اقتراح اللوحة: متوقّف حاليًا، فلا يُنسب أي تسجيل جديد إلى الاقتراح.'
                : "اقتراح اللوحة: تسجيل تمّ بعد نقرة مسجّلة على بطاقة الاقتراح من الحساب نفسه {$window}.",
            'whatsapp'             => 'واتساب: التسجيلات عبر الرابط الموسوم فقط (?src=wa أو utm_source=whatsapp)، ويُقدَّم على نقرة الاقتراح.',
            'share_link'           => 'رابط المشاركة: الرابط العادي غير الموسوم، لأنه قد يُعاد نشره في أي قناة؛ وتُقدَّم عليه نقرة اقتراح مسجّلة.',
            'other'                => 'أخرى: مصدر معروف غير ما سبق.',
            'unknown'              => 'غير معروف: تسجيل بلا مصدر موثّق، ومنه ادعاء اقتراح اللوحة دون نقرة مسجّلة.',
            'joined_after'         => 'انضموا بعدها: من المسجّلين عبر الاقتراح، من انضمّ فعلًا إلى الورشة عبر المنصّة.',
        ];
    }

    /**
     * PMD-1: the same counts for ONE workshop (the dashboard's per-program «الأداء والتسويق»), through exactly the code path of the list:
     * viewers / engaged / registered_via_suggestion / pending_via_suggestion / joined_after / by_source. A fixed number of queries.
     *
     * @return array<string, mixed>  the row overview() lists for this workshop
     */
    public function workshop(Course $course): array
    {
        $id = (int) $course->id;
        $viewed  = (int) DB::table('program_suggestion_views')->where('course_id', $id)->where('times', '>', 0)->distinct()->count('user_id');
        $engaged = (int) DB::table('program_suggestion_views')->where('course_id', $id)->whereNotNull('engaged_at')->distinct()->count('user_id');

        return $this->rows([$id], [$id => $course], $this->firstStarts([$id]), [$id => $viewed], [$id => $engaged])[0];
    }

    /**
     * The first meeting of each workshop (its meeting). One query.
     *
     * @param  list<int>  $workshops
     * @return array<int, CarbonImmutable>
     */
    private function firstStarts(array $workshops): array
    {
        return $workshops === [] ? [] : DB::table('program_occurrences as po')
            ->joinSub(DB::table('program_occurrences')->whereIn('course_id', $workshops)->groupBy('course_id')->selectRaw('course_id, MIN(sequence) as seq'),
                'f', fn ($j) => $j->on('f.course_id', '=', 'po.course_id')->on('f.seq', '=', 'po.sequence'))
            ->get(['po.course_id', 'po.starts_at'])
            ->mapWithKeys(fn ($r) => [(int) $r->course_id => CarbonImmutable::parse($r->starts_at, 'UTC')])->all();
    }

    /**
     * The per-workshop counts (see the class comment), grouped over every given workshop: nothing per workshop.
     *
     * @param  list<int>  $workshops
     * @param  array<int, Course>  $courses
     * @param  array<int, CarbonImmutable>  $startsAt
     * @param  array<int, int>  $viewed
     * @param  array<int, int>  $engagedCount
     * @return list<array<string, mixed>>
     */
    private function rows(array $workshops, array $courses, array $startsAt, array $viewed, array $engagedCount): array
    {
        $rows = $workshops === [] ? collect() : Registration::query()->whereIn('course_id', $workshops)
            ->whereIn('status', [...RegistrationStatus::activeEnrollment(), ...self::PENDING])
            ->get(['id', 'course_id', 'user_id', 'email', 'status', 'acquisition_source']);
        $effective = ProgramAccess::effectiveUserIds($rows);
        $active    = array_flip(RegistrationStatus::activeEnrollment());
        $engaged   = $this->engagedUsers($workshops);

        $stats = [];
        foreach ($workshops as $id) {
            $stats[$id] = ['registered' => [], 'pending' => [], 'by_source' => array_fill_keys([...RegistrationSource::ALLOWED, 'unknown'], [])];
        }
        foreach ($rows as $r) {
            $id     = (int) $r->course_id;
            $userId = $effective[(int) $r->id] ?? null;
            $person = $userId !== null ? 'u'.$userId : ($r->email ? 'e'.mb_strtolower(trim((string) $r->email)) : 'r'.$r->id);
            $status = $r->status instanceof \BackedEnum ? $r->status->value : (string) $r->status;
            $source = RegistrationSource::normalize($r->acquisition_source) ?? 'unknown';
            if ($source === RegistrationSource::DASHBOARD_SUGGESTION && ($userId === null || ! isset($engaged[$id][$userId]))) {
                $source = 'unknown';   // claimed without a recorded click: not attested (legacy self-claimed row)
            }

            if (isset($active[$status])) {
                $stats[$id]['by_source'][$source][$person] = $userId;
                if ($source === RegistrationSource::DASHBOARD_SUGGESTION) {
                    $stats[$id]['registered'][$person] = $userId;
                }
            } elseif ($source === RegistrationSource::DASHBOARD_SUGGESTION) {
                $stats[$id]['pending'][$person] = $userId;
            }
        }

        $joined = $this->joinedUsers($workshops);

        $list = [];
        foreach ($workshops as $id) {
            $s = $stats[$id];
            $pending = array_diff_key($s['pending'], $s['registered']);   // someone active is not also pending
            $joinedAfter = count(array_filter($s['registered'], fn ($userId) => $userId !== null && isset($joined[$id][$userId])));
            $course = $courses[$id];

            $list[] = [
                'course'                    => ['id' => $id, 'title' => $course->title, 'slug' => $course->slug],
                'starts_at'                 => isset($startsAt[$id]) ? $startsAt[$id]->toIso8601ZuluString() : null,
                'viewers'                   => (int) ($viewed[$id] ?? 0),
                'engaged'                   => (int) ($engagedCount[$id] ?? 0),
                'registered_via_suggestion' => count($s['registered']),
                'pending_via_suggestion'    => count($pending),
                'joined_after'              => $joinedAfter,
                'by_source'                 => array_map('count', $s['by_source']),
            ];
        }

        return $list;
    }

    /**
     * Per workshop, the users with a recorded click on its suggestion card (engaged_at), whatever its age. One query.
     *
     * @return array<int, array<int, true>>
     */
    private function engagedUsers(array $workshopIds): array
    {
        if ($workshopIds === []) {
            return [];
        }

        $out = [];
        DB::table('program_suggestion_views')->whereIn('course_id', $workshopIds)->whereNotNull('engaged_at')->get(['course_id', 'user_id'])
            ->each(function ($r) use (&$out) {
                $out[(int) $r->course_id][(int) $r->user_id] = true;
            });

        return $out;
    }

    /**
     * Per workshop, the users with an accepted join: a join-attempt row (written only for accepted joins), or a present row the join
     * recorded (source emc). Two queries.
     *
     * @return array<int, array<int, true>>
     */
    private function joinedUsers(array $workshopIds): array
    {
        if ($workshopIds === []) {
            return [];
        }

        $out = [];
        DB::table('program_join_attempts as a')->join('program_occurrences as po', 'po.id', '=', 'a.occurrence_id')
            ->whereIn('po.course_id', $workshopIds)->distinct()->get(['po.course_id', 'a.user_id'])
            ->each(function ($r) use (&$out) {
                $out[(int) $r->course_id][(int) $r->user_id] = true;
            });
        DB::table('program_attendances as pa')->join('program_occurrences as po', 'po.id', '=', 'pa.occurrence_id')
            ->whereIn('po.course_id', $workshopIds)->where('pa.source', ProgramAttendance::SOURCE_EMC)
            ->whereIn('pa.status', ProgramAttendance::ATTENDED)->distinct()->get(['po.course_id', 'pa.user_id'])
            ->each(function ($r) use (&$out) {
                $out[(int) $r->course_id][(int) $r->user_id] = true;
            });

        return $out;
    }
}
