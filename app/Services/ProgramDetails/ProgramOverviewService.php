<?php

namespace App\Services\ProgramDetails;

use App\Enums\RegistrationStatus;
use App\Models\Course;
use App\Models\InstructorCourseInvitation;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationResponse;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Models\Registration;
use App\Services\InstructorInvitationService;
use App\Support\AmsterdamWallClock;
use App\Support\CourseComputedStatus;
use App\Support\CourseDisplay;
use App\Support\ProgramLinks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The payload of GET /api/admin/programs/{course}/overview: the header, the instructor and his invitation, the schedule with the counts of
 * every meeting, the share block and the program totals. Everything is aggregated (a handful of queries, none per meeting or per person)
 * and READ-ONLY. The external meeting link is never read, so it cannot appear in the payload.
 */
final class ProgramOverviewService
{
    public const TIMEZONE_LABEL_AR = 'توقيت هولندا (Europe/Amsterdam)';

    public function __construct(private readonly ProgramAttendanceReader $attendance) {}

    /** @return 'workshop'|'course' */
    public static function kind(Course $course): string
    {
        return CourseDisplay::isOneSession($course->program_type, $course->session_format) ? 'workshop' : 'course';
    }

    /** @return Collection<int, ProgramOccurrence> every meeting of the program (cancelled ones included), in order. */
    public static function occurrences(Course $course): Collection
    {
        return ProgramOccurrence::query()->where('course_id', $course->id)->orderBy('sequence')->get();
    }

    /** @return array<string, mixed> */
    public function overview(Course $course): array
    {
        $course->loadMissing('instructor.user');
        $occurrences = self::occurrences($course);
        $registration = $this->registrationCounts($course);
        $attended = $this->attendance->attendedByOccurrence($occurrences);
        $perOccurrence = $this->occurrenceCounts($occurrences, $registration['registered'], $attended);
        $state = ProgramScheduleState::query()->where('course_id', $course->id)->first();
        $sheets = ProgramAttendanceSheet::query()->whereIn('occurrence_id', $occurrences->pluck('id'))->get()->keyBy('occurrence_id');
        $evaluation = $this->evaluationCounts($course);

        $effectiveOpen = $this->registrationIsOpen($course);

        return [
            'program' => [
                'id'                      => $course->id,
                'slug'                    => $course->slug,
                'kind'                    => self::kind($course),
                'title'                   => $course->title,
                'status'                  => $course->status,
                'registration_open'       => $effectiveOpen,
                'is_paid'                 => $course->isPaid(),
                'finance_approval_status' => $course->finance_approval_status,
                'cover_url'               => $this->imageUrl($course->course_image),
                'capacity'                => $course->capacity !== null && (int) $course->capacity > 0 ? (int) $course->capacity : null,
            ],
            'instructor' => $this->instructorBlock($course),
            'schedule' => [
                'timezone'       => AmsterdamWallClock::zoneName(),
                'timezone_label' => self::TIMEZONE_LABEL_AR,
                'confirmed'      => (bool) $state?->isConfirmed(),
                'confirmed_at'   => $state?->confirmed_at?->clone()->utc()->toIso8601ZuluString(),
                'occurrences'    => $occurrences->map(function (ProgramOccurrence $o) use ($course, $perOccurrence, $sheets) {
                    $sheet = $sheets->get($o->id);

                    return $o->toApi() + [
                        'counts'            => $perOccurrence[$o->id],
                        'sheet_status'      => $sheet ? (string) $sheet->status : 'none',
                        'sheet_approved_at' => $sheet?->approved_at?->clone()->utc()->toIso8601ZuluString(),
                        'join_url'          => ProgramLinks::sessionUrl($course, $o),
                    ];
                })->values()->all(),
            ],
            'share' => [
                'program_url'                => ProgramLinks::programUrl($course),
                'registration_status_label_ar' => $this->registrationLabel($course),
                'registration_is_open'       => $effectiveOpen,
            ],
            'counts' => [
                'registered'           => $registration['registered'],
                'pending_payment'      => $registration['pending_payment'],
                'tried_join_unique'    => $this->distinctJoiners($occurrences),
                'confirmed_unique'     => count(array_unique(array_merge([], ...array_values($attended)))),
                'evaluation_invited'   => $evaluation['invited'],
                'evaluation_responses' => $evaluation['responses'],
                'response_rate'        => $evaluation['invited'] > 0 ? round($evaluation['responses'] / $evaluation['invited'] * 100, 1) : 0.0,
            ],
        ];
    }

    // ── pieces ───────────────────────────────────────────────────────────────

    /**
     * The people expected at every meeting: registrations that grant access (RegistrationStatus::activeEnrollment) and the ones still
     * waiting for payment, from ONE grouped query.
     *
     * @return array{registered: int, pending_payment: int}
     */
    public function registrationCounts(Course $course): array
    {
        $byStatus = Registration::query()->where('course_id', $course->id)->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status');

        $registered = 0;
        $pending    = 0;
        foreach ($byStatus as $status => $n) {
            $key = self::normaliseStatus((string) $status);
            if (in_array($status, RegistrationStatus::activeEnrollment(), true) || in_array($key, ['registered', 'payment_confirmed', 'attended'], true)) {
                $registered += (int) $n;
            } elseif ($key === 'pending_payment') {
                $pending += (int) $n;
            }
        }

        return ['registered' => $registered, 'pending_payment' => $pending];
    }

    /** Registration status as the API shows it: lower snake case, so «Payment Confirmed» and «payment_confirmed» are one value. */
    public static function normaliseStatus(string $status): string
    {
        return str_replace(' ', '_', strtolower(trim($status)));
    }

    /**
     * registered / tried_join / confirmed for every meeting. «registered» is the program's active enrollment (everyone enrolled is
     * expected at every meeting); the other two are per meeting.
     *
     * @param  Collection<int, ProgramOccurrence>  $occurrences
     * @param  array<int, array<int, int>>  $attended  occurrence_id => users with present|late
     * @return array<int, array{registered: int, tried_join: int, confirmed: int}>
     */
    private function occurrenceCounts(Collection $occurrences, int $registered, array $attended): array
    {
        $ids   = $occurrences->pluck('id')->all();
        $tried = $ids === [] ? collect() : ProgramJoinAttempt::query()->whereIn('occurrence_id', $ids)->select('occurrence_id', DB::raw('COUNT(DISTINCT user_id) as n'))->groupBy('occurrence_id')->pluck('n', 'occurrence_id');

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'registered' => $registered,
                'tried_join' => (int) ($tried[$id] ?? 0),
                'confirmed'  => count($attended[$id] ?? []),
            ];
        }

        return $out;
    }

    /** @param  Collection<int, ProgramOccurrence>  $occurrences */
    private function distinctJoiners(Collection $occurrences): int
    {
        $ids = $occurrences->pluck('id')->all();

        return $ids === [] ? 0 : (int) ProgramJoinAttempt::query()->whereIn('occurrence_id', $ids)->distinct()->count('user_id');
    }

    /** @return array{invited: int, responses: int} */
    private function evaluationCounts(Course $course): array
    {
        $invited   = ProgramEvaluationInvitation::query()->where('course_id', $course->id)->count();
        $responses = ProgramEvaluationResponse::query()
            ->whereIn('invitation_id', ProgramEvaluationInvitation::query()->where('course_id', $course->id)->select('id'))
            ->count();

        return ['invited' => $invited, 'responses' => $responses];
    }

    /**
     * The assigned instructor with the state of his invitation. A program with no instructor yet but an invitation out still returns the
     * block (id and name null, the invited email) so the screen can show «بانتظار إكمال البيانات». null only when there is neither.
     *
     * @return array<string, mixed>|null
     */
    private function instructorBlock(Course $course): ?array
    {
        $invitation = InstructorCourseInvitation::query()->where('course_id', $course->id)->orderByDesc('id')->first();
        $panel = $invitation ? [
            'state'          => $invitation->displayState(),
            'state_label_ar' => InstructorInvitationService::STATE_LABELS[$invitation->displayState()] ?? $invitation->displayState(),
            'expires_at'     => $invitation->state === InstructorCourseInvitation::NEEDS_REVIEW ? null : $invitation->expires_at?->clone()->utc()->toIso8601ZuluString(),
        ] : null;

        $instructor = $course->instructor;
        if ($instructor) {
            $user = $instructor->user;

            return [
                'id'         => $instructor->id,
                'user_id'    => $user?->id,
                'name'       => $user?->name ?? $instructor->name,
                'email'      => $user?->email,
                'timezone'   => $user?->timezone,
                'invitation' => $panel,
            ];
        }

        if ($invitation) {
            return ['id' => null, 'user_id' => null, 'name' => null, 'email' => $invitation->email, 'timezone' => null, 'invitation' => $panel];
        }

        return null;
    }

    /**
     * Whether a visitor could register right now: published, cleared by finance when paid, the course switch on, not «closed» or «soon»,
     * not over and not full. The same switches the public catalog reads.
     */
    public function registrationIsOpen(Course $course): bool
    {
        return $this->registrationBlocker($course) === null;
    }

    private function registrationLabel(Course $course): string
    {
        return match ($this->registrationBlocker($course)) {
            null             => 'التسجيل مفتوح',
            'not_published'  => 'غير منشور',
            'finance'        => 'بانتظار اعتماد المالية',
            'ended'          => 'انتهى البرنامج',
            'coming_soon'    => 'يبدأ التسجيل قريبًا',
            'full'           => 'اكتمل العدد',
            default          => 'التسجيل مغلق',
        };
    }

    private function registrationBlocker(Course $course): ?string
    {
        if (strtolower((string) $course->status) !== 'published') {
            return 'not_published';
        }
        if ($course->isPaid() && $course->finance_approval_status !== 'approved') {
            return 'finance';
        }
        if (CourseComputedStatus::blocksPublicEnrollment($course)) {
            return 'ended';
        }
        if ($course->registration_status === 'coming_soon') {
            return 'coming_soon';
        }
        if (($course->registration_open !== null && ! $course->registration_open) || in_array($course->registration_status, ['closed'], true)) {
            return 'closed';
        }
        $left = $course->seatsRemaining();
        if ($left !== null && $left <= 0) {
            return 'full';
        }

        return null;
    }

    private function imageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return str_starts_with($path, 'http') ? $path : asset('storage/'.ltrim($path, '/'));
    }
}
