<?php

namespace App\Services;

use App\Exceptions\EvaluationLedgerDuplicate;
use App\Mail\ProgramEvaluationInviteMail;
use App\Models\Course;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationControl;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationTemplate;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Support\CourseDisplay;
use App\Support\InstructorInvitationMailData;
use App\Support\ProgramAccess;
use App\Support\ProgramEvaluationQuestions;
use App\Support\ProgramLinks;
use App\Support\ProgramPublication;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The SENDING side of the post-program evaluation (the public form is ProgramEvaluationAnswerService).
 *
 * Everything is decided from the CURRENT data at the moment the command runs, never from a flag stored earlier:
 *   - the program is still published (`published` or the legacy `active`, see ProgramPublication; a postponed program has a LATER
 *     schedule, so its last meeting is in the future; an unpublished, archived, cancelled or deleted one is skipped; a cancelled meeting
 *     does not count, neither as «the last meeting» nor among the sheets that must be approved),
 *   - its LAST non-cancelled meeting ended at least `evaluation_delay_minutes` ago,
 *   - a COURSE: EVERY non-cancelled meeting has a confirmed (approved) attendance sheet (a confirmation that arrives late simply makes
 *     the next run send),
 *   - who gets it: a participant confirmed present / late in at least one meeting (the new program_attendances rows only; a join
 *     attempt or a registration alone is not attendance).
 * A WORKSHOP (round 4) has exactly one meeting and NO sheet approval: its attendance is recorded present by the accepted join itself
 * (source `emc`), so the rule reads «that meeting ended 30 minutes ago» and the recipients are the participants recorded present.
 *
 * One invitation per participant per program (UNIQUE course_id + user_id). It is created in a transaction together with its ledger row
 * and mail; a concurrent run that loses the race gets the unique violation and sends nothing. The program and the participant are
 * RE-CHECKED inside that transaction, right before the row is written: a program cancelled, unpublished or deleted between the candidate
 * query and the issue, or a participant whose registration ended, gets nothing.
 *
 * NO RETROACTIVE INVITATIONS. When the program journey is switched on, programs that already finished must not suddenly mail everyone
 * who ever attended. A meeting only counts toward «program ended -> send the evaluation» if its program_occurrences row was created
 * BEFORE the meeting ended (`created_at < ends_at`): rows backfilled from the legacy schedule are created after the meetings they
 * describe, so a backfilled past program is never evaluated, while a program the journey knew about in advance is. The rule is read on
 * the program's LAST meeting (the one that decides «the program ended»), see endedLive(). A program whose attendance exists only in the
 * legacy `attendances` table has no program_attendances rows and is not a candidate either.
 *
 * The recipient's email choice is respected without consuming the invitation wrongly: the central pause (or a central default of off)
 * only DELAYS (nothing is written, every later run tries again once it is lifted); a personal opt-out is recorded once as a `skipped`
 * ledger row and that person is never tried again.
 *
 * ROUND 6: each program has its own evaluation control (ProgramEvaluationControlService): a program whose evaluation is paused, cancelled
 * or expired gets no new invitation (checked by candidateCourseIds(), issuability() and again inside the locked issue transaction, and by
 * SendLoggedEmailJob right before the mail leaves). The agreed schedule above is unchanged: an admin «open» never sends earlier. The
 * first issued invitation stamps the program's first opening (the start of the 7 / 30 day validity). A mail withheld at send time
 * because the program was PAUSED is sent again, once, after it is reopened (resendWithheld()).
 */
class ProgramEvaluationService
{
    public const TYPE = 'program_evaluation_invite';

    /** What one issue attempt did. */
    public const ISSUED        = 'issued';
    public const DUPLICATE     = 'duplicate';      // already invited / another run won / the ledger already holds the message
    public const DELAYED       = 'delayed';        // the central pause: nothing written, retried on a later run
    public const OPTED_OUT     = 'opted_out';      // the person's own choice: recorded as a skipped ledger row, never retried
    public const NOT_ELIGIBLE  = 'not_eligible';   // the program no longer qualifies (cancelled, unpublished, deleted, postponed...)
    public const NOT_QUALIFIED = 'not_qualified';  // the participant no longer qualifies (attendance changed, registration ended)

    /** @return 'workshop'|'course' */
    public static function kindOf(Course $course): string
    {
        return CourseDisplay::isOneSession($course->program_type, $course->session_format) ? 'workshop' : 'course';
    }

    public static function delayMinutes(): int
    {
        return max(0, (int) config('program_journey.evaluation_delay_minutes', 30));
    }

    public static function expiresDays(): int
    {
        return max(1, (int) config('program_journey.evaluation_expires_days', 30));
    }

    /**
     * Why a program can no longer be evaluated at all (null = it still can): deleted | cancelled | not_published. «Cancelled» is the
     * legacy `cancelled` status, or every meeting cancelled; a program with no meeting rows yet is not «cancelled».
     */
    public static function unavailableReason(?Course $course): ?string
    {
        if ($course === null || $course->trashed()) {
            return 'deleted';
        }
        if (strtolower(trim((string) $course->status)) === 'cancelled') {
            return 'cancelled';
        }
        if (! ProgramPublication::isPublished((string) $course->status)) {
            return 'not_published';
        }

        $meetings = ProgramOccurrence::query()->where('course_id', $course->id);
        if ((clone $meetings)->exists() && ! (clone $meetings)->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)->exists()) {
            return 'cancelled';
        }

        return null;
    }

    /**
     * Is this program ready for its evaluation RIGHT NOW? Reasons when not: deleted | cancelled | not_published | no_meetings | not_ended | sheets_pending.
     * This is the pure publication / schedule / sheets verdict; issuability() adds the «no retroactive invitation» rule.
     *
     * @return array{eligible: bool, reason: ?string, last_end: ?CarbonInterface}
     */
    public function eligibility(Course $course, ?CarbonInterface $now = null): array
    {
        $now ??= now();

        $blocked = self::unavailableReason($course);
        if ($blocked !== null) {
            return $this->verdict(false, $blocked);
        }

        $occurrences = ProgramOccurrence::query()
            ->where('course_id', $course->id)
            ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->get(['id', 'ends_at', 'course_session_id', 'lms_session_id']);

        if ($occurrences->isEmpty()) {
            return $this->verdict(false, 'no_meetings');
        }

        $lastEnd = $occurrences->max('ends_at');
        if ($lastEnd === null || $lastEnd->clone()->addMinutes(self::delayMinutes())->greaterThan($now)) {
            return $this->verdict(false, 'not_ended', $lastEnd);
        }

        // a workshop's attendance is automatic and final (the accepted join): there is no sheet to wait for
        if (ProgramAccess::isOneSession($course)) {
            return $this->verdict(true, null, $lastEnd);
        }

        $approvedIds = ProgramAttendanceSheet::query()
            ->whereIn('occurrence_id', $occurrences->pluck('id'))
            ->where('status', ProgramAttendanceSheet::APPROVED)
            ->pluck('occurrence_id')->map(fn ($id) => (int) $id)->all();

        // rollout: a meeting whose attendance was saved (and so locked) on the LEGACY instructor screen before the sheets existed counts as approved
        $legacyLocked = $this->legacyLockedOccurrenceIds($occurrences->reject(fn (ProgramOccurrence $o) => in_array((int) $o->id, $approvedIds, true)));

        if (count($approvedIds) + count($legacyLocked) < $occurrences->count()) {
            return $this->verdict(false, 'sheets_pending', $lastEnd);
        }

        return $this->verdict(true, null, $lastEnd);
    }

    /**
     * Was the program's LAST (non-cancelled) meeting known to the journey BEFORE it ended? False for a meeting backfilled after the
     * fact: that program finished before the evaluation existed and is never evaluated retroactively.
     */
    public function endedLive(Course $course): bool
    {
        $live = ProgramOccurrence::query()->where('course_id', $course->id)->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)->get(['ends_at', 'created_at']);
        $lastEnd = $live->max('ends_at');
        if ($lastEnd === null) {
            return false;
        }

        return $live->contains(fn (ProgramOccurrence $o) => $o->ends_at->equalTo($lastEnd) && $o->created_at !== null && $o->created_at->lessThan($o->ends_at));
    }

    /**
     * eligibility() plus the no-retroactive rule and (round 6) the program's evaluation control. Extra reasons: `retroactive`,
     * `evaluation_paused` | `evaluation_cancelled` | `evaluation_expired` (judged first). This is what the command and issue() obey.
     *
     * @return array{eligible: bool, reason: ?string, last_end: ?CarbonInterface}
     */
    public function issuability(Course $course, ?CarbonInterface $now = null, ?ProgramEvaluationControl $control = null): array
    {
        $now ??= now();

        // round 6: the program's own evaluation control comes first (paused / cancelled / expired: nothing is issued)
        $block = $this->controls()->blockReason($control ?? $this->controls()->find((int) $course->id), $now);
        if ($block !== null) {
            return $this->verdict(false, $block);
        }

        $verdict = $this->eligibility($course, $now);
        if ($verdict['eligible'] && ! $this->endedLive($course)) {
            return $this->verdict(false, 'retroactive', $verdict['last_end']);
        }

        return $verdict;
    }

    /**
     * Does this person still qualify? Confirmed present / late in at least one non-cancelled meeting (the sheet rows, or the legacy
     * attendance of a meeting that has no sheet rows at all), AND not holding only registrations that ended (a person with no
     * registration row at all, like a walk-in the instructor confirmed, still qualifies).
     *
     * It reads the attendance as it is NOW: a confirmed course sheet corrected after its «تم تسجيل حضورك» notice (present -> absent)
     * makes the person stop qualifying (inspect `not_eligible`, submit 403 NOT_ELIGIBLE). The earlier notice is history: it stays in
     * the record as it was sent, is never deleted or rewritten, and the correction sends no new notice.
     */
    public function stillQualifies(Course $course, User $user): bool
    {
        $occurrences = ProgramOccurrence::query()->where('course_id', $course->id)->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED);

        // a WORKSHOP qualifies only through the accepted join (present + source emc): no manual row, no legacy fallback
        if (ProgramAccess::isOneSession($course)) {
            return ProgramAttendance::query()
                ->where('user_id', $user->id)->where('status', ProgramAttendance::PRESENT)->where('source', ProgramAttendance::SOURCE_EMC)
                ->whereIn('occurrence_id', (clone $occurrences)->select('id'))->exists()
                && $this->registrationAllows($course, $user);
        }

        $attended = ProgramAttendance::query()
            ->where('user_id', $user->id)->whereIn('status', ProgramAttendance::ATTENDED)
            ->whereIn('occurrence_id', (clone $occurrences)->select('id'))->exists();

        if (! $attended) {
            $legacySessions = (clone $occurrences)->whereNotNull('course_session_id')->whereNotIn('id', ProgramAttendance::query()->select('occurrence_id'))->pluck('course_session_id');
            $attended = $legacySessions->isNotEmpty()
                && \App\Models\Attendance::query()->whereIn('course_session_id', $legacySessions)->where('user_id', $user->id)->whereIn('status', ProgramAttendance::ATTENDED)->exists();
        }
        if (! $attended) {
            return false;
        }

        return $this->registrationAllows($course, $user);
    }

    /**
     * No registration row at all (a walk-in the instructor confirmed) or at least one that is still active; never only ended ones.
     * Read by account, and by e-mail only once the e-mail is verified (scopeForStudentVerified): an account present through the legacy
     * grace (ProgramEmailCheck) is judged on its own registrations, never on a guest's registration of an address it has not proven.
     * So an unverified account whose only same-e-mail row is a CANCELLED guest registration counts as a walk-in here: it still
     * qualifies only through a confirmed present / late attendance row of its own (stillQualifies checks that first).
     */
    private function registrationAllows(Course $course, User $user): bool
    {
        $registrations = Registration::query()->forStudentVerified($user)->where('course_id', $course->id);

        return ! (clone $registrations)->exists() || (clone $registrations)->activeEnrollment()->exists();
    }

    /**
     * Of these meetings, the ids whose legacy session (curriculum or live) holds an attendance lock.
     *
     * @param  \Illuminate\Support\Collection<int, ProgramOccurrence>  $occurrences
     * @return list<int>
     */
    private function legacyLockedOccurrenceIds($occurrences): array
    {
        if ($occurrences->isEmpty()) {
            return [];
        }

        $byCourseSession = $occurrences->filter(fn (ProgramOccurrence $o) => $o->course_session_id !== null)->mapWithKeys(fn (ProgramOccurrence $o) => [(int) $o->course_session_id => (int) $o->id]);
        $byLmsSession    = $occurrences->filter(fn (ProgramOccurrence $o) => $o->lms_session_id !== null)->mapWithKeys(fn (ProgramOccurrence $o) => [(int) $o->lms_session_id => (int) $o->id]);

        $locks = \App\Models\AttendanceLock::query()
            ->where(function ($q) use ($byCourseSession, $byLmsSession) {
                $q->whereIn('course_session_id', $byCourseSession->keys()->all())->orWhereIn('session_id', $byLmsSession->keys()->all());
            })
            ->get(['course_session_id', 'session_id']);

        $ids = [];
        foreach ($locks as $lock) {
            if ($lock->course_session_id !== null && $byCourseSession->has((int) $lock->course_session_id)) {
                $ids[] = $byCourseSession[(int) $lock->course_session_id];
            }
            if ($lock->session_id !== null && $byLmsSession->has((int) $lock->session_id)) {
                $ids[] = $byLmsSession[(int) $lock->session_id];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Users confirmed present / late in at least one non-cancelled meeting of the program who have no invitation yet.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public function pendingRecipients(Course $course)
    {
        $workshop = ProgramAccess::isOneSession($course);

        $ids = ProgramAttendance::query()
            // a workshop: only the participants its accepted join recorded (present + emc); a course: present | late
            ->when($workshop, fn ($q) => $q->where('status', ProgramAttendance::PRESENT)->where('source', ProgramAttendance::SOURCE_EMC))
            ->when(! $workshop, fn ($q) => $q->whereIn('status', ProgramAttendance::ATTENDED))
            ->whereIn('occurrence_id', function ($q) use ($course) {
                $q->select('id')->from('program_occurrences')
                    ->where('course_id', $course->id)
                    ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED);
            })
            ->whereNotIn('user_id', function ($q) use ($course) {
                $q->select('user_id')->from('program_evaluation_invitations')->where('course_id', $course->id);
            })
            ->whereNotIn('user_id', $this->optedOutUserIds($course))
            ->distinct()
            ->pluck('user_id');

        // meetings that finished before the sheets existed still hold their attendance in the legacy table (courses only)
        $legacy = $workshop ? collect() : ProgramOccurrence::query()
            ->where('course_id', $course->id)
            ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->whereNotNull('course_session_id')
            ->whereNotIn('id', ProgramAttendance::query()->select('occurrence_id'))
            ->pluck('course_session_id');
        if ($legacy->isNotEmpty()) {
            $already = ProgramEvaluationInvitation::query()->where('course_id', $course->id)->pluck('user_id')->merge($this->optedOutUserIds($course)->all());
            $ids = $ids->merge(
                \App\Models\Attendance::query()->whereIn('course_session_id', $legacy)->whereIn('status', ProgramAttendance::ATTENDED)
                    ->whereNotIn('user_id', $already)->distinct()->pluck('user_id'),
            )->unique()->values();
        }

        return User::query()->whereIn('id', $ids)->orderBy('id')->get()
            ->filter(fn (User $u) => $this->registrationAllows($course, $u))->values();
    }

    /**
     * People whose invitation was recorded as `skipped` (their own email choice): they are not tried again.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function optedOutUserIds(Course $course)
    {
        return ProgramNotification::query()
            ->where('type', self::TYPE)->where('course_id', $course->id)->where('status', ProgramNotification::SKIPPED)
            ->whereNotNull('recipient_user_id')->pluck('recipient_user_id');
    }

    /**
     * Programs whose last (non-cancelled) meeting ended long enough ago, was known to the journey BEFORE it ended (no retroactive
     * invitations), that still have a confirmed participant without an invitation, AND whose evaluation control does not block them
     * (paused / cancelled / expired). A diagnostic view of «what would be invited now»: run() itself walks pendingCourseIds() so it can
     * REPORT the blocked programs with their reason, and re-checks issuability() per program from the current data.
     *
     * @return list<int>
     */
    public function candidateCourseIds(?int $onlyCourse = null, ?CarbonInterface $now = null): array
    {
        $now ??= now();

        // round 6: a program whose evaluation is paused, cancelled or expired is not a candidate (run() reports it as skipped)
        return array_values(array_filter(
            $this->pendingCourseIds($onlyCourse, $now, live: true),
            fn (int $id) => $this->controls()->blockReason($this->controls()->find($id), $now) === null,
        ));
    }

    /**
     * How many published programs would be candidates but for the no-retroactive rule (their last meeting was backfilled after it
     * ended). Reported by the command, so «why did nothing go out for the old programs» has an answer.
     */
    public function retroactiveCourseCount(?int $onlyCourse = null, ?CarbonInterface $now = null): int
    {
        $ids = $this->pendingCourseIds($onlyCourse, $now ?? now(), live: false);
        if ($ids === []) {
            return 0;
        }

        return Course::query()->whereIn('id', $ids)->whereIn('status', ProgramPublication::PUBLISHED_STATUSES)->count();
    }

    /**
     * @return list<int>
     */
    private function pendingCourseIds(?int $onlyCourse, CarbonInterface $now, bool $live): array
    {
        $cutoff = $now->clone()->utc()->subMinutes(self::delayMinutes())->format('Y-m-d H:i:s');

        // «live»: the latest end among the meetings that existed BEFORE they ended is the program's latest end
        $liveLast = 'MAX(CASE WHEN created_at < ends_at THEN ends_at END)';

        $ended = ProgramOccurrence::query()
            ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->when($onlyCourse, fn ($q) => $q->where('course_id', $onlyCourse))
            ->groupBy('course_id')
            ->havingRaw('MAX(ends_at) <= ?', [$cutoff])
            ->havingRaw($live ? "{$liveLast} = MAX(ends_at)" : "({$liveLast} IS NULL OR {$liveLast} <> MAX(ends_at))")
            ->pluck('course_id');

        if ($ended->isEmpty()) {
            return [];
        }

        // a workshop is a candidate only through a row its accepted join wrote (present + emc), so an old workshop is never mailed
        $workshops = ProgramAccess::oneSessionCourseIds($ended->all());

        return DB::table('program_attendances as a')
            ->join('program_occurrences as o', 'o.id', '=', 'a.occurrence_id')
            ->whereIn('o.course_id', $ended)
            ->where('o.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->whereIn('a.status', ProgramAttendance::ATTENDED)
            ->where(function ($q) use ($workshops) {
                $q->whereNotIn('o.course_id', $workshops)
                    ->orWhere(fn ($w) => $w->where('a.status', ProgramAttendance::PRESENT)->where('a.source', ProgramAttendance::SOURCE_EMC));
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('program_evaluation_invitations as i')
                    ->whereColumn('i.course_id', 'o.course_id')
                    ->whereColumn('i.user_id', 'a.user_id');
            })
            ->whereNotExists(function ($q) {
                // a person who opted out is settled for good (their `skipped` ledger row), so they do not keep the program a candidate
                $q->select(DB::raw(1))->from('program_notifications as n')
                    ->where('n.type', self::TYPE)->where('n.status', ProgramNotification::SKIPPED)
                    ->whereColumn('n.course_id', 'o.course_id')
                    ->whereColumn('n.recipient_user_id', 'a.user_id');
            })
            ->distinct()
            ->orderBy('o.course_id')
            ->pluck('o.course_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * One pass of the command.
     *
     * @return array{courses: int, eligible: int, skipped: array<int, string>, sent: int, duplicates: int, failed: int, recipients: int, delayed: int, opted_out: int, dropped: int, retroactive: int, resent: int, would_resend: int, withheld_waiting: int, withheld_final: int}
     */
    public function run(?int $onlyCourse = null, bool $dryRun = false, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $stats = ['courses' => 0, 'eligible' => 0, 'skipped' => [], 'sent' => 0, 'duplicates' => 0, 'failed' => 0, 'recipients' => 0,
            'delayed' => 0, 'opted_out' => 0, 'dropped' => 0, 'retroactive' => $this->retroactiveCourseCount($onlyCourse, $now),
            'resent' => 0, 'would_resend' => 0, 'withheld_waiting' => 0, 'withheld_final' => 0];

        // every program with someone still to invite; one whose evaluation control blocks it is skipped by issuability() with the
        // reason (evaluation_paused | evaluation_cancelled | evaluation_expired), in a dry run too, and gets nothing
        foreach ($this->pendingCourseIds($onlyCourse, $now, live: true) as $courseId) {
            $course = Course::withTrashed()->find($courseId);
            if (! $course) {
                continue;
            }
            $stats['courses']++;

            // re-read from the CURRENT schedule / status / sheets: a program that moved, was cancelled or lost approval since is skipped
            $verdict = $this->issuability($course, $now);
            if (! $verdict['eligible']) {
                $stats['skipped'][$courseId] = (string) $verdict['reason'];

                continue;
            }
            $stats['eligible']++;

            $recipients = $this->pendingRecipients($course);
            $stats['recipients'] += $recipients->count();
            if ($dryRun) {
                continue;
            }

            $template = ProgramEvaluationTemplate::current(self::kindOf($course));
            foreach ($recipients as $user) {
                try {
                    match ($this->issueOutcome($course, $user, $template, $now)) {
                        self::ISSUED    => $stats['sent']++,
                        self::DELAYED   => $stats['delayed']++,
                        self::OPTED_OUT => $stats['opted_out']++,
                        self::NOT_ELIGIBLE, self::NOT_QUALIFIED => $stats['dropped']++,
                        default         => $stats['duplicates']++,
                    };
                } catch (Throwable $e) {
                    $stats['failed']++;
                    Log::error('program.evaluation.send_failed', ['course_id' => $course->id, 'user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }

        $this->resendWithheld($onlyCourse, $dryRun, $now, $stats);

        return $stats;
    }

    /**
     * Mails withheld at SEND time because the program was PAUSED (SendLoggedEmailJob → ProgramEvaluationControlService::withhold) are
     * sent again once the program is no longer blocked: exactly ONE new working mail per withheld invitation (reissueOutcome()). A mail
     * withheld because the program was cancelled / expired or the person stopped qualifying is final and is never re-sent.
     *
     * @param  array<string, mixed>  $stats
     */
    private function resendWithheld(?int $onlyCourse, bool $dryRun, CarbonInterface $now, array &$stats): void
    {
        $withheld = ProgramEvaluationInvitation::query()
            ->where('mail_withheld_reason', ProgramEvaluationControlService::BLOCK_PAUSED)
            ->whereNull('answered_at')
            ->when($onlyCourse, fn ($q) => $q->where('course_id', $onlyCourse))
            ->orderBy('id')
            ->get(['id', 'course_id']);

        foreach ($withheld->groupBy('course_id') as $courseId => $rows) {
            $block = $this->controls()->blockReason($this->controls()->find((int) $courseId), $now);
            if ($block === ProgramEvaluationControlService::BLOCK_PAUSED) {
                $stats['withheld_waiting'] += $rows->count();   // still paused: waits for the reopen, nothing leaves

                continue;
            }
            // cancelled / expired since, or the program is no longer published / was deleted: FINAL, never waits forever
            $final = $block ?? (self::unavailableReason(Course::withTrashed()->find((int) $courseId)) !== null ? ProgramEvaluationControlService::PROGRAM_UNAVAILABLE : null);
            if ($final !== null) {
                $stats['withheld_final'] += $rows->count();
                if (! $dryRun) {
                    ProgramEvaluationInvitation::query()->whereIn('id', $rows->pluck('id'))->whereNull('answered_at')
                        ->where('mail_withheld_reason', ProgramEvaluationControlService::BLOCK_PAUSED)
                        ->update(['mail_withheld_reason' => $final]);
                }

                continue;
            }
            if ($dryRun) {
                $stats['would_resend'] += $rows->count();

                continue;
            }

            foreach ($rows as $row) {
                try {
                    match ($this->reissueOutcome((int) $row->id, $now)) {
                        self::ISSUED    => $stats['resent']++,
                        self::DELAYED   => $stats['delayed']++,
                        self::OPTED_OUT => $stats['opted_out']++,
                        self::NOT_ELIGIBLE, self::NOT_QUALIFIED => $stats['dropped']++,
                        default         => $stats['duplicates']++,
                    };
                } catch (Throwable $e) {
                    $stats['failed']++;
                    Log::error('program.evaluation.resend_failed', ['invitation_id' => $row->id, 'error' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * ONE new working mail for an invitation whose mail was withheld because the program was paused. Inside one transaction that locks
     * the invitation row (and the program's control row): only an unanswered invitation still marked `evaluation_paused` is taken, so of
     * two concurrent runs exactly one re-sends; the token is ROTATED (the withheld link never reached anyone, and the old queued mail can
     * never work), the invitation row stays the same (no second invitation, the frozen questions are kept), `mail_round` goes up, and the
     * mail goes through the ledger under its own key `evaluation:{course}:{user}:r{round}` (a second attempt for the same round finds
     * the ledger row and sends nothing; the transaction is rolled back). The central email pause only DELAYS (nothing written).
     *
     * @return 'issued'|'duplicate'|'delayed'|'opted_out'|'not_eligible'|'not_qualified'
     */
    public function reissueOutcome(int $invitationId, ?CarbonInterface $now = null): string
    {
        $now ??= now();
        $token = Str::random(48);

        try {
            return (string) DB::transaction(function () use ($invitationId, $now, $token) {
                $invitation = ProgramEvaluationInvitation::query()->whereKey($invitationId)->lockForUpdate()->first();
                if ($invitation === null || $invitation->answered_at !== null
                    || $invitation->mail_withheld_reason !== ProgramEvaluationControlService::BLOCK_PAUSED) {
                    return self::DUPLICATE;   // answered, or another run re-sent it already
                }

                $course  = Course::withTrashed()->whereKey($invitation->course_id)->lockForUpdate()->first();
                $control = $this->controls()->lockFor((int) $invitation->course_id);
                $block   = $this->controls()->blockReason($control, $now);
                if ($block === ProgramEvaluationControlService::BLOCK_PAUSED) {
                    return self::NOT_ELIGIBLE;   // paused again: stays withheld for the next reopen
                }
                $final = $block ?? (self::unavailableReason($course) !== null ? ProgramEvaluationControlService::PROGRAM_UNAVAILABLE : null);
                if ($final !== null) {
                    // cancelled / expired since, or unpublished / deleted: final, recorded as such
                    $invitation->forceFill(['mail_withheld_reason' => $final])->save();

                    return self::NOT_ELIGIBLE;
                }

                $user = User::query()->find($invitation->user_id);
                if ($user === null || ! $this->stillQualifies($course, $user)) {
                    $invitation->forceFill(['mail_withheld_reason' => ProgramEvaluationControlService::NOT_ELIGIBLE])->save();

                    return self::NOT_QUALIFIED;
                }

                $decision = EmailDeliveryPolicy::decide(self::TYPE, $user);
                if (! $decision['send']) {
                    if (in_array($decision['source'], [EmailDeliveryPolicy::SOURCE_PAUSED, EmailDeliveryPolicy::SOURCE_DEFAULT_OFF], true)) {
                        return self::DELAYED;
                    }
                    $invitation->forceFill(['mail_withheld_reason' => mb_substr((string) $decision['source'], 0, 24)])->save();

                    return self::OPTED_OUT;
                }

                $round     = max(1, (int) $invitation->mail_round) + 1;
                $expiresAt = $this->controls()->expiresOf($control);
                $invitation->forceFill([
                    'token_hash'           => ProgramEvaluationInvitation::hashToken($token),
                    'mail_round'           => $round,
                    'mail_withheld_at'     => null,
                    'mail_withheld_reason' => null,
                    'expires_at'           => $expiresAt,
                ])->save();

                $row = $this->sendMail($course, $user, self::kindOf($course), $token, $expiresAt, $invitation, ':r'.$round);
                if ($row === null) {
                    throw new EvaluationLedgerDuplicate();
                }

                return self::ISSUED;
            });
        } catch (EvaluationLedgerDuplicate) {
            return self::DUPLICATE;
        }
    }

    /**
     * Create the invitation of ONE participant and send its mail. Returns true only when THIS call created it (and so sent the mail).
     * See issueOutcome() for the reason behind a false.
     */
    public function issue(Course $course, User $user, ?ProgramEvaluationTemplate $template = null, ?CarbonInterface $now = null): bool
    {
        return $this->issueOutcome($course, $user, $template, $now) === self::ISSUED;
    }

    /**
     * One attempt, decided from the CURRENT data inside the transaction that writes the invitation (the program is re-read, locked and
     * re-judged, so a program cancelled / unpublished / deleted / postponed after the candidate query gets nothing):
     *   ISSUED         the invitation, its ledger row and its mail were created together
     *   DUPLICATE      already invited, a concurrent run won the unique key, or the ledger already holds this exact message
     *   NOT_ELIGIBLE   the program no longer qualifies (issuability())
     *   NOT_QUALIFIED  the person no longer qualifies (attendance changed, registration ended)
     *   DELAYED        the central pause (or a central default of off): nothing is written, a later run tries again
     *   OPTED_OUT      the person's own choice: one `skipped` ledger row, no invitation, never retried
     *
     * @return 'issued'|'duplicate'|'delayed'|'opted_out'|'not_eligible'|'not_qualified'
     */
    public function issueOutcome(Course $course, User $user, ?ProgramEvaluationTemplate $template = null, ?CarbonInterface $now = null): string
    {
        $now ??= now();

        if (ProgramEvaluationInvitation::query()->where('course_id', $course->id)->where('user_id', $user->id)->exists()) {
            return self::DUPLICATE;
        }

        $token = Str::random(48);

        try {
            return (string) DB::transaction(function () use ($course, $user, $template, $token, $now) {
                // the program as it is NOW (the caller's copy may be minutes old), locked against a concurrent edit
                $current = Course::withTrashed()->whereKey($course->id)->lockForUpdate()->first();
                if ($current === null) {
                    return self::NOT_ELIGIBLE;
                }
                // round 6: the program's evaluation control, locked too (a pause / cancel committed meanwhile is seen here)
                $control = $this->controls()->lockFor((int) $current->id);
                if (! $this->issuability($current, $now, $control)['eligible']) {
                    return self::NOT_ELIGIBLE;
                }
                if (! $this->stillQualifies($current, $user)) {
                    return self::NOT_QUALIFIED;
                }

                // the recipient's email choice, decided BEFORE anything is consumed (EmailService would answer a log id for a skipped
                // message too, which made an unsent invitation look sent)
                $decision = EmailDeliveryPolicy::decide(self::TYPE, $user);
                if (! $decision['send']) {
                    if (in_array($decision['source'], [EmailDeliveryPolicy::SOURCE_PAUSED, EmailDeliveryPolicy::SOURCE_DEFAULT_OFF], true)) {
                        return self::DELAYED;
                    }

                    return $this->recordOptOut($current, $user, (string) $decision['source']) ? self::OPTED_OUT : self::DUPLICATE;
                }

                $kind     = self::kindOf($current);
                $template ??= ProgramEvaluationTemplate::current($kind);

                // the FIRST ACTUAL OPENING is this issue (stamped once, rolled back with everything else if the mail cannot go); the
                // program's end is therefore known before the mail is written, and the invitation records it
                $this->controls()->stampFirstOpening($control, $now);
                $expiresAt = $this->controls()->expiresOf($control);

                // the questions of THIS program are frozen here: a later template version never changes what was asked
                $invitation = ProgramEvaluationInvitation::query()->create([
                    'course_id'          => $current->id,
                    'user_id'            => $user->id,
                    'template_id'        => $template?->id,
                    'questions_snapshot' => $template?->questions ?? ProgramEvaluationQuestions::forKind($kind),
                    'token_hash'         => ProgramEvaluationInvitation::hashToken($token),
                    'sent_at'            => $now,
                    'expires_at'         => $expiresAt,   // a record only: the program's control is the authority at inspect / submit
                ]);

                $row = $this->sendMail($current, $user, $kind, $token, $expiresAt, $invitation);
                if ($row === null) {
                    // the ledger already holds this exact message: nobody may hold an invitation whose link was never mailed
                    throw new EvaluationLedgerDuplicate();
                }

                return self::ISSUED;
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return self::DUPLICATE;   // a concurrent run created it first and sends it
            }
            throw $e;
        } catch (EvaluationLedgerDuplicate) {
            return self::DUPLICATE;
        }
    }

    /** One final `skipped` ledger row for a person who switched this mail off. False when the ledger already holds the message. */
    private function recordOptOut(Course $course, User $user, string $source): bool
    {
        try {
            ProgramNotification::query()->create([
                'course_id'         => $course->id,
                'type'              => self::TYPE,
                'recipient_user_id' => $user->id,
                'recipient_email'   => mb_strtolower(trim((string) $user->email)),
                'dedupe_key'        => mb_substr('evaluation:'.$course->id.':'.$user->id, 0, 190),
                'payload'           => ['kind' => self::kindOf($course)],
                'status'            => ProgramNotification::SKIPPED,
                'attempts'          => 0,
                'error'             => $source,
            ]);
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * $dedupeSuffix: '' for the first mail, ':r{round}' for a mail sent again after a pause withheld the earlier one. The log (and the
     * ledger) payload carries invitation_id + mail_round, so the queued job can tell a stale round (its token rotated since) apart.
     */
    private function sendMail(Course $course, User $user, string $kind, string $token, ?CarbonInterface $expiresAt, ProgramEvaluationInvitation $invitation, string $dedupeSuffix = ''): ?ProgramNotification
    {
        $cover = InstructorInvitationMailData::fromCourse($course);
        $mail  = new ProgramEvaluationInviteMail(
            programTitle: (string) $course->title,
            kind: $kind,
            evaluateUrl: ProgramLinks::frontendUrl().'/evaluate#t='.$token,
            validUntil: $expiresAt,
            recipientName: $user->name ? (string) $user->name : null,
            coverUrl: $cover['cover_url'] ?? null,
            coverEmbedPath: $cover['cover_embed'] ?? null,
            excerpt: $cover['excerpt'] ?? null,
        );

        return ProgramNotificationSender::send(
            type: self::TYPE,
            dedupeKey: 'evaluation:'.$course->id.':'.$user->id.$dedupeSuffix,
            course: $course,
            occurrence: null,
            user: $user,
            email: (string) $user->email,
            name: (string) $user->name,
            mailable: $mail,
            subject: ProgramEvaluationInviteMail::subjectFor((string) $course->title, $kind),
            payload: ['kind' => $kind, 'invitation_id' => (int) $invitation->id, 'mail_round' => (int) ($invitation->mail_round ?? 1)],   // never the token
            logPayload: ['invitation_id' => (int) $invitation->id, 'mail_round' => (int) ($invitation->mail_round ?? 1)],
        );
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000'
            || str_contains($e->getMessage(), 'UNIQUE')
            || str_contains($e->getMessage(), 'Duplicate entry');
    }

    private function controls(): ProgramEvaluationControlService
    {
        return app(ProgramEvaluationControlService::class);
    }

    /** @return array{eligible: bool, reason: ?string, last_end: ?CarbonInterface} */
    private function verdict(bool $eligible, ?string $reason, ?CarbonInterface $lastEnd = null): array
    {
        return ['eligible' => $eligible, 'reason' => $reason, 'last_end' => $lastEnd];
    }
}
