<?php

namespace App\Services;

use App\Exceptions\EnrollmentUnavailableException;
use App\Models\Course;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Support\ProgramAccess;
use App\Support\ProgramEmailCheck;
use App\Support\ProgramLinks;
use App\Support\ProgramPublication;
use App\Support\ProgramSlug;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The payload behind a program's public share page (`/programs/{slug}` and `/programs/{slug}/sessions/{code}`), and the one rule that
 * decides what the visitor is offered next (`action`).
 *
 * The external meeting link is NEVER part of it (nor of any public payload): it exists only in ProgramJoinService::join().
 *
 * Visibility: published AND finance-approved (free, or approved) is public. Anything else is a 404 for a visitor; a staff member who
 * manages programs may preview it (the action is then «غير متاح» with the reason).
 *
 * action.type, in the order the checks run:
 *   unavailable  not public yet (staff preview), or the program has no scheduled meeting yet
 *   cancelled    the meeting (or every meeting) was cancelled
 *   ended        the meeting (or every meeting) is over
 *   login        a visitor
 *   unavailable  the viewer teaches this program
 *   verify_email the account's email is not verified
 *   pay          a registration waits for payment (wait + reason while a payment is under review)
 *   register     not enrolled and registration is open
 *   closed       not enrolled and registration is closed / full
 *   wait         enrolled, joining not open yet (opens_at) or no meeting link yet
 *   join         enrolled and the window is open
 */
class ProgramShareService
{
    /** The reason given to an unverified account that has an earlier guest registration of its address (share page and dashboard). */
    public const VERIFY_TO_LINK_AR = 'وثّق بريدك الإلكتروني لربط تسجيلك السابق بحسابك';

    /** @var \WeakMap<Course, bool>|null  whether resolve() reached a course through an old slug (never stored on the model itself) */
    private ?\WeakMap $viaAlias = null;

    public function __construct(
        private readonly ProgramJoinService $join,
        private readonly EnrollmentAvailability $availability,
        private readonly CourseAccessEligibilityService $eligibility,
        private readonly LearnerEnrollmentGuard $guard,
        private readonly ProgramOccurrenceService $occurrences,
    ) {
    }

    /**
     * The course behind a public slug (slugs identify a program for a one-session workshop too). An old slug kept as an alias (a
     * link sent before the program was renamed) reaches the same course; the payload then names the canonical slug so the page can
     * replace its address.
     *
     * @return array{0: Course, 1: bool}  the course, and whether it is public (false only for a staff preview)
     */
    public function resolve(string $slug, ?User $viewer): array
    {
        $resolved = ProgramSlug::resolve($slug);
        abort_if($resolved === null, 404);
        [$course, $viaAlias] = $resolved;
        $this->viaAlias ??= new \WeakMap();
        $this->viaAlias[$course] = $viaAlias;

        $public = ProgramPublication::isPublished((string) $course->status)
            && Course::query()->whereKey($course->id)->financeApprovedForPublic()->exists();

        if (! $public && ! ProgramAccess::canManage($viewer)) {
            abort(404);
        }

        return [$course, $public];
    }

    /** @return array<string, mixed> */
    public function build(Course $course, bool $public, ?string $code, ?User $viewer): array
    {
        $occurrences = $this->occurrences->list($course);
        $oneSession  = ProgramAccess::isOneSessionForDisplay($course);

        $focus = null;
        if ($code !== null && $code !== '') {
            $focus = $occurrences->firstWhere('code', $code) ?? abort(404);
        } elseif ($oneSession) {
            $focus = $occurrences->first();
        }

        // by account, and by e-mail only once the e-mail is verified (a legacy unverified account never claims a guest registration)
        $registration = $viewer ? Registration::query()->forStudentVerified($viewer)->where('course_id', $course->id)->latest('id')->first() : null;

        return [
            'program'      => $this->programPayload($course, $oneSession),
            'occurrences'  => $occurrences->map(fn (ProgramOccurrence $o) => $o->toApi())->values()->all(),
            'focus_code'   => $focus?->code,
            'viewer'       => [
                'authenticated'       => $viewer !== null,
                'timezone'            => $viewer?->timezone ?: null,
                'registration_status' => $registration ? $this->statusValue($registration->status) : null,
                'needs_timezone'      => $viewer !== null && ! $viewer->timezone,
            ],
            'action'       => $this->action($course, $public, $occurrences, $focus, $code !== null && $code !== '', $viewer)
                + ['target_code' => $this->targetOf($occurrences, $focus)?->code],
            'registration' => $this->registrationPayload($course, $viewer),
            'links'        => [
                'share_url'   => ProgramLinks::programUrl($course),
                'session_url' => $focus ? ProgramLinks::sessionUrl($course, $focus) : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function programPayload(Course $course, bool $oneSession): array
    {
        $instructor = $course->instructor;

        return [
            'id'              => $course->id,
            'slug'            => $course->slug,
            'canonical_slug'  => $course->slug,
            'via_alias'       => (bool) ($this->viaAlias[$course] ?? false),
            'kind'            => $oneSession ? 'workshop' : 'course',
            'title'           => $course->title,
            'cover_url'       => $this->imageUrl($course->course_image),
            'excerpt'         => $course->short_description ? Str::limit(trim(strip_tags((string) $course->short_description)), 300) : null,
            'instructor_name' => $instructor?->user?->name ?? $instructor?->name,
            'is_free'         => $course->isFree(),
            'price'           => $course->price !== null ? (float) $course->price : null,
            'currency'        => $course->currency ?: null,
        ];
    }

    /** @return array{is_open: bool, seats_left: int|null} */
    private function registrationPayload(Course $course, ?User $viewer): array
    {
        $open = true;
        try {
            $this->availability->assertOpen($course, $viewer?->id);
        } catch (EnrollmentUnavailableException) {
            $open = false;
        }

        $capacity = (int) ($course->capacity ?? 0);

        return [
            'is_open'    => $open,
            'seats_left' => $capacity > 0 ? max(0, $capacity - $this->availability->seatsTaken($course)) : null,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ProgramOccurrence>  $occurrences
     * @return array{type: string, label_ar: string, reason_ar: string|null, href: string|null, opens_at: string|null}
     */
    private function action(Course $course, bool $public, $occurrences, ?ProgramOccurrence $focus, bool $explicitCode, ?User $viewer): array
    {
        if (! $public) {
            return $this->result('unavailable', 'هذا البرنامج غير منشور بعد (معاينة للفريق فقط).');
        }

        if ($occurrences->isEmpty()) {
            return $this->result('unavailable', 'لم يُحدَّد موعد هذا البرنامج بعد.');
        }

        $live = $occurrences->filter(fn (ProgramOccurrence $o) => ! $o->isCancelled());
        $now  = CarbonImmutable::now('UTC');

        $target = $this->targetOf($occurrences, $focus);

        if ($focus !== null && $focus->isCancelled()) {
            return $this->result('cancelled', 'أُلغي هذا اللقاء.');
        }
        if ($live->isEmpty()) {
            return $this->result('cancelled', 'أُلغيت جميع لقاءات هذا البرنامج.');
        }
        if ($target === null || $target->ends_at->lessThan($now)) {
            return $this->result('ended', $explicitCode || $focus !== null ? 'انتهى هذا اللقاء.' : 'انتهت جميع لقاءات هذا البرنامج.');
        }

        if ($viewer === null) {
            return $this->result('login', 'سجّل الدخول للتسجيل في البرنامج أو للانضمام إليه.');
        }

        if ($this->guard->teachesCourse($viewer, $course)) {
            return $this->result('unavailable', 'أنت المدرّب المسؤول عن هذا البرنامج، فلا يمكنك الانضمام إليه كمشارك.');
        }

        // a verified e-mail, or the legacy grace of an account created before e-mail verification existed (ProgramEmailCheck)
        if (! ProgramEmailCheck::passes($viewer)) {
            return $this->result('verify_email', 'وثّق بريدك الإلكتروني أولًا لتتمكن من التسجيل والانضمام.');
        }

        if (! $this->join->hasActiveEnrollment($viewer, $course)) {
            return $this->notEnrolled($course, $viewer);
        }

        $opensAt = $this->join->opensAt($target);
        if ($now->lessThan($opensAt)) {
            return $this->result('wait', 'يفتح الانضمام قبل موعد اللقاء بـ '.$this->join->opensMinutesBefore().' دقائق.', null, $opensAt->toIso8601ZuluString());
        }

        if ($this->join->meetingUrl($target, $course) === null) {
            return $this->result('wait', 'لم يُضَف رابط اللقاء بعد. سيصلك إشعار حين يتوفر.');
        }

        return $this->result('join', null);
    }

    /**
     * The meeting the action is about: the one the link names, else (for a course) the one in progress or the next one. The client sends
     * this `target_code` back to join, so it never decides which meeting is «next» from its own clock.
     *
     * @param  \Illuminate\Support\Collection<int, ProgramOccurrence>  $occurrences
     */
    private function targetOf($occurrences, ?ProgramOccurrence $focus): ?ProgramOccurrence
    {
        if ($focus !== null) {
            return $focus;
        }

        $now = CarbonImmutable::now('UTC');

        return $occurrences->filter(fn (ProgramOccurrence $o) => ! $o->isCancelled())
            ->first(fn (ProgramOccurrence $o) => $o->ends_at->greaterThanOrEqualTo($now));
    }

    /** @return array{type: string, label_ar: string, reason_ar: string|null, href: string|null, opens_at: string|null} */
    private function notEnrolled(Course $course, User $viewer): array
    {
        // the payment states come from the platform's eligibility. An account whose e-mail is NOT verified (the legacy grace,
        // ProgramEmailCheck) reads only its OWN registrations there (by user_id): a guest's registration of an address it has not
        // proven never decides its pay / wait state nor hands it that guest's checkout link. A verified account reads them as before.
        $unverified = $viewer->email_verified_at === null;
        $access = $this->eligibility->forUserAndCourse($viewer, $course, $unverified);

        if (! $access['enrollment_active']) {
            if ($access['payment_under_review'] ?? false) {
                return $this->result('wait', 'دفعتك قيد المراجعة، وسيُفتح لك الانضمام بعد اعتمادها.');
            }

            if (in_array($access['block_reason'], ['payment_pending', 'payment_failed', 'payment_required'], true)) {
                return $this->result('pay', 'أكمل الدفع لتأكيد تسجيلك.', $access['payment_url'] ?? null);
            }
        }

        // an earlier guest registration of this address: registering again is refused as «already registered» (409), and joining
        // needs the registration linked to the account, which only a verified e-mail does: no dead end, ask for the verification
        if ($unverified && Registration::query()->unclaimedGuestOf($viewer)->where('course_id', $course->id)->exists()) {
            return $this->result('verify_email', self::VERIFY_TO_LINK_AR);
        }

        try {
            $this->availability->assertOpen($course, $viewer->id);
        } catch (EnrollmentUnavailableException $e) {
            return $this->result('closed', $e->messageAr);
        }

        return $this->result('register', null);
    }

    /** @return array{type: string, label_ar: string, reason_ar: string|null, href: string|null, opens_at: string|null} */
    private function result(string $type, ?string $reason, ?string $href = null, ?string $opensAt = null): array
    {
        $labels = [
            'login' => 'سجّل الدخول', 'register' => 'سجّل الآن', 'verify_email' => 'وثّق بريدك الإلكتروني', 'pay' => 'أكمل الدفع',
            'wait' => 'بانتظار فتح الانضمام', 'join' => 'انضمام', 'closed' => 'التسجيل مغلق', 'ended' => 'انتهى',
            'unavailable' => 'غير متاح', 'cancelled' => 'ملغى',
        ];

        return ['type' => $type, 'label_ar' => $labels[$type], 'reason_ar' => $reason, 'href' => $href, 'opens_at' => $opensAt];
    }

    private function statusValue(mixed $status): string
    {
        return $status instanceof \BackedEnum ? (string) $status->value : (string) $status;
    }

    private function imageUrl(?string $path): ?string
    {
        return self::coverUrl($path);
    }

    /** The public URL of a program image (the share page's cover), shared with the dashboard cards. */
    public static function coverUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return str_starts_with($path, 'http') ? $path : asset('storage/'.ltrim($path, '/'));
    }
}
