<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * «ماذا يعني هذا التغيير لرحلة البرنامج؟» — the ONE entry point every write path calls when something that can confirm, change or
 * cancel a program's schedule (or activate a participant) has happened.
 *
 * SKELETON (phase B1): the two public methods only log. The body (confirming the schedule, the exactly-once mail ledger, update mail
 * to the instructor and the registrants, the participant confirmation) is added in phase B2 and must stay idempotent: the same event
 * can arrive more than once (a model hook AND an explicit call from the service that caused it), and the ledger's UNIQUE dedupe keys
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

    /** A program changed: re-evaluate whether its schedule is (still) confirmed and who must hear about it. Phase B2 fills this in. */
    public function courseChanged(Course $course, string $cause): void
    {
        Log::debug('program.lifecycle.course_changed', ['course_id' => $course->id, 'cause' => $cause]);
    }

    /** A participant's registration became active (registered / payment confirmed): their confirmation mail. Phase B2 fills this in. */
    public function registrationActivated(Registration $registration): void
    {
        Log::debug('program.lifecycle.registration_activated', ['registration_id' => $registration->id, 'course_id' => $registration->course_id]);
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
