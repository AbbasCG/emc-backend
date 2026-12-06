<?php

namespace App\Services;

use App\Enums\RegistrationStatus;
use App\Exceptions\EnrollmentUnavailableException;
use App\Models\Course;
use App\Models\ManualPayment;
use App\Models\ProgramOccurrence;
use App\Models\ProgramSuggestionView;
use App\Models\Registration;
use App\Models\User;
use App\Support\ProgramAccess;
use App\Support\ProgramEmailCheck;
use App\Support\ProgramPublication;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Round 7: what the signed-in user's dashboard offers around the program journey.
 *
 *   joinCards()    GET /api/student/program-join-cards       the meetings of programs the user is IN, about to open or open now. Each
 *                  meeting passes ProgramJoinService::joinability() (the very checks of join()), tolerating only an unverified
 *                  e-mail, a window not open yet and a missing link: a card never offers what join refuses. No meeting URL here.
 *   suggestions()  GET /api/student/workshop-suggestions     0–2 one-session workshops the user could register for now.
 *   recordSeen()   POST /api/student/workshop-suggestions/{course}/seen   a view of a suggestion (only of a workshop suggestable now).
 *   recordEngagement()  POST /api/student/workshop-suggestions/{course}/engage   round 8: a click on a suggestion card's action (same rule),
 *                  the only evidence that makes a registration «اقتراح اللوحة» (App\Support\RegistrationSource::resolve).
 *
 * Viewing never registers anybody and never counts attendance.
 */
class ProgramDashboardService
{
    public const MAX_SUGGESTIONS = 2;

    public const BENEFIT_MAX = 160;

    /** At most this many upcoming workshops are examined per request (nearest first). */
    public const MAX_CANDIDATES = 50;

    private const PENDING_STATUSES = [RegistrationStatus::PENDING_PAYMENT->value, 'Pending Payment'];

    private const NO_SHOW_STATUSES = [RegistrationStatus::NO_SHOW->value, 'No Show'];

    public function __construct(
        private readonly ProgramJoinService $join,
        private readonly EnrollmentAvailability $availability,
        private readonly LearnerEnrollmentGuard $guard,
    ) {
    }

    public function horizonHours(): int
    {
        return max(0, (int) config('program_journey.dashboard_join_horizon_hours', 24));
    }

    // ── §1 join cards ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{server_now: string, timezone_hint: ?string, items: list<array<string, mixed>>} */
    public function joinCards(User $user, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');

        // by account, and by e-mail only for a verified account (an unverified one cannot claim a guest registration of an address)
        $courseIds = Registration::query()->forStudentVerified($user)->activeEnrollment()->whereNotNull('course_id')
            ->distinct()->pluck('course_id')->map(fn ($id) => (int) $id)->all();

        $items = [];
        if ($courseIds !== []) {
            // only programs whose share page / join route is public (ProgramShareService::resolve 404s the others for a participant)
            $courses = $this->publicCourses(Course::query()->whereIn('id', $courseIds))->keyBy(fn (Course $c) => (int) $c->id);

            // opens_at = starts_at - join_opens_minutes_before <= now + horizon  ⇔  starts_at <= now + horizon + minutes before
            $latestStart = $now->addHours($this->horizonHours())->addMinutes($this->join->opensMinutesBefore());
            $occurrences = $courses->isEmpty() ? collect() : ProgramOccurrence::query()
                ->with('courseSession')
                ->whereIn('course_id', $courses->keys()->all())
                ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
                ->where('ends_at', '>', $now->format('Y-m-d H:i:s'))
                ->where('starts_at', '<=', $latestStart->format('Y-m-d H:i:s'))
                ->orderBy('starts_at')->orderBy('id')
                ->get();

            $workshops = array_flip(ProgramAccess::oneSessionCourseIds($occurrences->pluck('course_id')->unique()->all()));

            foreach ($occurrences as $occurrence) {
                $course = $courses[(int) $occurrence->course_id];
                $check  = $this->join->joinability($user, $course, $occurrence, $now);
                if (! $check->cardVisible()) {
                    continue;
                }

                $isWorkshop = isset($workshops[(int) $course->id]);
                $items[] = [
                    'course' => [
                        'id'        => (int) $course->id,
                        'slug'      => $course->slug,
                        'title'     => $course->title,
                        'kind'      => $isWorkshop ? 'workshop' : 'course',
                        'cover_url' => ProgramShareService::coverUrl($course->course_image),
                    ],
                    'occurrence' => [
                        'id'        => (int) $occurrence->id,
                        'code'      => $occurrence->code,
                        'title'     => $isWorkshop ? null : ($occurrence->title ?: $occurrence->courseSession?->title ?: null),
                        'starts_at' => $this->iso($occurrence->starts_at),
                        'ends_at'   => $this->iso($occurrence->ends_at),
                        'opens_at'  => $check->opensAt->toIso8601ZuluString(),
                    ],
                    'state'   => $check->has('NOT_YET_OPEN') ? 'upcoming' : 'open',
                    'blocked' => $check->has('EMAIL_NOT_VERIFIED') ? 'EMAIL_NOT_VERIFIED' : ($check->has('NO_LINK') ? 'NO_LINK' : null),
                    'join'    => ['slug' => $course->slug, 'code' => $occurrence->code],
                ];
            }
        }

        usort($items, fn (array $a, array $b) => [$a['occurrence']['opens_at'], $a['occurrence']['id']] <=> [$b['occurrence']['opens_at'], $b['occurrence']['id']]);

        return [
            'server_now'    => $now->toIso8601ZuluString(),
            'timezone_hint' => $user->timezone ?: null,
            'items'         => $items,
        ];
    }

    // ── §2 suggestions ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * 0–2 workshops, in this order:
     *   1. its join window is open now AND an instant registration is possible (free, nothing pending);
     *   2. then by the nearest start;
     *   tie (same start): a workshop in a track the user already learns in (the track of their active enrollments) first, then by id.
     *
     * `$preview` (an administrator previewing the account): no one-click CTA (register_and_join / pay) is ever offered, so a preview
     * cannot register the participant from the dashboard.
     *
     * @return array{server_now: string, timezone_hint: ?string, items: list<array<string, mixed>>}
     */
    public function suggestions(User $user, bool $preview = false, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');

        $candidates = $this->candidates($now);
        $state      = $this->registrationState($user, array_map(fn (array $c) => (int) $c[0]->id, $candidates));

        $items    = [];
        $later    = 0;      // eligible items whose window is not open: once MAX of them are in, nothing further down can rank higher
        $lastTime = null;
        foreach ($candidates as [$course, $occurrence]) {
            $startsAt = $this->iso($occurrence->starts_at);
            if ($later >= self::MAX_SUGGESTIONS && $startsAt !== $lastTime) {
                break;
            }

            $item = $this->eligibleItem($user, $course, $occurrence, $now, $state[(int) $course->id] ?? [], $preview);
            if ($item === null) {
                continue;
            }
            $items[] = $item;
            if (! $item['join_open']) {
                $later++;
                $lastTime = $startsAt;
            }
        }

        $tracks = $this->userTrackIds($user);
        usort($items, function (array $a, array $b) use ($tracks) {
            $rank = fn (array $i) => [
                $i['join_open'] && $i['registration']['mode'] === 'instant' && $i['registration']['status'] === 'none' ? 0 : 1,
                $i['occurrence']['starts_at'],
                isset($tracks[$i['_track']]) ? 0 : 1,
                $i['course']['id'],
            ];

            return $rank($a) <=> $rank($b);
        });

        return [
            'server_now'    => $now->toIso8601ZuluString(),
            'timezone_hint' => $user->timezone ?: null,
            'items'         => array_map(function (array $i) {
                unset($i['_track']);

                return $i;
            }, array_slice($items, 0, self::MAX_SUGGESTIONS)),
        ];
    }

    /** Whether this workshop is suggestable to this user right now (the same rule as the list, without the top-2 cut). */
    public function isSuggestable(User $user, int $courseId, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now('UTC');

        foreach ($this->candidates($now, $courseId) as [$course, $occurrence]) {
            $state = $this->registrationState($user, [(int) $course->id]);

            return $this->eligibleItem($user, $course, $occurrence, $now, $state[(int) $course->id] ?? [], true) !== null;
        }

        return false;
    }

    // ── §4 views ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Records (or bumps) a view, only for a workshop suggestable to this user now; otherwise nothing. One row per (workshop, user):
     * bump first, insert when there is no row, and bump again if a concurrent request inserted it in between (ProgramJoinService::recordAttempt).
     */
    public function recordSeen(User $user, int $courseId, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now('UTC');
        if (! $this->isSuggestable($user, $courseId, $now)) {
            return false;
        }

        $bump = fn () => ProgramSuggestionView::query()->where('course_id', $courseId)->where('user_id', $user->id)
            ->update(['times' => \Illuminate\Support\Facades\DB::raw('times + 1'), 'last_seen_at' => $now, 'updated_at' => $now]);

        if ($bump() > 0) {
            return true;
        }

        try {
            ProgramSuggestionView::query()->create([
                'course_id' => $courseId, 'user_id' => $user->id, 'first_seen_at' => $now, 'last_seen_at' => $now, 'times' => 1,
            ]);
        } catch (UniqueConstraintViolationException) {
            $bump();
        }

        return true;
    }

    // ── round 8: engagement ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Records a click on an action of a suggestion card, only for a workshop suggestable to this user now (the rule of recordSeen():
     * a pending registration is still suggestable); otherwise nothing. Same (workshop, user) row as the views: engaged_at = now,
     * engaged_cta, engagements + 1; a click without an earlier view creates the row with times = 0 (it was not a recorded view).
     * Race-safe like recordSeen(): bump first, insert when there is no row, bump again if a concurrent request inserted it in between.
     */
    public function recordEngagement(User $user, int $courseId, string $cta, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now('UTC');
        if (! in_array($cta, ProgramSuggestionView::ENGAGE_CTAS, true) || ! $this->isSuggestable($user, $courseId, $now)) {
            return false;
        }

        $bump = fn () => ProgramSuggestionView::query()->where('course_id', $courseId)->where('user_id', $user->id)
            ->update([
                'engaged_at' => $now, 'engaged_cta' => $cta, 'updated_at' => $now,
                'engagements' => \Illuminate\Support\Facades\DB::raw('engagements + 1'),
            ]);

        if ($bump() > 0) {
            return true;
        }

        try {
            ProgramSuggestionView::query()->create([
                'course_id' => $courseId, 'user_id' => $user->id, 'first_seen_at' => $now, 'last_seen_at' => $now, 'times' => 0,
                'engaged_at' => $now, 'engaged_cta' => $cta, 'engagements' => 1,
            ]);
        } catch (UniqueConstraintViolationException) {
            $bump();
        }

        return true;
    }

    // ── internals ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Published, public (finance-approved or free), open-for-registration one-session workshops whose meeting is not cancelled and has
     * not ended, nearest start first, as [course, occurrence] pairs; at most MAX_CANDIDATES rows are read. The workshop's meeting is its
     * first meeting that has not ended (the card / suggestion always joins with that meeting's code).
     *
     * @return list<array{0: Course, 1: ProgramOccurrence}>
     */
    private function candidates(CarbonImmutable $now, ?int $onlyCourseId = null): array
    {
        $nowSql = $now->format('Y-m-d H:i:s');
        // a cancelled meeting is never the workshop's meeting (a cancelled-and-replaced first meeting must not hide its replacement)
        $first = ProgramOccurrence::query()
            ->selectRaw('course_id, MIN(sequence) as seq')
            ->where('ends_at', '>', $nowSql)
            ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->when($onlyCourseId !== null, fn ($q) => $q->where('course_id', $onlyCourseId))
            ->groupBy('course_id');

        $rows = ProgramOccurrence::query()
            ->joinSub($first, 'f', fn ($j) => $j->on('f.course_id', '=', 'program_occurrences.course_id')->on('f.seq', '=', 'program_occurrences.sequence'))
            ->join('courses', 'courses.id', '=', 'program_occurrences.course_id')
            ->whereNull('courses.deleted_at')
            ->where('courses.status', 'published')
            ->where(fn ($q) => $q->whereNull('courses.registration_open')->orWhere('courses.registration_open', true))
            ->where('program_occurrences.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->where('program_occurrences.ends_at', '>', $nowSql)
            // BEFORE the cap, so it counts real candidates only: public (finance-approved or free) and possibly one-session. This is a
            // superset of ProgramAccess::oneSessionCourseIds (CourseDisplay::isOneSession, a workshops row, a legacy program_type
            // 'workshop'); the exact rule (a legacy workshop with several meetings is not one) is applied below.
            ->whereIn('courses.id', Course::query()->financeApprovedForPublic()->select('id'))
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(COALESCE(courses.program_type, ''))) IN ('one_session', 'workshop_one_session', 'workshop')")
                    ->orWhereRaw("LOWER(COALESCE(courses.session_format, '')) LIKE '%one_session%'")
                    ->orWhereRaw("LOWER(TRIM(COALESCE(courses.session_format, ''))) = 'workshop_single_session'")
                    ->orWhere('courses.session_format', 'like', '%لقاء واحد%')
                    ->orWhereExists(fn ($w) => $w->selectRaw('1')->from('workshops')->whereColumn('workshops.course_id', 'courses.id'));
            })
            ->orderBy('program_occurrences.starts_at')->orderBy('program_occurrences.course_id')
            ->limit(self::MAX_CANDIDATES)
            ->select('program_occurrences.*')
            ->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $courses = $this->publicCourses(Course::query()->whereIn('id', $rows->pluck('course_id')->unique()->all()))
            ->keyBy(fn (Course $c) => (int) $c->id);
        $workshops = array_flip(ProgramAccess::oneSessionCourseIds($courses->keys()->all(), $courses->all()));

        $out = [];
        foreach ($rows as $occurrence) {
            $course = $courses[(int) $occurrence->course_id] ?? null;
            if ($course !== null && isset($workshops[(int) $course->id])) {
                $out[] = [$course, $occurrence];
            }
        }

        return $out;
    }

    /**
     * The user's registrations for these courses in TWO queries (registrations by account, or by e-mail once verified; manual payments
     * under review): course id => [active, pending, no_show].
     *
     * @param  list<int>  $courseIds
     * @return array<int, array{active?: bool, pending?: bool, no_show?: bool, guest?: bool}>
     */
    private function registrationState(User $user, array $courseIds): array
    {
        if ($courseIds === []) {
            return [];
        }

        $active = array_flip(RegistrationStatus::activeEnrollment());
        $out = [];
        Registration::query()->forStudentVerified($user)->whereIn('course_id', $courseIds)->get(['course_id', 'status'])
            ->each(function (Registration $r) use (&$out, $active) {
                $status = $r->status instanceof \BackedEnum ? $r->status->value : (string) $r->status;
                $id = (int) $r->course_id;
                if (isset($active[$status])) {
                    $out[$id]['active'] = true;
                } elseif (in_array($status, self::PENDING_STATUSES, true)) {
                    $out[$id]['pending'] = true;
                } elseif (in_array($status, self::NO_SHOW_STATUSES, true)) {
                    $out[$id]['no_show'] = true;
                }
            });

        ManualPayment::query()->where('student_id', $user->id)->where('purchasable_type', Course::class)
            ->whereIn('purchasable_id', $courseIds)->where('status', 'pending_review')->pluck('purchasable_id')
            ->each(function ($id) use (&$out) {
                $out[(int) $id]['pending'] = true;
            });

        // an unverified account (the legacy grace) with an earlier GUEST registration of its address: it cannot claim it and cannot
        // register again (409) until it verifies its e-mail (one more query, for unverified accounts only)
        if ($user->email_verified_at === null) {
            Registration::query()->unclaimedGuestOf($user)->whereIn('course_id', $courseIds)->distinct()->pluck('course_id')
                ->each(function ($id) use (&$out) {
                    $out[(int) $id]['guest'] = true;
                });
        }

        return $out;
    }

    /**
     * The item of a candidate for this user, or null when the user cannot be offered it: enrolled, a no-show of it (registration answers
     * «already registered»), teaches it, a learning-path course, or registration refused by the program's own rules.
     *
     * @param  array{active?: bool, pending?: bool, no_show?: bool, guest?: bool}  $state
     */
    private function eligibleItem(User $user, Course $course, ProgramOccurrence $occurrence, CarbonImmutable $now, array $state, bool $preview): ?array
    {
        if (($state['active'] ?? false) || ($state['no_show'] ?? false) || $this->guard->teachesCourse($user, $course)) {
            return null;
        }

        // a course owned by a learning path is enrolled through the path only (RegistrationController::store refuses it)
        if ($course->activeLearningPath() !== null) {
            return null;
        }

        // the program's own registration rules: published, not ended, open, not full (the user's own pending seat never counts)
        try {
            $this->availability->assertOpen($course, $user->id);
        } catch (EnrollmentUnavailableException) {
            return null;
        }

        $paid    = $course->type === 'paid' || (bool) ($course->is_paid ?? false);   // RegistrationController / CheckoutController
        $mode    = $paid ? 'payment' : 'instant';
        $pending = (bool) ($state['pending'] ?? false);
        $guest   = ! $pending && (bool) ($state['guest'] ?? false);

        $opensAt  = $this->join->opensAt($occurrence);
        $starts   = CarbonImmutable::instance($occurrence->starts_at)->utc();
        $ends     = CarbonImmutable::instance($occurrence->ends_at)->utc();
        $joinOpen = $now->greaterThanOrEqualTo($opensAt) && $now->lessThan($ends);
        $liveNow  = $now->greaterThanOrEqualTo($starts) && $now->lessThan($ends);

        $cta = match (true) {
            $pending                 => 'pending',
            // an earlier guest registration of its unverified address: verifying the e-mail links it (registering again is a 409)
            $guest                   => 'verify_email',
            $preview                 => 'details_and_register',   // a preview never gets a one-click register / pay
            $mode === 'payment'      => 'pay',
            // register-and-join in one click needs: no registration code, an account that may join (verified e-mail or the legacy grace,
            // ProgramEmailCheck — the same answer join() gives), and a link to join
            $joinOpen && ! $course->requires_registration_code && ProgramEmailCheck::passes($user)
                && $this->join->meetingUrl($occurrence, $course) !== null => 'register_and_join',
            default                  => 'details_and_register',
        };

        return [
            'course' => [
                'id'        => (int) $course->id,
                'slug'      => $course->slug,
                'title'     => $course->title,
                'cover_url' => ProgramShareService::coverUrl($course->course_image),
                'benefit'   => $this->benefit($course),
            ],
            'occurrence' => [
                'id'        => (int) $occurrence->id,
                'code'      => $occurrence->code,
                'starts_at' => $starts->toIso8601ZuluString(),
                'ends_at'   => $ends->toIso8601ZuluString(),
                'opens_at'  => $opensAt->toIso8601ZuluString(),
            ],
            'live_now'     => $liveNow,
            'join_open'    => $joinOpen,
            'registration' => [
                'mode'     => $mode,
                'price'    => $paid && $course->price !== null ? (float) $course->price : null,
                'currency' => $paid ? ($course->currency ?: null) : null,
                'status'   => $pending ? 'pending' : 'none',
            ],
            'cta'    => $cta,
            'reason_ar' => $guest ? ProgramShareService::VERIFY_TO_LINK_AR : null,
            '_track' => $course->track_id !== null ? (int) $course->track_id : 0,
        ];
    }

    /** @return array<int, true> tracks of the programs the user is actively enrolled in (the only interest data the platform has) */
    private function userTrackIds(User $user): array
    {
        return Course::query()
            ->whereIn('id', Registration::query()->forStudentVerified($user)->activeEnrollment()->whereNotNull('course_id')->select('course_id'))
            ->whereNotNull('track_id')->distinct()->pluck('track_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /** ≤160 characters of plain text: the short description, else the description. */
    private function benefit(Course $course): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($course->short_description ?: $course->description ?: '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($text === '') {
            return null;
        }

        return mb_strlen($text) <= self::BENEFIT_MAX ? $text : rtrim(mb_substr($text, 0, self::BENEFIT_MAX - 1)).'…';
    }

    /** @return Collection<int, Course> */
    private function publicCourses($query): Collection
    {
        return $query->financeApprovedForPublic()->get()
            ->filter(fn (Course $c) => ProgramPublication::isPublished((string) $c->status))->values();
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return ($value instanceof \DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse((string) $value, 'UTC'))
            ->utc()->toIso8601ZuluString();
    }
}
