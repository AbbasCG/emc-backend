<?php

namespace App\Services;

use App\Exceptions\ProgramJourneyException;
use App\Models\Course;
use App\Models\LmsSession;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Support\ProgramAccess;
use App\Support\ProgramEmailCheck;
use App\Support\ProgramJoinability;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * «انضمام»: the ONE place that turns an authenticated participant into the external meeting link.
 *
 * The link leaves the server only from join(), after every check below passed, and only to the participant who passed them:
 *   a) signed in with a verified email (or the legacy grace, ProgramEmailCheck)   EMAIL_NOT_VERIFIED
 *   b) an active enrollment of THIS user in the program, and not its instructor (LearnerEnrollmentGuard rule)   NOT_ENROLLED
 *   c) the meeting is not cancelled               CANCELLED
 *   d) inside the window: join_opens_minutes_before minutes before it starts, until it ends                      NOT_YET_OPEN / ENDED
 *   e) a link exists                              NO_LINK
 *
 * A click is recorded as ONE row per (meeting, participant) whose counter grows: «حاولوا الانضمام».
 * Round 4: for a one-session WORKSHOP (ProgramAccess::isOneSession) the accepted join is also the attendance: the participant is recorded
 * present (source `emc`) once and finally, in the same transaction as the attempt (ProgramAttendanceService::recordJoinPresence). For a
 * course the attempt stays a reference only and never touches attendance (the instructor's sheet decides it).
 */
class ProgramJoinService
{
    public function __construct(
        private readonly LearnerEnrollmentGuard $guard,
        private readonly ProgramAttendanceService $attendance,
    ) {
    }

    /** Minutes before a meeting starts that «انضمام» opens. */
    public function opensMinutesBefore(): int
    {
        return max(0, (int) config('program_journey.join_opens_minutes_before', 10));
    }

    public function opensAt(ProgramOccurrence $occurrence): CarbonImmutable
    {
        return CarbonImmutable::instance($occurrence->starts_at)->utc()->subMinutes($this->opensMinutesBefore());
    }

    /**
     * Whether the participant is enrolled with an enrollment that grants access: by account, or by the account's e-mail once that e-mail
     * is VERIFIED (Registration::scopeForStudentVerified). An account passing through the legacy grace (ProgramEmailCheck) only has the
     * registrations that carry its own user_id: it never claims a guest registration of an address it has not proven.
     */
    public function hasActiveEnrollment(User $user, Course $course): bool
    {
        return Registration::query()->forStudentVerified($user)->where('course_id', $course->id)->activeEnrollment()->exists();
    }

    /**
     * The external meeting URL of a meeting, or null: the curriculum session's link, else its legacy live session's, else the program's
     * (the only one a workshop has). Only an http(s) address counts.
     */
    public function meetingUrl(ProgramOccurrence $occurrence, Course $course): ?string
    {
        return self::effectiveUrl(
            $occurrence->courseSession?->meeting_link,
            $occurrence->lms_session_id !== null ? LmsSession::query()->whereKey($occurrence->lms_session_id)->value('meeting_url') : null,
            $course->meeting_link,
        );
    }

    /**
     * The rule of meetingUrl() over candidates already read (the curriculum session's link, the legacy live session's, the program's, in
     * that order): the first http(s) address. Lets a list (the programs manager dashboard) check many meetings with grouped queries.
     */
    public static function effectiveUrl(mixed ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $url = trim((string) $candidate);
            if ($url !== '' && preg_match('#^https?://#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false) {
                return $url;
            }
        }

        return null;
    }

    /**
     * The meeting a join targets: the one named by `$code`, or, without a code, the single meeting of a one-session program.
     *
     * @throws ProgramJourneyException  SESSION_REQUIRED when a multi-meeting course is joined without saying which meeting
     */
    public function resolveOccurrence(Course $course, ?string $code): ProgramOccurrence
    {
        if ($code !== null && $code !== '') {
            return ProgramOccurrence::query()->where('course_id', $course->id)->where('code', $code)->firstOrFail();
        }

        if (! ProgramAccess::isOneSessionForDisplay($course)) {
            throw new ProgramJourneyException('SESSION_REQUIRED', 'اختر اللقاء الذي تريد الانضمام إليه.', 422);
        }

        return ProgramOccurrence::query()->where('course_id', $course->id)->orderBy('sequence')->firstOrFail();
    }

    /**
     * EVERY join check, evaluated together, in the order join() reports them (join() throws the first; the dashboard join card reads all
     * of them, so the card and join can never disagree):
     *   EMAIL_NOT_VERIFIED, NOT_ENROLLED (no active enrollment / its instructor), NOT_AVAILABLE (hidden session) or NOT_ENROLLED (another
     *   class group), CANCELLED, ENDED or NOT_YET_OPEN, NO_LINK.
     * Pure read: records nothing.
     */
    public function joinability(User $user, Course $course, ProgramOccurrence $occurrence, ?CarbonImmutable $now = null): ProgramJoinability
    {
        $now ??= CarbonImmutable::now('UTC');
        $failures = [];

        // a verified e-mail, or the legacy grace of an account created before e-mail verification existed (ProgramEmailCheck)
        if (! ProgramEmailCheck::passes($user)) {
            $failures[] = new ProgramJourneyException('EMAIL_NOT_VERIFIED', 'وثّق بريدك الإلكتروني أولًا ثم عد للانضمام.', 403);
        }

        if (! $this->hasActiveEnrollment($user, $course) || $this->guard->teachesCourse($user, $course)) {
            $failures[] = new ProgramJourneyException('NOT_ENROLLED', 'لا يوجد تسجيل فعّال لحسابك في هذا البرنامج. سجّل أولًا ثم عد للانضمام.', 403);
        }

        // a meeting that is not for everybody enrolled stays closed to the others: a hidden curriculum session, and a class-scoped one for
        // a participant who is not an active member of that class (the old live-session payload enforced this; the shared join path must too)
        $session = $occurrence->courseSession;
        if ($session !== null) {
            if ($session->is_visible === false) {
                $failures[] = new ProgramJourneyException('NOT_AVAILABLE', 'هذا اللقاء غير متاح حاليًا.', 404);
            } elseif ($session->class_group_id !== null && ! \App\Models\ClassGroupStudent::query()->where('class_group_id', $session->class_group_id)->where('user_id', $user->id)->whereIn('status', \App\Models\ClassGroupStudent::ACTIVE_STATUSES)->exists()) {
                $failures[] = new ProgramJourneyException('NOT_ENROLLED', 'هذا اللقاء مخصّص لصف آخر.', 403);
            }
        }

        if ($occurrence->isCancelled()) {
            $failures[] = new ProgramJourneyException('CANCELLED', 'أُلغي هذا اللقاء.', 409);
        }

        $opensAt = $this->opensAt($occurrence);
        if ($now->greaterThan($occurrence->ends_at)) {
            $failures[] = new ProgramJourneyException('ENDED', 'انتهى هذا اللقاء، ولم يعد الانضمام متاحًا.', 409);
        } elseif ($now->lessThan($opensAt)) {
            $failures[] = new ProgramJourneyException(
                'NOT_YET_OPEN',
                'لم يفتح الانضمام بعد، يفتح قبل موعد اللقاء بـ '.$this->opensMinutesBefore().' دقائق.',
                409,
                ['opens_at' => $opensAt->toIso8601ZuluString()],
            );
        }

        $url = $this->meetingUrl($occurrence, $course);
        if ($url === null) {
            $failures[] = new ProgramJourneyException('NO_LINK', 'لم يُضَف رابط اللقاء بعد. سيصلك إشعار حين يتوفر، أو تواصل مع فريق البرامج.', 409);
        }

        return new ProgramJoinability($failures, $url, $opensAt);
    }

    /**
     * @return string  the external meeting URL
     *
     * @throws ProgramJourneyException  the first failed check of joinability()
     */
    public function join(User $user, Course $course, ProgramOccurrence $occurrence): string
    {
        $now   = CarbonImmutable::now('UTC');
        $check = $this->joinability($user, $course, $occurrence, $now);
        if (! $check->allowed()) {
            throw $check->first();
        }
        $url = (string) $check->url;

        $workshop = ProgramAccess::isOneSession($course);

        DB::transaction(function () use ($occurrence, $user, $now, $workshop) {
            $this->recordAttempt($occurrence, $user, $now);

            if ($workshop) {
                // the first ACCEPTED join is the attendance time (an attempt row exists only for accepted joins)
                $firstAt = ProgramJoinAttempt::query()->where('occurrence_id', $occurrence->id)->where('user_id', $user->id)->value('first_attempt_at');
                $this->attendance->recordJoinPresence($occurrence, $user, $firstAt !== null ? CarbonImmutable::parse($firstAt, 'UTC') : $now);
            }
        }, 3);   // a deadlock between two simultaneous first clicks (gap locks of the two unique keys) is retried, never surfaced

        return $url;
    }

    /**
     * One row per (meeting, participant): the first click inserts it, every later click only moves `last_attempt_at` and adds 1 to the
     * counter, in a single UPDATE (so two simultaneous clicks both count and neither is lost).
     */
    private function recordAttempt(ProgramOccurrence $occurrence, User $user, CarbonImmutable $at): void
    {
        $bump = fn () => ProgramJoinAttempt::query()
            ->where('occurrence_id', $occurrence->id)
            ->where('user_id', $user->id)
            ->update(['attempts_count' => DB::raw('attempts_count + 1'), 'last_attempt_at' => $at, 'updated_at' => $at]);

        if ($bump() > 0) {
            return;
        }

        try {
            ProgramJoinAttempt::query()->create([
                'occurrence_id' => $occurrence->id, 'user_id' => $user->id,
                'first_attempt_at' => $at, 'last_attempt_at' => $at, 'attempts_count' => 1,
            ]);
        } catch (UniqueConstraintViolationException) {
            $bump();   // a concurrent click inserted the row between our UPDATE and INSERT
        }
    }
}
