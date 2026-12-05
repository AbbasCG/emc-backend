<?php

namespace App\Services;

use App\Exceptions\EvaluationLedgerDuplicate;
use App\Mail\ProgramEvaluationInviteMail;
use App\Models\Course;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationTemplate;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\User;
use App\Support\CourseDisplay;
use App\Support\InstructorInvitationMailData;
use App\Support\ProgramEvaluationQuestions;
use App\Support\ProgramLinks;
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
 *   - the program is still published (a postponed program has a LATER schedule, so its last meeting is in the future; an unpublished,
 *     archived or deleted one is skipped; a cancelled meeting does not count),
 *   - its LAST non-cancelled meeting ended at least `evaluation_delay_minutes` ago,
 *   - EVERY non-cancelled meeting has an approved attendance sheet (an approval that arrives late simply makes the next run send),
 *   - who gets it: a participant confirmed present / late in at least one meeting (the new program_attendances rows only; a join
 *     attempt or a registration alone is not attendance).
 * A workshop has exactly one meeting, so the same rule reads «that meeting ended 30 minutes ago and its sheet is approved».
 *
 * One invitation per participant per program (UNIQUE course_id + user_id). It is created in a transaction together with its ledger row
 * and mail; a concurrent run that loses the race gets the unique violation and sends nothing.
 */
class ProgramEvaluationService
{
    public const TYPE = 'program_evaluation_invite';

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
     * Is this program ready for its evaluation RIGHT NOW? Reasons when not: deleted | not_published | no_meetings | not_ended | sheets_pending.
     *
     * @return array{eligible: bool, reason: ?string, last_end: ?CarbonInterface}
     */
    public function eligibility(Course $course, ?CarbonInterface $now = null): array
    {
        $now ??= now();

        if ($course->trashed()) {
            return $this->verdict(false, 'deleted');
        }
        if ($course->status !== 'published') {
            return $this->verdict(false, 'not_published');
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
        $ids = ProgramAttendance::query()
            ->whereIn('status', ProgramAttendance::ATTENDED)
            ->whereIn('occurrence_id', function ($q) use ($course) {
                $q->select('id')->from('program_occurrences')
                    ->where('course_id', $course->id)
                    ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED);
            })
            ->whereNotIn('user_id', function ($q) use ($course) {
                $q->select('user_id')->from('program_evaluation_invitations')->where('course_id', $course->id);
            })
            ->distinct()
            ->pluck('user_id');

        // meetings that finished before the sheets existed still hold their attendance in the legacy table
        $legacy = ProgramOccurrence::query()
            ->where('course_id', $course->id)
            ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->whereNotNull('course_session_id')
            ->whereNotIn('id', ProgramAttendance::query()->select('occurrence_id'))
            ->pluck('course_session_id');
        if ($legacy->isNotEmpty()) {
            $already = ProgramEvaluationInvitation::query()->where('course_id', $course->id)->pluck('user_id');
            $ids = $ids->merge(
                \App\Models\Attendance::query()->whereIn('course_session_id', $legacy)->whereIn('status', ProgramAttendance::ATTENDED)
                    ->whereNotIn('user_id', $already)->distinct()->pluck('user_id'),
            )->unique()->values();
        }

        return User::query()->whereIn('id', $ids)->orderBy('id')->get();
    }

    /**
     * Programs whose last meeting ended long enough ago AND that still have a confirmed participant without an invitation. A cheap
     * pre-filter only: eligibility() is re-checked per program from the current data.
     *
     * @return list<int>
     */
    public function candidateCourseIds(?int $onlyCourse = null, ?CarbonInterface $now = null): array
    {
        $cutoff = ($now ?? now())->clone()->utc()->subMinutes(self::delayMinutes())->format('Y-m-d H:i:s');

        $ended = ProgramOccurrence::query()
            ->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->when($onlyCourse, fn ($q) => $q->where('course_id', $onlyCourse))
            ->groupBy('course_id')
            ->havingRaw('MAX(ends_at) <= ?', [$cutoff])
            ->pluck('course_id');

        if ($ended->isEmpty()) {
            return [];
        }

        return DB::table('program_attendances as a')
            ->join('program_occurrences as o', 'o.id', '=', 'a.occurrence_id')
            ->whereIn('o.course_id', $ended)
            ->where('o.status', '!=', ProgramOccurrence::STATUS_CANCELLED)
            ->whereIn('a.status', ProgramAttendance::ATTENDED)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('program_evaluation_invitations as i')
                    ->whereColumn('i.course_id', 'o.course_id')
                    ->whereColumn('i.user_id', 'a.user_id');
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
     * @return array{courses: int, eligible: int, skipped: array<int, string>, sent: int, duplicates: int, failed: int, recipients: int}
     */
    public function run(?int $onlyCourse = null, bool $dryRun = false, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $stats = ['courses' => 0, 'eligible' => 0, 'skipped' => [], 'sent' => 0, 'duplicates' => 0, 'failed' => 0, 'recipients' => 0];

        foreach ($this->candidateCourseIds($onlyCourse, $now) as $courseId) {
            $course = Course::withTrashed()->find($courseId);
            if (! $course) {
                continue;
            }
            $stats['courses']++;

            // re-read from the CURRENT schedule / status / sheets: a program that moved, was cancelled or lost approval since is skipped
            $verdict = $this->eligibility($course, $now);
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
                    $created = $this->issue($course, $user, $template, $now);
                    $created ? $stats['sent']++ : $stats['duplicates']++;
                } catch (Throwable $e) {
                    $stats['failed']++;
                    Log::error('program.evaluation.send_failed', ['course_id' => $course->id, 'user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }

        return $stats;
    }

    /**
     * Create the invitation of ONE participant and send its mail. Returns true when THIS call created it (and so sent the mail), false
     * when it already existed (another run won the race, or it was issued before).
     */
    public function issue(Course $course, User $user, ?ProgramEvaluationTemplate $template = null, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $kind = self::kindOf($course);
        $template ??= ProgramEvaluationTemplate::current($kind);

        if (ProgramEvaluationInvitation::query()->where('course_id', $course->id)->where('user_id', $user->id)->exists()) {
            return false;
        }

        $token = Str::random(48);

        try {
            return (bool) DB::transaction(function () use ($course, $user, $template, $kind, $token, $now) {
                // the questions of THIS program are frozen here: a later template version never changes what was asked
                ProgramEvaluationInvitation::query()->create([
                    'course_id'          => $course->id,
                    'user_id'            => $user->id,
                    'template_id'        => $template?->id,
                    'questions_snapshot' => $template?->questions ?? ProgramEvaluationQuestions::forKind($kind),
                    'token_hash'         => ProgramEvaluationInvitation::hashToken($token),
                    'sent_at'            => $now,
                    'expires_at'         => $now->clone()->addDays(self::expiresDays()),
                ]);

                $row = $this->sendMail($course, $user, $kind, $token);
                if ($row === null) {
                    // the ledger already holds this exact message: nobody may hold an invitation whose link was never mailed
                    throw new EvaluationLedgerDuplicate();
                }

                return true;
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return false;   // a concurrent run created it first and sends it
            }
            throw $e;
        } catch (EvaluationLedgerDuplicate) {
            return false;
        }
    }

    private function sendMail(Course $course, User $user, string $kind, string $token): ?ProgramNotification
    {
        $cover = InstructorInvitationMailData::fromCourse($course);
        $mail  = new ProgramEvaluationInviteMail(
            programTitle: (string) $course->title,
            kind: $kind,
            evaluateUrl: ProgramLinks::frontendUrl().'/evaluate#t='.$token,
            expiresDays: self::expiresDays(),
            recipientName: $user->name ? (string) $user->name : null,
            coverUrl: $cover['cover_url'] ?? null,
            coverEmbedPath: $cover['cover_embed'] ?? null,
            excerpt: $cover['excerpt'] ?? null,
        );

        return ProgramNotificationSender::send(
            type: self::TYPE,
            dedupeKey: 'evaluation:'.$course->id.':'.$user->id,
            course: $course,
            occurrence: null,
            user: $user,
            email: (string) $user->email,
            name: (string) $user->name,
            mailable: $mail,
            subject: ProgramEvaluationInviteMail::subjectFor((string) $course->title, $kind),
            payload: ['kind' => $kind],   // never the token
        );
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000'
            || str_contains($e->getMessage(), 'UNIQUE')
            || str_contains($e->getMessage(), 'Duplicate entry');
    }

    /** @return array{eligible: bool, reason: ?string, last_end: ?CarbonInterface} */
    private function verdict(bool $eligible, ?string $reason, ?CarbonInterface $lastEnd = null): array
    {
        return ['eligible' => $eligible, 'reason' => $reason, 'last_end' => $lastEnd];
    }
}
