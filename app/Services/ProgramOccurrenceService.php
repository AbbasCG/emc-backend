<?php

namespace App\Services;

use App\Exceptions\ScheduleTimeException;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\ProgramOccurrence;
use App\Support\AmsterdamWallClock;
use App\Support\CourseDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes the program_occurrences table: the single schedule truth of the program journey.
 *
 * Sources
 *   - one-session program (CourseDisplay::isOneSession): exactly ONE occurrence, from courses.start_date + start_time / end_time
 *     (wall clock of the booking timezone, Europe/Amsterdam)                                    -> syncFromCourse()
 *   - course (several meetings): one occurrence per curriculum session (course_sessions)        -> syncFromCourseSession()
 *     Two write paths store DIFFERENT conventions, so the caller says which one it is:
 *       $wallClock = true   AdminLmsSessionController: a naive wall-clock «2026-07-24 20:00:00» stored as if it were UTC
 *                           (pinned by AdminLmsSessionWallClockTest), converted here through Amsterdam;
 *       $wallClock = false  CourseContentController / InstructorCourseContentController: already a UTC instant, passed through.
 *
 * Rules
 *   - An occurrence is written only for a schedule that is COMPLETE and VALID. An invalid or empty one is never half-written and never
 *     silently «fixed»; ProgramScheduleValidator says why. What happens to the EXISTING occurrence depends on who asked:
 *       · an unrelated save (the schedule fields were not part of it): the occurrence is left exactly as it was;
 *       · a save that EDITED the schedule into an empty / invalid one: the occurrence is CANCELLED, so the share page, the join button
 *         and the calendar files stop showing a time nobody holds any more (it is re-opened, with a new revision, when the schedule
 *         is valid again).
 *   - `code` is generated once and never changes. `sequence` is max + 1 at creation and never renumbered.
 *   - `revision` (ICS SEQUENCE) goes up when the instants change, and when the meeting is cancelled or re-opened (a cancellation with
 *     the same SEQUENCE would be ignored by calendars).
 *   - Nothing here sends mail; ProgramLifecycle decides what a change means.
 */
class ProgramOccurrenceService
{
    private const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';   // no 0/o, 1/l/i: read aloud and typed by hand

    /** @return array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}|string  the UTC slot, or the Arabic reason there is none */
    public function planCourse(Course $course): array|string
    {
        $problem = ProgramScheduleValidator::oneSessionProblem(
            $course->start_date?->format('Y-m-d'), $course->start_time, $course->end_date?->format('Y-m-d'), $course->end_time, true,
        );
        if ($problem !== null) {
            return $problem;
        }

        $date = $course->start_date->format('Y-m-d');

        return [
            'starts_at' => AmsterdamWallClock::toUtc($date, (string) $course->start_time),
            'ends_at'   => AmsterdamWallClock::toUtc($course->end_date?->format('Y-m-d') ?? $date, (string) $course->end_time),
        ];
    }

    /** @return array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}|string */
    public function planSession(CourseSession $session, bool $wallClock): array|string
    {
        if ($session->start_at === null || $session->end_at === null) {
            return 'موعد اللقاء غير مكتمل (البداية أو النهاية غير محددة)';
        }
        if ($session->end_at->lte($session->start_at)) {
            return $session->end_at->lt($session->start_at) ? 'وقت الانتهاء يسبق وقت البداية' : 'وقت الانتهاء يساوي وقت البداية';
        }

        if (! $wallClock) {
            return ['starts_at' => CarbonImmutable::instance($session->start_at)->utc(), 'ends_at' => CarbonImmutable::instance($session->end_at)->utc()];
        }

        try {
            return [
                'starts_at' => AmsterdamWallClock::toUtc($session->start_at->format('Y-m-d H:i:s')),
                'ends_at'   => AmsterdamWallClock::toUtc($session->end_at->format('Y-m-d H:i:s')),
            ];
        } catch (ScheduleTimeException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Keeps the single occurrence of a one-session program in step with the course record. Null when the program is not a one-session
     * one, or its schedule is empty / invalid (see the class notes for what happens to an existing occurrence).
     *
     * @param  bool  $scheduleEdited  the save that triggered this changed the schedule fields: an empty / invalid result then cancels
     *                                the stale occurrence instead of leaving its old time published
     */
    public function syncFromCourse(Course $course, bool $scheduleEdited = false): ?ProgramOccurrence
    {
        if (! CourseDisplay::isOneSession($course->program_type, $course->session_format)) {
            return null;
        }
        if ($course->trashed()) {
            $this->cancelForCourse($course);

            return null;
        }

        $slot = $this->planCourse($course);
        if (is_string($slot)) {
            Log::info('program.occurrence.skipped', ['course_id' => $course->id, 'reason' => $slot, 'edited' => $scheduleEdited]);
            if ($scheduleEdited) {
                $stale = ProgramOccurrence::query()->where('course_id', $course->id)->whereNull('course_session_id')->whereNull('lms_session_id')->orderBy('sequence')->first();
                if ($stale !== null) {
                    $this->cancel($stale);
                }
            }

            return null;
        }

        return $this->upsert(
            fn () => ProgramOccurrence::query()->where('course_id', $course->id)->whereNull('course_session_id')->whereNull('lms_session_id')->orderBy('sequence')->first(),
            ['course_id' => $course->id, 'course_session_id' => null, 'title' => null],
            $slot,
            ProgramOccurrence::STATUS_SCHEDULED,
        );
    }

    /**
     * Keeps the occurrence of one curriculum session in step with it. Null when there is nothing to write (see the class notes).
     *
     * @param  bool  $instantsWritten  false = the save that triggered this did not write start_at / end_at (a title, a status...): an
     *                                 existing occurrence then keeps its instants, because the stored value's convention is only known
     *                                 for a save that wrote it (the row may have been written by the other screen).
     */
    public function syncFromCourseSession(CourseSession $session, bool $wallClock, bool $instantsWritten = true): ?ProgramOccurrence
    {
        if (! $session->course_id) {
            // a session without a program is not a program meeting (and one that was detached from its program stops being one)
            return ($existing = ProgramOccurrence::query()->where('course_session_id', $session->id)->first()) ? $this->cancel($existing) : null;
        }
        $course = Course::withTrashed()->find($session->course_id);
        if (! $course || CourseDisplay::isOneSession($course->program_type, $course->session_format)) {
            return null;   // a one-session program's meeting comes from the course record, never from a session row
        }

        $existing = ProgramOccurrence::query()->where('course_session_id', $session->id)->first();

        if ($session->trashed() || $session->status === 'cancelled' || $course->trashed()) {
            return $existing ? $this->cancel($existing) : null;
        }

        if (! $instantsWritten && $existing !== null) {
            $title = $session->title ? mb_substr((string) $session->title, 0, 255) : null;
            $existing->forceFill([
                'title'    => $title ?? $existing->title,
                'status'   => ProgramOccurrence::STATUS_SCHEDULED,
                'revision' => $existing->revision + ($existing->isCancelled() ? 1 : 0),   // re-opened: a new SEQUENCE for calendars
            ]);
            if ($existing->isDirty()) {
                $existing->save();
            }

            return $existing;
        }

        $slot = $this->planSession($session, $wallClock);
        if (is_string($slot)) {
            Log::info('program.occurrence.skipped', ['course_id' => $course->id, 'course_session_id' => $session->id, 'reason' => $slot, 'edited' => $instantsWritten]);

            // this save wrote the times and they are now empty / invalid: the old time must not stay published
            return $instantsWritten && $existing !== null ? $this->cancel($existing) : $existing;
        }

        return $this->upsert(
            fn () => ProgramOccurrence::query()->where('course_session_id', $session->id)->first(),
            ['course_id' => $course->id, 'course_session_id' => $session->id, 'title' => $session->title ? mb_substr((string) $session->title, 0, 255) : null],
            $slot,
            ProgramOccurrence::STATUS_SCHEDULED,
        );
    }

    /** A deleted curriculum session: its meeting is cancelled (the row stays, so reports and mail history keep their target). */
    public function cancelForCourseSession(CourseSession $session): ?ProgramOccurrence
    {
        $existing = ProgramOccurrence::query()->where('course_session_id', $session->id)->first();

        return $existing ? $this->cancel($existing) : null;
    }

    /** A cancelled / deleted program: every meeting of it is cancelled. Returns how many changed. */
    public function cancelForCourse(Course $course): int
    {
        $changed = 0;
        foreach (ProgramOccurrence::query()->where('course_id', $course->id)->where('status', '!=', ProgramOccurrence::STATUS_CANCELLED)->get() as $occurrence) {
            $this->cancel($occurrence);
            $changed++;
        }

        return $changed;
    }

    public function cancel(ProgramOccurrence $occurrence): ProgramOccurrence
    {
        if ($occurrence->isCancelled()) {
            return $occurrence;
        }

        $occurrence->forceFill(['status' => ProgramOccurrence::STATUS_CANCELLED, 'revision' => $occurrence->revision + 1])->save();

        return $occurrence;
    }

    /**
     * Runs a sync from a write path that has ALREADY saved its own record: a failure here is logged, never turned into an error for the
     * person who saved (the next save, or `programs:backfill-occurrences`, repairs the occurrence).
     *
     * @template T
     * @param  callable(): T  $sync
     * @return T|null
     */
    public function guard(callable $sync): mixed
    {
        try {
            return $sync();
        } catch (\Throwable $e) {
            Log::error('program.occurrence.sync_failed', ['error' => $e->getMessage(), 'where' => $e->getFile().':'.$e->getLine()]);

            return null;
        }
    }

    /** @return Collection<int, ProgramOccurrence>  chronological (then by id) */
    public function list(Course|int $course, bool $withCancelled = true): Collection
    {
        $query = ProgramOccurrence::query()->where('course_id', $course instanceof Course ? $course->id : $course);
        if (! $withCancelled) {
            $query->where('status', ProgramOccurrence::STATUS_SCHEDULED);
        }

        return $query->orderBy('starts_at')->orderBy('id')->get();
    }

    /**
     * A fingerprint of the CURRENT schedule: the live meetings and their instants. The same schedule always gives the same hash, so
     * «send it once» keys can be built on it, and any change of a meeting gives a new one.
     */
    public function scheduleHash(Course|int $course): string
    {
        $rows = $this->list($course, false)->map(fn (ProgramOccurrence $o) => [$o->id, $o->starts_at->getTimestamp(), $o->ends_at->getTimestamp()])->all();

        return hash('sha256', json_encode($rows));
    }

    /** A fresh public meeting code, unique. */
    public function newCode(): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, $max)];
            }
            if (! ProgramOccurrence::query()->where('code', $code)->exists()) {
                return $code;
            }
        }

        return substr(bin2hex(random_bytes(8)), 0, 16);
    }

    /**
     * @param  callable(): ?ProgramOccurrence  $find
     * @param  array<string, mixed>  $identity  course_id / course_session_id / title (written on create, title also on update)
     * @param  array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}  $slot
     */
    private function upsert(callable $find, array $identity, array $slot, string $status): ProgramOccurrence
    {
        try {
            return DB::transaction(fn () => $this->write($find(), $identity, $slot, $status));
        } catch (UniqueConstraintViolationException) {
            // a concurrent request created it (same sequence / session) between our read and our insert: update what it made
            return DB::transaction(fn () => $this->write($find(), $identity, $slot, $status));
        }
    }

    private function write(?ProgramOccurrence $existing, array $identity, array $slot, string $status): ProgramOccurrence
    {
        if ($existing === null) {
            return ProgramOccurrence::query()->create($identity + [
                'code'              => $this->newCode(),
                'sequence'          => (int) ProgramOccurrence::query()->where('course_id', $identity['course_id'])->max('sequence') + 1,
                'starts_at'         => $slot['starts_at']->format('Y-m-d H:i:s'),
                'ends_at'           => $slot['ends_at']->format('Y-m-d H:i:s'),
                'schedule_timezone' => AmsterdamWallClock::zoneName(),
                'status'            => $status,
                'revision'          => 0,
            ]);
        }

        $instantsChanged = $existing->starts_at->getTimestamp() !== $slot['starts_at']->getTimestamp()
            || $existing->ends_at->getTimestamp() !== $slot['ends_at']->getTimestamp();
        $reopened = $existing->status !== $status;

        $moved = (int) $existing->course_id !== (int) $identity['course_id'];   // a session moved to another program: new sequence there

        $existing->forceFill([
            'course_id' => $identity['course_id'],
            'sequence'  => $moved ? (int) ProgramOccurrence::query()->where('course_id', $identity['course_id'])->max('sequence') + 1 : $existing->sequence,
            'title'     => $identity['title'] ?? $existing->title,
            'starts_at' => $slot['starts_at']->format('Y-m-d H:i:s'),
            'ends_at'   => $slot['ends_at']->format('Y-m-d H:i:s'),
            'status'    => $status,
            'revision'  => $existing->revision + (($instantsChanged || $reopened) ? 1 : 0),
        ]);
        if ($existing->isDirty()) {
            $existing->save();
        }

        return $existing;
    }
}
