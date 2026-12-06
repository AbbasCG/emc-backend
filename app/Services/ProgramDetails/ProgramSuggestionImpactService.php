<?php

namespace App\Services\ProgramDetails;

use App\Enums\RegistrationStatus;
use App\Models\Course;
use App\Models\ProgramAttendance;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Support\ProgramAccess;
use App\Support\RegistrationSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «أثر اقتراحات الورش» (GET /api/admin/programs-suggestions/overview). Read-only, aggregates only (no per-user list).
 *
 * Listed: one-session workshops with at least one suggestion view or one registration whose acquisition_source is dashboard_suggestion
 * (active or pending), optionally narrowed to a workshop whose meeting starts inside [from 00:00, to 23:59:59] Europe/Amsterdam.
 * Every count is of PEOPLE, unique per workshop (a registration is mapped to its account, else the verified account with its e-mail,
 * ProgramAccess::effectiveUserIds; a row mapping to none counts as one person):
 *   viewers                    users with a view row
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

    /** @param array{from?: ?string, to?: ?string, page?: int|string|null, per_page?: int|string|null} $filters */
    public function overview(array $filters): array
    {
        $from    = $filters['from'] ?? null;
        $to      = $filters['to'] ?? null;
        $page    = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($filters['per_page'] ?? self::PER_PAGE)));

        // ── workshops in scope ──
        $viewed = DB::table('program_suggestion_views')->groupBy('course_id')->selectRaw('course_id, COUNT(DISTINCT user_id) as c')
            ->pluck('c', 'course_id')->mapWithKeys(fn ($c, $id) => [(int) $id => (int) $c])->all();
        $suggested = Registration::query()->where('acquisition_source', RegistrationSource::DASHBOARD_SUGGESTION)
            ->whereIn('status', [...RegistrationStatus::activeEnrollment(), ...self::PENDING])
            ->distinct()->pluck('course_id')->map(fn ($id) => (int) $id)->all();

        $ids = array_values(array_unique([...array_keys($viewed), ...$suggested]));
        $courses = $ids === [] ? collect() : Course::query()->whereIn('id', $ids)->get(['id', 'title', 'slug', 'program_type', 'session_format'])
            ->keyBy(fn (Course $c) => (int) $c->id);
        $workshops = ProgramAccess::oneSessionCourseIds($courses->keys()->all(), $courses->all());

        // the workshop's meeting = its first meeting (one query)
        $startsAt = $workshops === [] ? [] : DB::table('program_occurrences as po')
            ->joinSub(DB::table('program_occurrences')->whereIn('course_id', $workshops)->groupBy('course_id')->selectRaw('course_id, MIN(sequence) as seq'),
                'f', fn ($j) => $j->on('f.course_id', '=', 'po.course_id')->on('f.seq', '=', 'po.sequence'))
            ->get(['po.course_id', 'po.starts_at'])
            ->mapWithKeys(fn ($r) => [(int) $r->course_id => CarbonImmutable::parse($r->starts_at, 'UTC')])->all();

        if ($from !== null || $to !== null) {
            $start = $from !== null ? CarbonImmutable::createFromFormat('Y-m-d', $from, self::TIMEZONE)->startOfDay()->utc() : null;
            $end   = $to !== null ? CarbonImmutable::createFromFormat('Y-m-d', $to, self::TIMEZONE)->endOfDay()->utc() : null;
            $workshops = array_values(array_filter($workshops, function (int $id) use ($startsAt, $start, $end) {
                $at = $startsAt[$id] ?? null;

                return $at !== null && ($start === null || $at->greaterThanOrEqualTo($start)) && ($end === null || $at->lessThanOrEqualTo($end));
            }));
        }

        // ── counts (grouped, over every listed workshop) ──
        $rows = $workshops === [] ? collect() : Registration::query()->whereIn('course_id', $workshops)
            ->whereIn('status', [...RegistrationStatus::activeEnrollment(), ...self::PENDING])
            ->get(['id', 'course_id', 'user_id', 'email', 'status', 'acquisition_source']);
        $effective = ProgramAccess::effectiveUserIds($rows);
        $active    = array_flip(RegistrationStatus::activeEnrollment());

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
                'registered_via_suggestion' => count($s['registered']),
                'pending_via_suggestion'    => count($pending),
                'joined_after'              => $joinedAfter,
                'by_source'                 => array_map('count', $s['by_source']),
            ];
        }

        // newest workshop first; a workshop without a meeting last
        usort($list, fn (array $a, array $b) => [$b['starts_at'] !== null, $b['starts_at'], $b['course']['id']] <=> [$a['starts_at'] !== null, $a['starts_at'], $a['course']['id']]);

        $totals = ['workshops' => count($list), 'viewers' => 0, 'registered_via_suggestion' => 0, 'pending_via_suggestion' => 0, 'joined_after' => 0,
            'by_source' => array_fill_keys([...RegistrationSource::ALLOWED, 'unknown'], 0)];
        foreach ($list as $row) {
            foreach (['viewers', 'registered_via_suggestion', 'pending_via_suggestion', 'joined_after'] as $key) {
                $totals[$key] += $row[$key];
            }
            foreach ($row['by_source'] as $key => $count) {
                $totals['by_source'][$key] += $count;
            }
        }

        $total = count($list);

        return [
            'filters'    => ['from' => $from, 'to' => $to],
            'totals'     => $totals,
            'workshops'  => array_slice($list, ($page - 1) * $perPage, $perPage),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ];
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
