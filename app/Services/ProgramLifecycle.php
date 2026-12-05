<?php

namespace App\Services;

use App\Enums\RegistrationStatus;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Models\Registration;
use App\Models\User;
use App\Support\CourseDisplay;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * «ماذا يعني هذا التغيير لرحلة البرنامج؟» — the ONE entry point every write path calls when something that can confirm, change or
 * cancel a program's schedule (or activate a participant) has happened.
 *
 * The two public methods confirm the schedule, send the program mail through the exactly-once ledger (ProgramNotificationSender) and
 * stay idempotent: the same event can arrive more than once (a model hook AND an explicit call from the service that caused it), and the ledger's UNIQUE dedupe keys
 * are what make that safe (so nothing here tries to coalesce calls: a static «already queued» flag would outlive a rolled-back
 * transaction in a queue worker and silently swallow the next one).
 *
 * Callers never invoke the instance methods directly. They use the static dispatchers, which
 *   - run AFTER COMMIT (a rolled-back write never reaches the journey),
 *   - refuse re-entrance for the same course (the lifecycle itself saves models),
 *   - and never throw into the write that caused them (a failure is logged).
 */
class ProgramLifecycle
{
    /** The causes the journey understands (they pick the wording of the mail). */
    public const CAUSE_FINANCE_APPROVAL   = 'finance_approval';
    public const CAUSE_PUBLISH            = 'publish';
    public const CAUSE_INSTRUCTOR         = 'instructor_assigned';
    public const CAUSE_SCHEDULE_CHANGED   = 'schedule_changed';

    /** @var array<int, true> courses whose lifecycle is running right now */
    private static array $running = [];

    /**
     * A program changed: is its schedule (still) CONFIRMED, and who must hear about it? (D4)
     *
     * Confirmed = published AND finance approved (free, or approved) AND an instructor AND a valid, non-empty schedule. Finance approval
     * alone does not publish, and a draft confirms nothing, so a save that is only a draft sends nothing.
     *
     *   first time all of it holds        -> the instructor gets «اعتُمد الجدول» (once, whatever order approval / publish / the
     *                                        instructor came in: the ledger key is course + instructor + schedule)
     *   already confirmed, schedule moved -> «تغيّر الموعد» to the instructor AND to every active registrant, previous vs new in each
     *                                        one's own timezone
     *   already confirmed, new instructor -> the new instructor gets the current schedule
     *   conditions stop holding           -> the confirmed state is cleared, nothing is sent
     */
    public function courseChanged(Course $course, string $cause): void
    {
        $course = Course::withTrashed()->find($course->id);
        if ($course === null) {
            return;
        }

        $check = $this->evaluate($course);
        $prev  = $this->recordState($course, $check, $cause);
        if ($prev === null || ! $check['ok']) {
            return;   // nothing to say: not confirmed (or already cleared)
        }

        /** @var Collection<int, ProgramOccurrence> $live */
        $live       = $check['live'];
        $hash       = $check['hash'];
        $builder    = app(ProgramMailBuilder::class);
        $instructor = $check['instructor_user'];
        $snapshot   = $this->snapshot($live);

        if (! $prev['was_confirmed']) {
            $this->sendConfirmation($builder, $course, $live, $instructor, $cause, $hash, $snapshot);

            return;
        }

        $instructorChanged = ($prev['instructor_user_id'] ?? null) !== ($instructor?->id);
        $scheduleChanged   = $prev['hash'] !== $hash;

        if ($instructorChanged) {
            // whoever holds the program now gets the schedule as it stands
            $this->sendConfirmation($builder, $course, $live, $instructor, ProgramLifecycle::CAUSE_INSTRUCTOR, $hash, $snapshot);
        }

        if ($scheduleChanged) {
            $all = ProgramOccurrence::query()->where('course_id', $course->id)->orderBy('starts_at')->orderBy('id')->get();
            $this->sendUpdates($builder, $course, $all, $prev['snapshot'], $snapshot, $hash, $instructorChanged ? null : $instructor);
        }
    }

    /** A participant's registration became active (registered / payment confirmed): their confirmation mail, once (`reg:{id}`). */
    public function registrationActivated(Registration $registration): void
    {
        $registration = Registration::query()->find($registration->id);
        if ($registration === null || ! $registration->course_id) {
            return;
        }
        $status = $registration->status instanceof \BackedEnum ? $registration->status->value : (string) $registration->status;
        if (! in_array(strtolower(str_replace(' ', '_', $status)), ['registered', 'payment_confirmed'], true)) {
            return;   // the registration moved on again before this ran
        }

        $course = Course::query()->find($registration->course_id);
        if ($course === null || $course->status !== 'published') {
            return;
        }

        $live = ProgramOccurrence::query()->where('course_id', $course->id)->where('status', ProgramOccurrence::STATUS_SCHEDULED)->orderBy('starts_at')->orderBy('id')->get();
        if ($live->isEmpty()) {
            return;   // not a scheduled program (a recorded course has nothing to confirm here)
        }

        $user  = $registration->user_id ? User::query()->find($registration->user_id) : null;
        $email = trim((string) ($registration->email ?: $user?->email));
        $name  = trim((string) ($registration->full_name ?: $user?->name));
        if ($email === '') {
            return;
        }

        $confirmed = ProgramScheduleState::query()->where('course_id', $course->id)->whereNotNull('confirmed_at')->exists();
        $mail      = app(ProgramMailBuilder::class)->registration($course, $live, $user, $name, $confirmed);

        ProgramNotificationSender::send(
            'program_registration_confirmed',
            'reg:'.$registration->id,
            $course,
            null,
            $user,
            $email,
            $name,
            $mail,
            (string) $mail->program['subject'],
            ['registration_id' => $registration->id, 'schedule' => $this->snapshot($live)],
            app(ProgramOccurrenceService::class)->scheduleHash($course),
        );
    }

    // ── confirmation state ───────────────────────────────────────────────────

    /**
     * Everything that decides «confirmed», read once.
     *
     * @return array{ok: bool, reason: ?string, live: Collection<int, ProgramOccurrence>, hash: string, instructor_user: ?User, instructor: ?Instructor}
     */
    private function evaluate(Course $course): array
    {
        $occurrences = app(ProgramOccurrenceService::class);

        // a one-session program whose single meeting was never written (a record changed without its model event) gets it now
        if ($course->status === 'published' && ! $course->trashed() && CourseDisplay::isOneSession($course->program_type, $course->session_format)
            && ! ProgramOccurrence::query()->where('course_id', $course->id)->exists()) {
            $occurrences->guard(fn () => $occurrences->syncFromCourse($course));
        }

        $live       = ProgramOccurrence::query()->where('course_id', $course->id)->where('status', ProgramOccurrence::STATUS_SCHEDULED)->orderBy('starts_at')->orderBy('id')->get();
        $instructor = $course->instructor_id ? Instructor::query()->with('user')->find($course->instructor_id) : null;

        $reason = match (true) {
            $course->trashed()                    => 'deleted',
            $course->status !== 'published'       => 'not_published',
            ! Course::query()->whereKey($course->id)->financeApprovedForPublic()->exists() => 'finance_not_approved',
            $instructor === null                  => 'no_instructor',
            $live->isEmpty()                      => 'no_schedule',
            default                               => app(ProgramScheduleValidator::class)->reasonFor($course, true),
        };

        return [
            'ok'              => $reason === null,
            'reason'          => $reason,
            'live'            => $live,
            'hash'            => $occurrences->scheduleHash($course),
            'instructor_user' => $instructor?->user,
            'instructor'      => $instructor,
        ];
    }

    /**
     * Writes program_schedule_states under a row lock and returns what it held BEFORE (null = there is nothing to announce: the
     * program is not confirmed and was not before).
     *
     * @param  array<string, mixed>  $check
     * @return array{was_confirmed: bool, hash: ?string, instructor_user_id: ?int, snapshot: ?array<int, array<string, mixed>>}|null
     */
    private function recordState(Course $course, array $check, string $cause): ?array
    {
        return DB::transaction(function () use ($course, $check, $cause) {
            $state = ProgramScheduleState::query()->where('course_id', $course->id)->lockForUpdate()->first();

            if ($state === null) {
                if (! $check['ok']) {
                    return null;
                }
                try {
                    $state = ProgramScheduleState::query()->create(['course_id' => $course->id]);
                } catch (UniqueConstraintViolationException) {
                    $state = ProgramScheduleState::query()->where('course_id', $course->id)->lockForUpdate()->firstOrFail();
                }
            }

            $prev = [
                'was_confirmed'      => $state->confirmed_at !== null,
                'hash'               => $state->schedule_hash,
                'instructor_user_id' => $state->instructor_user_id !== null ? (int) $state->instructor_user_id : null,
                'snapshot'           => $state->snapshot,
            ];

            if (! $check['ok']) {
                if ($prev['was_confirmed']) {
                    // unpublished / instructor removed / schedule gone: no longer confirmed, and nobody is told
                    $state->forceFill([
                        'confirmed_at' => null, 'instructor_id' => null, 'instructor_user_id' => null,
                        'schedule_hash' => null, 'snapshot' => null, 'last_cause' => $cause,
                    ])->save();
                }

                return null;
            }

            $state->forceFill([
                'confirmed_at'       => $prev['was_confirmed'] ? $state->confirmed_at : now(),
                'instructor_id'      => $check['instructor']?->id,
                'instructor_user_id' => $check['instructor_user']?->id,
                'schedule_hash'      => $check['hash'],
                'snapshot'           => $this->snapshot($check['live']),
                'last_cause'         => $cause,
            ])->save();

            return $prev;
        });
    }

    /**
     * The meetings as stored for «previous time» in a later update mail.
     *
     * @param  Collection<int, ProgramOccurrence>  $live
     * @return list<array<string, mixed>>
     */
    private function snapshot(Collection $live): array
    {
        return $live->map(fn (ProgramOccurrence $o) => [
            'occurrence_id' => $o->id,
            'code'          => $o->code,
            'sequence'      => $o->sequence,
            'title'         => $o->title,
            'starts_at'     => $o->starts_at->clone()->utc()->format('Y-m-d H:i:s'),
            'ends_at'       => $o->ends_at->clone()->utc()->format('Y-m-d H:i:s'),
            'status'        => $o->status,
            'revision'      => $o->revision,
        ])->values()->all();
    }

    // ── sending ──────────────────────────────────────────────────────────────

    /**
     * @param  Collection<int, ProgramOccurrence>  $live
     * @param  list<array<string, mixed>>  $snapshot
     */
    private function sendConfirmation(ProgramMailBuilder $builder, Course $course, Collection $live, ?User $instructor, string $cause, string $hash, array $snapshot): void
    {
        if ($instructor === null || trim((string) $instructor->email) === '') {
            Log::info('program.lifecycle.no_instructor_address', ['course_id' => $course->id]);

            return;
        }

        try {
            $mail = $builder->confirmed($course, $live, $instructor, (string) $instructor->name, $cause);
            ProgramNotificationSender::send(
                'program_schedule_confirmed',
                "confirm:{$course->id}:{$instructor->id}:{$hash}",
                $course,
                null,
                $instructor,
                (string) $instructor->email,
                (string) $instructor->name,
                $mail,
                (string) $mail->program['subject'],
                ['cause' => $cause, 'schedule' => $snapshot],
                $hash,
            );
        } catch (Throwable $e) {
            Log::error('program.lifecycle.confirmation_failed', ['course_id' => $course->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * «تغيّر الموعد»: the instructor (when the same person still holds the program) and every active registrant with an address.
     *
     * @param  Collection<int, ProgramOccurrence>  $all
     * @param  array<int, array<string, mixed>>|null  $previous
     * @param  list<array<string, mixed>>  $snapshot
     */
    private function sendUpdates(ProgramMailBuilder $builder, Course $course, Collection $all, ?array $previous, array $snapshot, string $hash, ?User $instructor): void
    {
        $payload = ['previous' => $previous, 'schedule' => $snapshot];

        if ($instructor !== null && trim((string) $instructor->email) !== '') {
            try {
                $mail = $builder->updated($course, $all, $previous, $instructor, (string) $instructor->name, true);
                ProgramNotificationSender::send(
                    'program_schedule_updated', "update:{$course->id}:{$instructor->id}:{$hash}", $course, null, $instructor,
                    (string) $instructor->email, (string) $instructor->name, $mail, (string) $mail->program['subject'], $payload, $hash,
                );
            } catch (Throwable $e) {
                Log::error('program.lifecycle.update_failed', ['course_id' => $course->id, 'recipient' => 'instructor', 'error' => $e->getMessage()]);
            }
        }

        $told = [];
        Registration::query()
            ->where('course_id', $course->id)
            ->whereIn('status', RegistrationStatus::activeEnrollment())
            ->with('user')
            ->orderBy('id')
            ->chunkById(200, function ($registrations) use ($builder, $course, $all, $previous, $hash, $payload, $instructor, &$told) {
                foreach ($registrations as $registration) {
                    $user  = $registration->user;
                    $email = mb_strtolower(trim((string) ($registration->email ?: $user?->email)));
                    if ($email === '' || isset($told[$email]) || ($instructor !== null && $user?->id === $instructor->id)) {
                        continue;
                    }
                    $told[$email] = true;
                    $name = trim((string) ($registration->full_name ?: $user?->name));
                    $who  = $user ? 'u'.$user->id : 'g'.substr(md5($email), 0, 12);

                    try {
                        $mail = $builder->updated($course, $all, $previous, $user, $name, false);
                        ProgramNotificationSender::send(
                            'program_schedule_updated', "update:{$course->id}:{$who}:{$hash}", $course, null, $user,
                            $email, $name, $mail, (string) $mail->program['subject'], $payload, $hash,
                        );
                    } catch (Throwable $e) {
                        Log::error('program.lifecycle.update_failed', ['course_id' => $course->id, 'registration_id' => $registration->id, 'error' => $e->getMessage()]);
                    }
                }
            });
    }

    public static function dispatchCourseChanged(Course $course, string $cause): void
    {
        DB::afterCommit(function () use ($course, $cause) {
            if (isset(self::$running[$course->id])) {
                return;   // re-entrant: the lifecycle's own writes must not start it again
            }
            self::$running[$course->id] = true;
            try {
                app(self::class)->courseChanged($course, $cause);
            } catch (Throwable $e) {
                Log::error('program.lifecycle.course_changed_failed', ['course_id' => $course->id, 'cause' => $cause, 'error' => $e->getMessage()]);
            } finally {
                unset(self::$running[$course->id]);
            }
        });
    }

    public static function dispatchRegistrationActivated(Registration $registration): void
    {
        DB::afterCommit(function () use ($registration) {
            try {
                app(self::class)->registrationActivated($registration);
            } catch (Throwable $e) {
                Log::error('program.lifecycle.registration_activated_failed', ['registration_id' => $registration->id, 'error' => $e->getMessage()]);
            }
        });
    }
}
