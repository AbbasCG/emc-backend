<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\ProgramOccurrence;
use App\Services\ProgramOccurrenceService;
use App\Support\CourseDisplay;
use Illuminate\Console\Command;

/**
 * Builds program_occurrences for programs that existed before the table did.
 *
 *   - ONE-SESSION programs (workshops) are CERTAIN: courses.start_date + start_time / end_time are Europe/Amsterdam wall-clock by
 *     definition, whichever flag is given.
 *   - COURSE sessions are NOT certain: the admin LMS screen stored a naive wall-clock value as if it were UTC, while the content
 *     screens stored a real UTC instant. Nothing in the row says which one wrote it, so the operator decides ONCE for the whole run:
 *         --convention=wall   (default) read every course session as Amsterdam wall clock, convert it to UTC
 *         --convention=utc    read every course session as an already-correct UTC instant
 *     This is a deploy decision: check a few real sessions with --dry-run first. Running again with the other flag only changes rows
 *     whose instants differ (their revision goes up).
 *
 * Idempotent: a second run changes nothing. Rows whose schedule is empty or invalid are SKIPPED and listed with the reason, never
 * rewritten.
 *
 * It then runs `programs:seed-schedule-states` (unless --without-states): every already-published, finance-approved, instructor-assigned
 * program with a valid schedule is recorded as confirmed AND announced, silently, so the first edit after deploy sends a correct
 * UPDATE instead of a fresh confirmation. Nothing is mailed by either command.
 */
class BackfillProgramOccurrencesCommand extends Command
{
    protected $signature = 'programs:backfill-occurrences
                            {--convention=wall : How course sessions were stored: wall (Amsterdam wall clock stored as UTC) or utc (real UTC instants)}
                            {--without-states : Do not seed the confirmed-schedule state of running programs afterwards}
                            {--dry-run : Show what would happen and write nothing}';

    protected $description = 'Create / refresh the program occurrences (the schedule truth) of existing workshops and course sessions.';

    public function handle(ProgramOccurrenceService $occurrences): int
    {
        $convention = strtolower((string) $this->option('convention'));
        if (! in_array($convention, ['wall', 'utc'], true)) {
            $this->error('--convention must be "wall" or "utc".');

            return self::INVALID;
        }
        $wallClock = $convention === 'wall';
        $dryRun    = (bool) $this->option('dry-run');

        $this->info(($dryRun ? '[dry-run] ' : '')."Course sessions are read as: ".($wallClock ? 'Amsterdam wall clock stored as UTC (convert)' : 'real UTC instants (pass through)'));

        $stats = ['workshop' => $this->blank(), 'session' => $this->blank()];

        Course::query()->orderBy('id')->each(function (Course $course) use ($occurrences, $dryRun, &$stats) {
            if (! CourseDisplay::isOneSession($course->program_type, $course->session_format)) {
                return;
            }
            $slot = $occurrences->planCourse($course);
            if (is_string($slot)) {
                if ($course->start_date !== null) {   // a program with no date at all is simply «not scheduled yet»
                    $this->skip($stats['workshop'], "course #{$course->id}", $slot);
                }

                return;
            }
            $existing = ProgramOccurrence::query()->where('course_id', $course->id)->whereNull('course_session_id')->whereNull('lms_session_id')->first();
            $this->account($stats['workshop'], $existing, $slot);
            if (! $dryRun) {
                $occurrences->syncFromCourse($course);
            }
        });

        CourseSession::query()->whereNotNull('course_id')->orderBy('id')->each(function (CourseSession $session) use ($occurrences, $wallClock, $dryRun, &$stats) {
            $course = Course::find($session->course_id);
            if (! $course || CourseDisplay::isOneSession($course->program_type, $course->session_format)) {
                return;
            }
            $existing = ProgramOccurrence::query()->where('course_session_id', $session->id)->first();
            if ($session->status === 'cancelled') {
                // a cancelled session only matters when it already has a meeting to cancel
                if (! $dryRun && $existing !== null) {
                    $occurrences->syncFromCourseSession($session, $wallClock);
                }

                return;
            }
            $slot = $occurrences->planSession($session, $wallClock);
            if (is_string($slot)) {
                if ($session->start_at !== null) {
                    $this->skip($stats['session'], "course #{$course->id} session #{$session->id}", $slot);
                }

                return;
            }
            $this->account($stats['session'], $existing, $slot);
            if (! $dryRun) {
                $occurrences->syncFromCourseSession($session, $wallClock);
            }
        });

        foreach (['workshop' => 'Workshops (one-session programs)', 'session' => 'Course sessions'] as $key => $label) {
            $s = $stats[$key];
            $this->line(sprintf('%s: created %d, updated %d, unchanged %d, skipped %d', $label, $s['created'], $s['updated'], $s['unchanged'], $s['skipped']));
        }

        if (! $this->option('without-states')) {
            if ($dryRun) {
                $this->line('[dry-run] schedule states below only cover programs whose meetings already exist.');
            }
            $this->call('programs:seed-schedule-states', ['--dry-run' => $dryRun]);
        }

        return self::SUCCESS;
    }

    /** @return array{created: int, updated: int, unchanged: int, skipped: int} */
    private function blank(): array
    {
        return ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];
    }

    /** @param array{created: int, updated: int, unchanged: int, skipped: int} $bucket */
    private function account(array &$bucket, ?ProgramOccurrence $existing, array $slot): void
    {
        if ($existing === null) {
            $bucket['created']++;
        } elseif ($existing->starts_at->getTimestamp() !== $slot['starts_at']->getTimestamp() || $existing->ends_at->getTimestamp() !== $slot['ends_at']->getTimestamp() || $existing->isCancelled()) {
            $bucket['updated']++;
        } else {
            $bucket['unchanged']++;
        }
    }

    /** @param array{created: int, updated: int, unchanged: int, skipped: int} $bucket */
    private function skip(array &$bucket, string $what, string $reason): void
    {
        $bucket['skipped']++;
        $this->warn("skipped {$what}: {$reason}");
    }
}
