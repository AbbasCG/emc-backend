<?php

namespace App\Services;

use App\Enums\RegistrationStatus;
use App\Jobs\AnnounceProgramScheduleJob;
use App\Jobs\DeliverProgramNotificationsJob;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Models\Registration;
use App\Models\User;
use App\Support\CourseDisplay;
use App\Support\ProgramLinks;
use App\Support\ProgramPublication;
use App\Support\RecipientLocalTime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * «ماذا يعني هذا التغيير لرحلة البرنامج؟» — the ONE entry point every write path calls when something that can confirm, change or
 * cancel a program's schedule (or activate a participant) has happened.
 *
 * The work is split in three so that nothing slow runs inside an administrator's request:
 *
 *   1. courseChanged()   (after commit, in the request)  decides «is the schedule confirmed now?» under a row lock and records it in
 *                        program_schedule_states. Cheap. Then it queues ONE announcement job (queue `emails`, delayed a few minutes
 *                        so ten quick saves are one announcement).
 *   2. announce()        (queued) diffs the confirmed schedule against what people were LAST TOLD (`announced_*`), writes the ledger
 *                        rows of everybody who must hear about it (status `pending`) in ONE transaction together with the new
 *                        `announced_*`, and queues delivery jobs in chunks.
 *   3. deliverRows()     (queued, chunked; or `programs:reconcile-notifications` for rows a dead worker left behind) builds each
 *                        mail from the CURRENT schedule and hands it to the exactly-once sender.
 *                        The same step writes the recipient's in-platform (bell) notice, keyed to the row's versioned dedupe_key: one per
 *                        announced version and recipient, whatever happens to the mail (a skipped mail never takes the notice with it).
 *
 * Because the ledger rows are written in the same transaction as the new `announced_*`, a crash can lose a delivery attempt but never
 * a recipient: every row is delivered, retried by the reconcile command, or ends up with a reason.
 *
 * Callers never invoke the instance methods directly. They use the static dispatchers, which run AFTER COMMIT (a rolled-back write
 * never reaches the journey), refuse re-entrance for the same course (the lifecycle itself saves models) and never throw into the write
 * that caused them (a failure is logged).
 */
class ProgramLifecycle
{
    /** The causes the journey understands (they pick the wording of the mail). */
    public const CAUSE_FINANCE_APPROVAL   = 'finance_approval';
    public const CAUSE_PUBLISH            = 'publish';
    public const CAUSE_INSTRUCTOR         = 'instructor_assigned';
    public const CAUSE_SCHEDULE_CHANGED   = 'schedule_changed';
    public const CAUSE_BACKFILL           = 'backfill';

    public const TYPE_CONFIRMED    = 'program_schedule_confirmed';
    public const TYPE_UPDATED      = 'program_schedule_updated';
    public const TYPE_REGISTRATION = 'program_registration_confirmed';

    /** Ledger rows handed to one delivery job (config `program_journey.delivery_chunk` overrides it). */
    private const DELIVERY_CHUNK = 25;

    /** @var array<int, true> courses whose lifecycle is running right now */
    private static array $running = [];

    /** @var array<int, array<string, mixed>|null> course id => beforeSnapshot() of the save being reported (set by the dispatcher, read once) */
    private static array $before = [];

    // ── 1. confirmation state (in the request, after commit) ─────────────────

    /**
     * A program changed: is its schedule (still) CONFIRMED, and who must hear about it? (D4)
     *
     * Confirmed = published AND finance approved (free, or approved) AND an instructor AND a valid, non-empty schedule. Finance approval
     * alone does not publish, and a draft confirms nothing, so a save that is only a draft sends nothing.
     *
     * This only records the state and queues the announcement; what is sent is decided by announce().
     *
     * When a save caused this, the program's journey columns as they were BEFORE it (beforeSnapshot(), handed over by the dispatcher) tell
     * whether this save is what made the program confirmable; without them (a call that is not a save) the program counts as new.
     */
    public function courseChanged(Course $course, string $cause): void
    {
        $before = self::$before[(int) $course->id] ?? null;
        unset(self::$before[(int) $course->id]);

        if (! $this->recordState((int) $course->id, $cause, $before)) {
            return;   // nothing to announce: not confirmed, or everyone already heard exactly this
        }

        $this->queueAnnouncement((int) $course->id);
    }

    /** Queue the announcement job (delayed: a burst of saves becomes one announcement). A queue failure is left to the reconcile command. */
    public function queueAnnouncement(int $courseId): void
    {
        $delay = max(0, (int) config('program_journey.announce_delay_minutes', 0));
        $job   = AnnounceProgramScheduleJob::dispatch($courseId)->onQueue('emails');
        if ($delay > 0) {
            $job->delay(now()->addMinutes($delay));
        }
    }

    /**
     * Writes program_schedule_states under a lock and says whether an announcement is due.
     *
     * The decision («confirmed?») is made INSIDE the lock, from the row as it is now (a concurrent save cannot slip between the check
     * and the write), and a deadlock is retried.
     */
    private function recordState(int $courseId, string $cause, ?array $before = null): bool
    {
        return DB::transaction(function () use ($courseId, $cause, $before) {
            $course = Course::withTrashed()->whereKey($courseId)->lockForUpdate()->first();
            if ($course === null) {
                return false;
            }
            $check = $this->evaluateCourse($course);
            $state = ProgramScheduleState::query()->where('course_id', $courseId)->lockForUpdate()->first();

            if ($state === null) {
                if (! $check['ok']) {
                    return false;
                }
                if ($before !== null && $this->wasConfirmableBefore($before)) {
                    // NO RETROACTIVE MAIL. This save did not make the program confirmable: every condition (published, finance, instructor,
                    // schedule) already held before it, so the program was running before the journey knew it (nobody has a state row until the
                    // seed / backfill command runs). Announcing it now would call a running program «newly confirmed» for its instructor
                    // and every registrant. Record what is true as the announced schedule, silently: the NEXT edit is a correct update.
                    $this->writeSeed($course, $check, null);

                    return false;
                }
                try {
                    $state = ProgramScheduleState::query()->create(['course_id' => $courseId]);
                } catch (UniqueConstraintViolationException) {
                    $state = ProgramScheduleState::query()->where('course_id', $courseId)->lockForUpdate()->firstOrFail();
                }
            }

            if (! $check['ok']) {
                if ($state->confirmed_at !== null) {
                    // unpublished / finance pending / instructor removed / schedule gone: no longer confirmed, and nobody is told.
                    // What people were LAST TOLD (announced_*) is kept: a re-confirmation is diffed against it.
                    $state->forceFill([
                        'confirmed_at' => null, 'instructor_id' => null, 'instructor_user_id' => null,
                        'schedule_hash' => null, 'snapshot' => null, 'last_cause' => $cause,
                    ])->save();
                }

                return false;
            }

            $instructorUserId = $check['instructor_user']?->id;
            $due = $this->announcementDue($state, $check['hash'], $instructorUserId);

            $state->forceFill([
                'confirmed_at'       => $state->confirmed_at ?? now(),
                'instructor_id'      => $check['instructor']?->id,
                'instructor_user_id' => $instructorUserId,
                'schedule_hash'      => $check['hash'],
                'snapshot'           => $this->snapshot($check['live']),
                'last_cause'         => $cause,
                'pending_cause'      => $due ? ($state->pending_cause ?? $cause) : $state->pending_cause,
            ])->save();

            return $due;
        }, 3);
    }

    private function announcementDue(ProgramScheduleState $state, string $hash, ?int $instructorUserId): bool
    {
        return (int) $state->announced_version === 0
            || $state->announced_hash !== $hash
            || ($state->announced_instructor_user_id !== null ? (int) $state->announced_instructor_user_id : null) !== $instructorUserId;
    }

    /**
     * Everything that decides «confirmed», read once.
     *
     * @param  bool  $heal  write the single meeting of a one-session program that was never written (not for a dry run)
     * @return array{ok: bool, reason: ?string, live: Collection<int, ProgramOccurrence>, hash: string, instructor_user: ?User, instructor: ?Instructor}
     */
    public function evaluateCourse(Course $course, bool $heal = true): array
    {
        $occurrences = app(ProgramOccurrenceService::class);

        // a one-session program whose single meeting was never written (a record changed without its model event) gets it now
        if ($heal && ProgramPublication::isPublished((string) $course->status) && ! $course->trashed() && CourseDisplay::isOneSession($course->program_type, $course->session_format)
            && ! ProgramOccurrence::query()->where('course_id', $course->id)->exists()) {
            $occurrences->guard(fn () => $occurrences->syncFromCourse($course));
        }

        $live       = ProgramOccurrence::query()->where('course_id', $course->id)->where('status', ProgramOccurrence::STATUS_SCHEDULED)->orderBy('starts_at')->orderBy('id')->get();
        $instructor = $course->instructor_id ? Instructor::query()->with('user')->find($course->instructor_id) : null;

        $reason = match (true) {
            $course->trashed()                    => 'deleted',
            ! ProgramPublication::isPublished((string) $course->status) => 'not_published',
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
     * Makes an ALREADY running, confirmable program «confirmed and announced» without telling anyone (deploy-time backfill): the first
     * edit after deploy must send a correct UPDATE (previous vs new), not a fresh confirmation. A ledger row of type confirm with
     * status `skipped` records that the instructor already has this schedule.
     *
     * @return string  'seeded' | 'would_seed' | 'already' | 'skipped: <reason>'
     */
    public function seedConfirmedState(Course $course, bool $dryRun = false): string
    {
        return DB::transaction(function () use ($course, $dryRun) {
            $locked = Course::withTrashed()->whereKey($course->id)->lockForUpdate()->first();
            if ($locked === null) {
                return 'skipped: deleted';
            }
            $check = $this->evaluateCourse($locked, heal: false);
            if (! $check['ok']) {
                return 'skipped: '.$check['reason'];
            }
            $state = ProgramScheduleState::query()->where('course_id', $locked->id)->lockForUpdate()->first();
            if ($state !== null && $state->confirmed_at !== null && (int) $state->announced_version > 0) {
                return 'already';
            }
            if ($dryRun) {
                return 'would_seed';
            }

            $this->writeSeed($locked, $check, $state);

            return 'seeded';
        }, 3);
    }

    /**
     * Writes the «confirmed and announced» state of a running program and the skipped ledger row that says the instructor already has
     * this schedule. Sends nothing. Call it inside the transaction that holds the course row's lock.
     *
     * @param  array{ok: bool, reason: ?string, live: Collection<int, ProgramOccurrence>, hash: string, instructor_user: ?User, instructor: ?Instructor}  $check
     */
    private function writeSeed(Course $course, array $check, ?ProgramScheduleState $state): void
    {
        $instructorUser = $check['instructor_user'];
        $snapshot       = $this->snapshot($check['live']);
        $state ??= new ProgramScheduleState(['course_id' => $course->id]);
        $state->forceFill([
            'confirmed_at'                 => $state->confirmed_at ?? now(),
            'instructor_id'                => $check['instructor']?->id,
            'instructor_user_id'           => $instructorUser?->id,
            'schedule_hash'                => $check['hash'],
            'snapshot'                     => $snapshot,
            'last_cause'                   => self::CAUSE_BACKFILL,
            'announced_version'            => 1,
            'announced_hash'               => $check['hash'],
            'announced_snapshot'           => $snapshot,
            'announced_instructor_user_id' => $instructorUser?->id,
            'announced_at'                 => now(),
            'pending_cause'                => null,
        ])->save();

        if ($instructorUser !== null) {
            ProgramNotification::query()->firstOrCreate(
                ['dedupe_key' => "confirm:{$course->id}:{$instructorUser->id}:v1"],
                [
                    'course_id' => $course->id, 'type' => self::TYPE_CONFIRMED, 'recipient_user_id' => $instructorUser->id,
                    'recipient_email' => mb_strtolower(trim((string) $instructorUser->email)), 'schedule_hash' => $check['hash'],
                    'payload' => ['kind' => 'confirm', 'cause' => self::CAUSE_BACKFILL, 'version' => 1, 'schedule' => $snapshot],
                    'status' => ProgramNotification::SKIPPED, 'error' => 'backfilled',
                ],
            );
        }
    }

    /**
     * The journey columns of a program as they were BEFORE the save that is being reported. Taken in the `saved` hook (synchronously), so
     * a second save of the same instance in the same request cannot overwrite it. Null when there is nothing to compare with (an insert,
     * or a model that was not just saved): then the program is treated as newly confirmable, as before.
     *
     * @return array<string, mixed>|null
     */
    public static function beforeSnapshot(Course $course): ?array
    {
        if (! $course->wasChanged()) {
            return null;
        }
        $keys = ['status', 'finance_approval_status', 'type', 'is_paid', 'price', 'instructor_id', 'program_type', 'session_format', 'start_date', 'end_date', 'start_time', 'end_time'];

        return array_intersect_key(array_merge($course->getAttributes(), $course->getPrevious()), array_flip($keys));
    }

    /**
     * Did every condition of «confirmed» already hold before the save? (published, finance approved or free, an instructor, and for a
     * one-session program a complete, valid date and times.) A multi-meeting program's meetings are separate rows this save did not touch.
     *
     * @param  array<string, mixed>  $b  see beforeSnapshot()
     */
    private function wasConfirmableBefore(array $b): bool
    {
        if (! ProgramPublication::isPublished(isset($b['status']) ? (string) $b['status'] : null)) {
            return false;
        }
        $free = (! isset($b['type']) || $b['type'] !== 'paid') && empty($b['is_paid']) && (! isset($b['price']) || (float) $b['price'] <= 0);
        if (($b['finance_approval_status'] ?? null) !== 'approved' && ! $free) {
            return false;
        }
        if (empty($b['instructor_id'])) {
            return false;
        }
        if (CourseDisplay::isOneSession($b['program_type'] ?? null, $b['session_format'] ?? null)) {
            $day = fn (mixed $v): ?string => filled($v) ? substr((string) $v, 0, 10) : null;

            return ProgramScheduleValidator::oneSessionProblem($day($b['start_date'] ?? null), isset($b['start_time']) ? (string) $b['start_time'] : null, $day($b['end_date'] ?? null), isset($b['end_time']) ? (string) $b['end_time'] : null, true) === null;
        }

        return true;
    }

    // ── 2. the announcement (queued) ─────────────────────────────────────────

    /**
     * Diff the confirmed schedule against what people were last told and create the ledger rows of everybody who must hear about it.
     * Idempotent: a second run (a duplicate job, ten quick saves) finds nothing left to say.
     *
     *   never announced              -> the instructor gets «اعتُمد الجدول», every active registrant gets their registration
     *                                   confirmation with the schedule (they registered before it was confirmed)
     *   same instructor, schedule moved -> «تغيّر الموعد» to the instructor AND to every active registrant who does not already hold
     *                                   the new schedule (their own ledger rows say so), previous vs new in each one's own timezone
     *   another instructor           -> the new instructor gets the current schedule (the old one is told nothing)
     *   only already-finished meetings changed -> nothing is sent (the state is just brought up to date)
     *
     * @return int  how many ledger rows were created (and queued for delivery)
     */
    public function announce(int $courseId): int
    {
        $ids = DB::transaction(function () use ($courseId) {
            $course = Course::withTrashed()->whereKey($courseId)->lockForUpdate()->first();
            $state  = $course ? ProgramScheduleState::query()->where('course_id', $courseId)->lockForUpdate()->first() : null;
            if ($course === null || $state === null || $state->confirmed_at === null) {
                return [];   // not confirmed (any more): nothing to say
            }

            $check = $this->evaluateCourse($course);
            if (! $check['ok']) {
                return [];
            }

            $hash       = $check['hash'];
            $instructor = $check['instructor_user'];
            $snapshot   = $this->snapshot($check['live']);
            if (! $this->announcementDue($state, $hash, $instructor?->id)) {
                return [];
            }

            $firstTime         = (int) $state->announced_version === 0;
            $previous          = $state->announced_snapshot;
            $instructorChanged = ! $firstTime && ($state->announced_instructor_user_id !== null ? (int) $state->announced_instructor_user_id : null) !== $instructor?->id;
            $scheduleChanged   = ! $firstTime && $state->announced_hash !== $hash && $this->meaningfulChange($previous, $snapshot);
            $cause             = $firstTime ? ($state->pending_cause ?? self::CAUSE_SCHEDULE_CHANGED) : self::CAUSE_INSTRUCTOR;

            $rows = [];
            if ($firstTime || $instructorChanged || $scheduleChanged) {
                $version = (int) $state->announced_version + 1;

                if ($instructor !== null && trim((string) $instructor->email) !== '') {
                    if ($firstTime || $instructorChanged) {
                        $rows[] = $this->ledgerRow($courseId, self::TYPE_CONFIRMED, "confirm:{$courseId}:{$instructor->id}:v{$version}", $instructor->id, (string) $instructor->email, $hash,
                            ['kind' => 'confirm', 'cause' => $cause, 'version' => $version, 'schedule' => $snapshot]);
                    } else {
                        $rows[] = $this->ledgerRow($courseId, self::TYPE_UPDATED, "update:{$courseId}:u{$instructor->id}:v{$version}", $instructor->id, (string) $instructor->email, $hash,
                            ['kind' => 'update', 'instructor' => true, 'version' => $version, 'previous' => $previous, 'schedule' => $snapshot]);
                    }
                }

                if ($firstTime || $scheduleChanged) {
                    $rows = array_merge($rows, $this->registrantRows($courseId, $instructor, $hash, $snapshot, $previous, $firstTime, $version));
                }
            }

            $state->forceFill([
                'announced_version'            => $firstTime || $rows !== [] ? (int) $state->announced_version + 1 : (int) $state->announced_version,
                'announced_hash'               => $hash,
                'announced_snapshot'           => $snapshot,
                'announced_instructor_user_id' => $instructor?->id,
                'announced_at'                 => now(),
                'pending_cause'                => null,
            ])->save();

            return $this->insertLedgerRows($rows);
        }, 3);

        foreach (array_chunk($ids, max(1, (int) config('program_journey.delivery_chunk', self::DELIVERY_CHUNK))) as $chunk) {
            DeliverProgramNotificationsJob::dispatch($chunk)->onQueue('emails');
        }

        return count($ids);
    }

    /**
     * The ledger rows of the active registrants who must be told: a registration confirmation (first announcement) or an update (a
     * moved schedule), minus everybody whose ledger rows already say they hold this very schedule.
     *
     * @param  list<array<string, mixed>>  $snapshot
     * @param  array<int, array<string, mixed>>|null  $previous
     * @return list<array<string, mixed>>
     */
    private function registrantRows(int $courseId, ?User $instructor, string $hash, array $snapshot, ?array $previous, bool $firstTime, int $version): array
    {
        // who holds THIS schedule: the LAST schedule message of each recipient says which schedule they read last (A -> B -> A: a
        // recipient who read B does not hold A just because an older message carried it)
        $latest = [];
        ProgramNotification::query()
            ->where('course_id', $courseId)
            ->whereIn('type', [self::TYPE_REGISTRATION, self::TYPE_UPDATED])
            ->orderBy('id')
            ->get(['id', 'recipient_email', 'schedule_hash'])
            ->each(function ($n) use (&$latest) {
                $latest[mb_strtolower((string) $n->recipient_email)] = $n->schedule_hash;
            });
        $holders = collect($latest)->filter(fn ($h) => $h === $hash);

        $rows = [];
        $told = [];
        Registration::query()
            ->where('course_id', $courseId)
            ->whereIn('status', RegistrationStatus::activeEnrollment())
            ->with('user')
            ->orderBy('id')
            ->chunkById(500, function ($registrations) use (&$rows, &$told, $holders, $courseId, $instructor, $hash, $snapshot, $previous, $firstTime, $version) {
                foreach ($registrations as $registration) {
                    $user  = $registration->user;
                    $email = mb_strtolower(trim((string) ($registration->email ?: $user?->email)));
                    if ($email === '' || isset($told[$email]) || ($instructor !== null && $user?->id === $instructor->id)) {
                        continue;
                    }
                    $told[$email] = true;

                    if ($firstTime) {
                        $rows[] = $this->ledgerRow($courseId, self::TYPE_REGISTRATION, 'reg:'.$registration->id, $user?->id, $email, $hash,
                            ['kind' => 'registration', 'registration_id' => $registration->id, 'announcement' => true, 'schedule' => $snapshot]);
                        continue;
                    }
                    if ($holders->has($email)) {
                        continue;   // registered after the change (or already told): their last message carries this schedule
                    }
                    $who = $user ? 'u'.$user->id : 'g'.substr(md5($email), 0, 12);
                    $rows[] = $this->ledgerRow($courseId, self::TYPE_UPDATED, "update:{$courseId}:{$who}:v{$version}", $user?->id, $email, $hash,
                        ['kind' => 'update', 'registration_id' => $registration->id, 'version' => $version, 'previous' => $previous, 'schedule' => $snapshot]);
                }
            });

        return $rows;
    }

    /**
     * Is there anything in the difference between two snapshots that a person still has to act on? A meeting that is over (before AND
     * after the change) is history: moving or deleting it is not worth a message.
     *
     * @param  array<int, array<string, mixed>>|null  $previous
     * @param  list<array<string, mixed>>  $current
     */
    private function meaningfulChange(?array $previous, array $current): bool
    {
        $prev = collect($previous ?? [])->filter(fn ($p) => ($p['status'] ?? ProgramOccurrence::STATUS_SCHEDULED) === ProgramOccurrence::STATUS_SCHEDULED)->keyBy(fn ($p) => (int) ($p['occurrence_id'] ?? 0));
        $cur  = collect($current)->keyBy(fn ($c) => (int) ($c['occurrence_id'] ?? 0));
        $now  = now()->getTimestamp();
        $ts   = fn (?array $row, string $key): int => $row && ! empty($row[$key]) ? (int) \Carbon\CarbonImmutable::parse((string) $row[$key], 'UTC')->getTimestamp() : 0;

        foreach ($prev->keys()->merge($cur->keys())->unique() as $id) {
            $p = $prev->get($id);
            $c = $cur->get($id);
            if ($p && $c && $ts($p, 'starts_at') === $ts($c, 'starts_at') && $ts($p, 'ends_at') === $ts($c, 'ends_at')) {
                continue;
            }
            if (max($ts($p, 'ends_at'), $ts($c, 'ends_at')) > $now) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function ledgerRow(int $courseId, string $type, string $key, ?int $userId, string $email, string $hash, array $payload): array
    {
        return [
            'course_id' => $courseId, 'occurrence_id' => null, 'type' => $type, 'recipient_user_id' => $userId,
            'recipient_email' => mb_substr(mb_strtolower(trim($email)), 0, 191), 'dedupe_key' => mb_substr($key, 0, 190),
            'schedule_hash' => $hash, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => ProgramNotification::PENDING, 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /**
     * Inserts the rows (the UNIQUE dedupe key makes a repeat a no-op) and returns the ids that are waiting to be delivered.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    private function insertLedgerRows(array $rows): array
    {
        $keys = [];
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('program_notifications')->insertOrIgnore($chunk);
            foreach ($chunk as $row) {
                $keys[] = $row['dedupe_key'];
            }
        }

        $ids = [];
        foreach (array_chunk($keys, 400) as $chunk) {
            $ids = array_merge($ids, ProgramNotification::query()->whereIn('dedupe_key', $chunk)->where('status', ProgramNotification::PENDING)->where('attempts', 0)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        return $ids;
    }

    // ── 3. delivery (queued, chunked; also the reconcile command) ────────────

    /**
     * Deliver ledger rows: claim each one (exactly one worker wins), build its mail from the CURRENT schedule and hand it to the
     * sender. A row that cannot be delivered now is marked `failed` with a reason (the reconcile command retries it while it has
     * attempts left); one that no longer applies (the recipient lost the registration / the program) is `skipped` with a reason.
     *
     * @param  iterable<int>  $ids
     * @return array{delivered: int, skipped: int, failed: int, busy: int}
     */
    public function deliverRows(iterable $ids, int $staleAfterMinutes = 10): array
    {
        $out     = ['delivered' => 0, 'skipped' => 0, 'failed' => 0, 'busy' => 0];
        $context = [];

        foreach (ProgramNotification::query()->whereIn('id', collect($ids)->all())->orderBy('id')->get() as $row) {
            if (! ProgramNotificationSender::claim($row, $staleAfterMinutes)) {
                $out['busy']++;
                continue;
            }
            $row = $row->fresh();

            try {
                $outcome = $this->deliverOne($row, $context);
            } catch (Throwable $e) {
                Log::error('program.delivery.exception', ['notification_id' => $row->id, 'error' => $e->getMessage()]);
                ProgramNotificationSender::fail($row, 'exception: '.mb_substr($e->getMessage(), 0, 200));
                $outcome = ProgramNotification::FAILED;
            }

            match ($outcome) {
                ProgramNotification::QUEUED  => $out['delivered']++,
                ProgramNotification::SKIPPED => $out['skipped']++,
                default                      => $out['failed']++,
            };
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $context  per-course data shared by the rows of one call (course, state, meetings)
     * @return string  QUEUED | SKIPPED | FAILED
     */
    private function deliverOne(ProgramNotification $row, array &$context): string
    {
        $payload = is_array($row->payload) ? $row->payload : [];
        $kind    = $payload['kind'] ?? match ($row->type) {
            self::TYPE_CONFIRMED => 'confirm', self::TYPE_UPDATED => 'update', self::TYPE_REGISTRATION => 'registration', default => null,
        };
        if ($kind === null) {
            ProgramNotificationSender::skip($row, 'not_replayable');

            return ProgramNotification::SKIPPED;
        }

        $ctx = $context[$row->course_id] ??= $this->loadContext((int) $row->course_id);
        if ($ctx['course'] === null || $ctx['course']->trashed()) {
            ProgramNotificationSender::skip($row, 'program_gone');

            return ProgramNotification::SKIPPED;
        }
        if (! $ctx['confirmed'] || $ctx['live']->isEmpty()) {
            ProgramNotificationSender::fail($row, 'not_confirmed');   // unpublished for the moment: retried while attempts last

            return ProgramNotification::FAILED;
        }

        /** @var Course $course */
        $course  = $ctx['course'];
        $builder = app(ProgramMailBuilder::class);
        $user    = $row->recipient_user_id ? User::query()->find($row->recipient_user_id) : null;
        $name    = (string) ($user?->name ?? '');

        if ($kind === 'confirm' || ! empty($payload['instructor'])) {
            // the person must still be the program's instructor
            if ($user === null || (int) ($ctx['instructor_user_id'] ?? 0) !== (int) $user->id) {
                ProgramNotificationSender::skip($row, 'instructor_changed');

                return ProgramNotification::SKIPPED;
            }
            $mail = $kind === 'confirm'
                ? $builder->confirmed($course, $ctx['live'], $user, $name, (string) ($payload['cause'] ?? self::CAUSE_SCHEDULE_CHANGED))
                : $builder->updated($course, $ctx['all'], $payload['previous'] ?? null, $user, $name, true);
        } else {
            $registration = ! empty($payload['registration_id']) ? Registration::query()->find($payload['registration_id']) : null;
            if ($registration === null || (int) $registration->course_id !== (int) $course->id || ! $this->isActiveStatus($registration->status)) {
                ProgramNotificationSender::skip($row, 'registration_inactive');

                return ProgramNotification::SKIPPED;
            }
            $user ??= $registration->user_id ? User::query()->find($registration->user_id) : null;
            $name   = trim((string) ($registration->full_name ?: $user?->name));
            $mail   = $kind === 'registration'
                ? $builder->registration($course, $ctx['live'], $user, $name, true)
                : $builder->updated($course, $ctx['all'], $payload['previous'] ?? null, $user, $name, false);
        }

        // whoever reads this message reads the schedule as it is NOW: the ledger records that this is the schedule they hold
        if ($row->schedule_hash !== $ctx['hash']) {
            $row->forceFill(['schedule_hash' => $ctx['hash']])->save();
        }

        // the bell notice is written BEFORE the mail is dispatched, whatever happens to the mail: an address that cannot receive mail, a
        // personal «متوقف» or the central pause stop the EMAIL only (EmailDeliveryPolicy), not the notice inside the platform
        $this->noticeInApp($row, $kind, $payload, $course, $ctx['live'], $user);

        return ProgramNotificationSender::dispatchRow($row, (string) $row->recipient_email, $name, $user?->id, $mail, (string) $mail->program['subject'], (int) $course->id);
    }

    /**
     * The in-platform notice of ONE ledger row (the bell): the new time in the RECIPIENT's zone and a link to the EMC program page, never
     * the external meeting link. Exactly once per row: the notice is keyed to the row's versioned dedupe_key, so a retry of a failed
     * mail, the reconcile command or a second delivery job finds it already there, while the next announced version is a new notice.
     *
     * Who gets one: the instructor (confirm / update) and a registrant with an account (update, or the confirmation of a registrant who
     * signed up before the schedule was confirmed). Not a registration confirmed AFTER the schedule (the platform already notifies that
     * registration) and not a guest. A failure here never blocks the mail.
     *
     * @param  array<string, mixed>  $payload
     * @param  Collection<int, ProgramOccurrence>  $live
     */
    private function noticeInApp(ProgramNotification $row, string $kind, array $payload, Course $course, Collection $live, ?User $user): void
    {
        if ($user === null || $live->isEmpty()) {
            return;
        }
        $isInstructor = $kind === 'confirm' || ! empty($payload['instructor']);
        $confirmed    = $kind === 'confirm' || ($kind === 'registration' && ! empty($payload['announcement']));
        if (! $confirmed && $kind !== 'update') {
            return;
        }

        try {
            $now  = now();
            $next = $live->first(fn (ProgramOccurrence $o) => $o->ends_at->gt($now)) ?? $live->first();
            $line = ProgramMailBuilder::line(RecipientLocalTime::for($next, $user));
            $rest = $live->count() - 1;
            $when = ProgramMailBuilder::kind($course) === 'workshop' || $rest < 1
                ? 'الموعد: '.$line.'.'
                : 'أقرب لقاء: '.$line.($rest === 1 ? ' ولقاء آخر في الجدول.' : " و{$rest} لقاءات أخرى في الجدول.");
            $label = ProgramMailBuilder::kindLabel(ProgramMailBuilder::kind($course));
            $url   = ProgramLinks::programUrl($course);

            if ($confirmed) {
                NotificationService::programScheduleConfirmed($user->id, (int) $course->id, (string) $course->title, $label, $when, (string) $row->dedupe_key, $url, $isInstructor);
            } else {
                NotificationService::programScheduleUpdated($user->id, (int) $course->id, (string) $course->title, $label, $when, (string) $row->dedupe_key, $url);
            }
        } catch (Throwable $e) {
            Log::warning('program.delivery.notice_failed', ['notification_id' => $row->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function loadContext(int $courseId): array
    {
        $course = Course::withTrashed()->find($courseId);
        $state  = $course ? ProgramScheduleState::query()->where('course_id', $courseId)->first() : null;

        return [
            'course'             => $course,
            'confirmed'          => $state?->confirmed_at !== null && $state !== null,
            'hash'               => $state?->schedule_hash,
            'instructor_user_id' => $state?->instructor_user_id,
            'live'               => $course ? ProgramOccurrence::query()->where('course_id', $courseId)->where('status', ProgramOccurrence::STATUS_SCHEDULED)->orderBy('starts_at')->orderBy('id')->get() : collect(),
            'all'                => $course ? ProgramOccurrence::query()->where('course_id', $courseId)->orderBy('starts_at')->orderBy('id')->get() : collect(),
        ];
    }

    private function isActiveStatus(mixed $status): bool
    {
        $value = $status instanceof \BackedEnum ? $status->value : (string) $status;

        return in_array(strtolower(str_replace(' ', '_', $value)), ['registered', 'payment_confirmed'], true);
    }

    // ── registration ─────────────────────────────────────────────────────────

    /**
     * A participant's registration became active (registered / payment confirmed): their confirmation mail, once (`reg:{id}`).
     *
     * Before the schedule is CONFIRMED nothing is said about a schedule: such a participant is covered by the announcement that
     * follows the confirmation.
     */
    public function registrationActivated(Registration $registration): void
    {
        $registration = Registration::query()->find($registration->id);
        if ($registration === null || ! $registration->course_id || ! $this->isActiveStatus($registration->status)) {
            return;   // the registration moved on again before this ran
        }

        $course = Course::query()->find($registration->course_id);
        $state  = $course ? ProgramScheduleState::query()->where('course_id', $course->id)->whereNotNull('confirmed_at')->first() : null;
        if ($course === null || ! ProgramPublication::isPublished((string) $course->status) || $state === null) {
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

        $mail = app(ProgramMailBuilder::class)->registration($course, $live, $user, $name, true);

        ProgramNotificationSender::send(
            self::TYPE_REGISTRATION,
            'reg:'.$registration->id,
            $course,
            null,
            $user,
            $email,
            $name,
            $mail,
            (string) $mail->program['subject'],
            ['kind' => 'registration', 'registration_id' => $registration->id, 'schedule' => $this->snapshot($live)],
            (string) $state->schedule_hash,
        );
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

    // ── dispatchers ──────────────────────────────────────────────────────────

    public static function dispatchCourseChanged(Course $course, string $cause): void
    {
        $before = self::beforeSnapshot($course);   // now, in the save's own hook: the closure below runs after the commit

        DB::afterCommit(function () use ($course, $cause, $before) {
            if (isset(self::$running[$course->id])) {
                return;   // re-entrant: the lifecycle's own writes must not start it again
            }
            self::$running[$course->id] = true;
            try {
                self::$before[(int) $course->id] = $before;
                app(self::class)->courseChanged($course, $cause);
            } catch (Throwable $e) {
                Log::error('program.lifecycle.course_changed_failed', ['course_id' => $course->id, 'cause' => $cause, 'error' => $e->getMessage()]);
            } finally {
                unset(self::$running[$course->id], self::$before[(int) $course->id]);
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
