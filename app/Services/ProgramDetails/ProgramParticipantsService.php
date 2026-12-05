<?php

namespace App\Services\ProgramDetails;

use App\Enums\RegistrationStatus;
use App\Models\Course;
use App\Models\ProgramAttendance;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/admin/programs/{course}/participants: one row per registration (guest registrations included), carrying the THREE facts the
 * page keeps apart: the registration, the join attempt (pressed «انضمام»: never attendance) and the confirmed attendance.
 *
 * Two views. With an occurrence (or for a one-session workshop, whose single meeting is implied) the row carries that meeting's join
 * attempt and attendance. Without one (a course) the row is the program level: total attempts and the number of meetings attended.
 * READ-ONLY.
 */
final class ProgramParticipantsService
{
    public const STATUS_LABELS_AR = [
        'pending_payment'   => 'بانتظار الدفع',
        'registered'        => 'مسجّل',
        'payment_confirmed' => 'تم تأكيد الدفع',
        'attended'          => 'حضر',
        'no_show'           => 'لم يحضر',
        'cancelled'         => 'ملغى',
    ];

    public const GROUPS = ['registered', 'tried_join', 'confirmed'];

    /**
     * The registration's user, or the account whose email equals the registration's (a guest who later opened an account): the same
     * identity rule the join check uses (user_id or email).
     */
    private const EFFECTIVE_USER_SQL = 'COALESCE(registrations.user_id, (SELECT u.id FROM users u WHERE u.deleted_at IS NULL AND u.email_verified_at IS NOT NULL AND LOWER(u.email) = LOWER(registrations.email) LIMIT 1))';

    public function __construct(private readonly ProgramAttendanceReader $attendance) {}

    /**
     * @param  array{occurrence?: string|int|null, status?: ?string, q?: ?string, group?: ?string, page?: int, per_page?: int}  $filters
     * @return array<string, mixed>
     */
    public function list(Course $course, array $filters): array
    {
        $all = ProgramOverviewService::occurrences($course);

        $occurrence = $this->resolveOccurrence($all, $filters['occurrence'] ?? null);
        if ($occurrence === null && ProgramOverviewService::kind($course) === 'workshop') {
            $live = $all->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED);
            $occurrence = $live->count() === 1 ? $live->first() : null;
        }
        /** @var Collection<int, ProgramOccurrence> $scope */
        $scope = $occurrence ? collect([$occurrence]) : $all;

        $triedIds     = $this->triedJoinUserIds($scope);
        $attendedMap  = $this->attendance->attendedByOccurrence($scope);
        $confirmedIds = array_values(array_unique(array_merge([], ...array_values($attendedMap))));

        $query = $this->baseQuery($course, $filters, $triedIds, $confirmedIds)
            ->selectRaw('registrations.*, '.self::EFFECTIVE_USER_SQL.' as effective_user_id');
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $page = $query->paginate($perPage, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));

        $rows = $this->rows($page->getCollection(), $scope, $occurrence !== null);

        return [
            'view'       => $occurrence ? 'occurrence' : 'program',
            'occurrence' => $occurrence?->toApi(),
            'summary'    => [
                'registered' => app(ProgramOverviewService::class)->registrationCounts($course)['registered'],
                'tried_join' => count($triedIds),
                'confirmed'  => count($confirmedIds),
            ],
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
                'last_page'    => $page->lastPage(),
            ],
        ];
    }

    /** @param  Collection<int, ProgramOccurrence>  $all */
    private function resolveOccurrence(Collection $all, string|int|null $key): ?ProgramOccurrence
    {
        if ($key === null || $key === '') {
            return null;
        }

        $found = $all->first(fn (ProgramOccurrence $o) => (string) $o->id === (string) $key || $o->code === (string) $key);
        if (! $found) {
            throw new NotFoundHttpException('هذا اللقاء لا يخص هذا البرنامج.');
        }

        return $found;
    }

    /**
     * @param  array<int, int>  $triedIds
     * @param  array<int, int>  $confirmedIds
     */
    private function baseQuery(Course $course, array $filters, array $triedIds, array $confirmedIds): Builder
    {
        $query = Registration::query()->where('registrations.course_id', $course->id)->with(['user:id,name,email']);

        $status = isset($filters['status']) ? self::statusKey((string) $filters['status']) : null;
        if ($status === 'active') {
            $query->whereIn('registrations.status', RegistrationStatus::activeEnrollment());
        } elseif ($status !== null && $status !== '') {
            $query->whereRaw("LOWER(REPLACE(registrations.status, ' ', '_')) = ?", [$status]);
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $w) use ($like) {
                $w->whereRaw("LOWER(registrations.full_name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(registrations.email) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereIn('registrations.user_id', fn ($u) => $u->select('id')->from('users')
                        ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like]));
            });
        }

        $group = $filters['group'] ?? null;
        if ($group === 'registered') {
            $query->whereIn('registrations.status', RegistrationStatus::activeEnrollment());
        } elseif ($group === 'tried_join') {
            $query->whereRaw(self::EFFECTIVE_USER_SQL.' IN ('.$this->intList($triedIds).')');
        } elseif ($group === 'confirmed') {
            $query->whereRaw(self::EFFECTIVE_USER_SQL.' IN ('.$this->intList($confirmedIds).')');
        }

        return $query->orderByDesc('registrations.created_at')->orderByDesc('registrations.id');
    }

    /** The status filter value as stored: «Payment Confirmed» and «payment_confirmed» are one value; `active` = grants access. */
    public static function statusKey(string $status): string
    {
        return ProgramOverviewService::normaliseStatus($status);
    }

    /** @param  array<int, int>  $ids */
    private function intList(array $ids): string
    {
        return $ids === [] ? 'NULL' : implode(',', array_map('intval', $ids));
    }

    /**
     * @param  Collection<int, ProgramOccurrence>  $scope
     * @return array<int, int>
     */
    private function triedJoinUserIds(Collection $scope): array
    {
        $ids = $scope->pluck('id')->all();

        return $ids === [] ? [] : ProgramJoinAttempt::query()->whereIn('occurrence_id', $ids)->distinct()->pluck('user_id')->map(fn ($i) => (int) $i)->all();
    }

    /**
     * @param  Collection<int, Registration>  $registrations
     * @param  Collection<int, ProgramOccurrence>  $scope
     * @return array<int, array<string, mixed>>
     */
    private function rows(Collection $registrations, Collection $scope, bool $occurrenceView): array
    {
        $userIds = $registrations->pluck('effective_user_id')->filter()->map(fn ($i) => (int) $i)->unique()->values()->all();

        $attempts = ($userIds === [] || $scope->isEmpty()) ? collect() : ProgramJoinAttempt::query()
            ->whereIn('occurrence_id', $scope->pluck('id')->all())->whereIn('user_id', $userIds)
            ->get(['occurrence_id', 'user_id', 'first_attempt_at', 'last_attempt_at', 'attempts_count'])->groupBy('user_id');

        $attendanceRows = $this->attendance->rows($scope, $userIds);
        $names          = $this->attendance->confirmerNames($attendanceRows);
        $attendanceBy   = $attendanceRows->groupBy('user_id');

        return $registrations->map(function (Registration $r) use ($attempts, $attendanceBy, $names, $occurrenceView) {
            $uid  = $r->effective_user_id !== null ? (int) $r->effective_user_id : null;
            $key  = ProgramOverviewService::normaliseStatus((string) $r->status);
            $mine = $uid !== null ? ($attempts->get($uid) ?? collect()) : collect();
            $att  = $uid !== null ? ($attendanceBy->get($uid) ?? collect()) : collect();

            $row = [
                'user_id'                      => $uid,
                'registration_id'              => $r->id,
                'is_guest'                     => $r->user_id === null,
                'name'                         => $r->user?->name ?? $r->full_name,
                'email'                        => $r->email ?: $r->user?->email,
                'registration_status'          => $key,
                'registration_status_label_ar' => self::STATUS_LABELS_AR[$key] ?? $key,
                'registered_at'                => $r->created_at?->clone()->utc()->toIso8601ZuluString(),
                'join_attempt'                 => $mine->isEmpty() ? null : [
                    'count'    => (int) $mine->sum('attempts_count'),
                    'first_at' => $mine->min('first_attempt_at')?->clone()->utc()->toIso8601ZuluString(),
                    'last_at'  => $mine->max('last_attempt_at')?->clone()->utc()->toIso8601ZuluString(),
                ],
            ];

            if ($occurrenceView) {
                $a = $att->first();
                $row['attendance'] = $a === null ? null : [
                    'status'       => $a['status'],
                    'source'       => $a['source'],
                    'confirmed_by' => $a['confirmed_by'] ? ['id' => $a['confirmed_by'], 'name' => $names[$a['confirmed_by']] ?? null] : null,
                    'confirmed_at' => $a['confirmed_at']?->clone()->utc()->toIso8601ZuluString(),
                ];
                $row['attended_meetings'] = null;
            } else {
                $row['attendance']        = null;
                $row['attended_meetings'] = $att->filter(fn (array $x) => in_array($x['status'], ProgramAttendance::ATTENDED, true))->pluck('occurrence_id')->unique()->count();
            }

            return $row;
        })->values()->all();
    }
}
