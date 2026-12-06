<?php

namespace App\Services;

use App\Enums\RegistrationStatus;
use App\Exceptions\ProgramJourneyException;
use App\Models\Attendance;
use App\Models\AttendanceLock;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Support\AttendanceStatus;
use App\Support\ProgramAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Attendance of a program meeting (D7). Three DIFFERENT facts, never merged:
 *
 *   «المسجّلون»        registered   an enrollment that grants access (RegistrationStatus::activeEnrollment), guests without an account included
 *   «حاولوا الانضمام»  tried_join   pressed «انضمام» inside the open window (program_join_attempts) — never attendance
 *   «الحضور المؤكد»    confirmed    a staff member confirmed present | late (program_attendances)
 *
 * Authorization is NOT decided here (ProgramOccurrencePolicy does it); this class only enforces the data rules: a cancelled meeting takes
 * no attendance, only registered participants can be recorded, and an approved sheet is edited by managers only.
 *
 * Every write to program_attendances is mirrored ONE WAY, inside the same transaction, to the legacy `attendances` table for a meeting
 * that came from a curriculum session (course_session_id), so statistics, progress and certificates keep working. Reading falls back
 * to the legacy rows while a meeting has no program rows at all.
 */
class ProgramAttendanceService
{
    public const SOURCE_LEGACY = 'legacy';

    /** Most participants one save may carry. */
    public const MAX_ROWS = 500;

    // ── reading ──────────────────────────────────────────────────────────────

    /**
     * The roster of a meeting: {occurrence, sheet, groups:{registered,tried_join,confirmed}, rows, summary}. `groups` hold the same row
     * objects `rows` does (a row appears in every group it belongs to).
     *
     * @return array<string, mixed>
     */
    public function roster(ProgramOccurrence $occurrence): array
    {
        $registrations = $this->activeRegistrations($occurrence->course_id);
        $attempts      = ProgramJoinAttempt::query()->where('occurrence_id', $occurrence->id)->get()->keyBy('user_id');
        [$attendances, $legacy] = $this->attendanceFor($occurrence);

        $userIds = $registrations->pluck('effective_user_id')->filter()->merge($attempts->keys())->merge($attendances->keys())->unique()->values();
        $users   = User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email'])->keyBy('id');

        $rows = collect();
        $seenUsers = [];

        foreach ($registrations as $registration) {
            $uid = $registration->effective_user_id ? (int) $registration->effective_user_id : null;
            if ($uid !== null) {
                $seenUsers[$uid] = true;
            }
            $user = $uid !== null ? $users->get($uid) : null;

            $rows->push($this->row(
                key: $uid !== null ? "u{$uid}" : "r{$registration->id}",
                userId: $uid,
                registrationId: (int) $registration->id,
                name: $user?->name ?? $registration->full_name,
                email: $user?->email ?? $registration->email,
                registrationStatus: (string) $this->statusValue($registration->status),
                isRegistered: true,
                readOnly: $uid === null,
                attempt: $uid !== null ? $attempts->get($uid) : null,
                attendance: $uid !== null ? $attendances->get($uid) : null,
                legacy: $legacy,
            ));
        }

        // someone who joined or was confirmed but whose enrollment no longer grants access: shown, honestly marked as not registered
        foreach ($userIds as $uid) {
            if (isset($seenUsers[(int) $uid])) {
                continue;
            }
            $user = $users->get($uid);
            $rows->push($this->row(
                key: "u{$uid}",
                userId: (int) $uid,
                registrationId: null,
                name: $user?->name,
                email: $user?->email,
                registrationStatus: null,
                isRegistered: false,
                readOnly: false,
                attempt: $attempts->get($uid),
                attendance: $attendances->get($uid),
                legacy: $legacy,
            ));
        }

        $rows = $rows->sortBy(fn (array $r) => mb_strtolower((string) ($r['name'] ?? '')).'|'.$r['key'])->values();

        $groups = [
            'registered' => $rows->filter(fn (array $r) => $r['is_registered'])->values()->all(),
            'tried_join' => $rows->filter(fn (array $r) => $r['join_attempt'] !== null)->values()->all(),
            'confirmed'  => $rows->filter(fn (array $r) => $r['attendance'] !== null && in_array($r['attendance']['status'], ProgramAttendance::ATTENDED, true))->values()->all(),
        ];

        return [
            'occurrence' => $occurrence->toApi(),
            'sheet'      => $this->sheetPayload($occurrence),
            'groups'     => $groups,
            'rows'       => $rows->all(),
            'summary'    => [
                'registered' => count($groups['registered']),
                'tried_join' => count($groups['tried_join']),
                'confirmed'  => count($groups['confirmed']),
            ],
        ];
    }

    /**
     * `legacy_locked`: a DRAFT sheet whose rows were already saved (and locked) by the old instructor attendance screen. Its rows can no
     * longer be edited except by programs management; what is left to do is to review and approve it («اعتماد الكشف»).
     *
     * @return array{status: string, approved_at: string|null, approved_by: array{id: int, name: string}|null, legacy_locked: bool}
     */
    public function sheetPayload(ProgramOccurrence $occurrence): array
    {
        $sheet  = ProgramAttendanceSheet::query()->with('approver:id,name')->where('occurrence_id', $occurrence->id)->first();
        $status = $sheet?->status ?? ProgramAttendanceSheet::DRAFT;

        return [
            'status'        => $status,
            'approved_at'   => $sheet?->approved_at?->clone()->utc()->toIso8601ZuluString(),
            'approved_by'   => $sheet?->approver ? ['id' => (int) $sheet->approver->id, 'name' => (string) $sheet->approver->name] : null,
            'legacy_locked' => $status !== ProgramAttendanceSheet::APPROVED && $this->isLegacyLocked($occurrence),
        ];
    }

    public function isApproved(ProgramOccurrence $occurrence): bool
    {
        return ProgramAttendanceSheet::query()->where('occurrence_id', $occurrence->id)->where('status', ProgramAttendanceSheet::APPROVED)->exists();
    }

    // ── writing ──────────────────────────────────────────────────────────────

    /**
     * Confirms attendance rows (`sheet` = from the roll-call sheet, `direct` = staff recorded a registered participant who is in the
     * meeting). Idempotent per (meeting, participant): the latest row wins.
     *
     * @param  list<array{user_id: int, status: string, source?: string|null, notes?: string|null}>  $rows
     *
     * @throws ProgramJourneyException
     */
    public function record(ProgramOccurrence $occurrence, User $actor, array $rows, bool $actorIsManager): void
    {
        $this->assertOpenForWriting($occurrence);

        if (count($rows) > self::MAX_ROWS) {
            throw new ProgramJourneyException('TOO_MANY_ROWS', 'عدد الصفوف أكبر من الحد المسموح في الحفظ الواحد ('.self::MAX_ROWS.').', 422);
        }

        // one row per participant: the LAST one of the request wins (a duplicate user_id never writes twice)
        $rows = collect($rows)->keyBy(fn (array $row) => (int) $row['user_id'])->values()->all();

        $registeredIds = $this->activeRegistrations($occurrence->course_id)->pluck('effective_user_id')->filter()->map(fn ($id) => (int) $id)->all();
        $invalid = collect($rows)->pluck('user_id')->map(fn ($id) => (int) $id)->reject(fn (int $id) => in_array($id, $registeredIds, true))->unique()->values();
        if ($invalid->isNotEmpty()) {
            throw new ProgramJourneyException('NOT_REGISTERED', 'بعض المشاركين غير مسجّلين في هذا البرنامج، فلا يمكن تسجيل حضورهم.', 422, ['invalid_user_ids' => $invalid->all()]);
        }

        DB::transaction(function () use ($occurrence, $actor, $rows, $actorIsManager) {
            $this->lockOccurrence($occurrence);
            $sheet = $this->sheetFor($occurrence);

            if ($sheet->isApproved() && ! $actorIsManager) {
                throw new ProgramJourneyException('ATTENDANCE_SHEET_APPROVED', 'تم اعتماد كشف الحضور ولا يمكن تعديله إلا من فريق البرامج.', 423);
            }

            // the legacy instructor screen locks a meeting after its first save: that lock binds everyone but a manager
            if (! $actorIsManager && $this->isLegacyLocked($occurrence)) {
                throw new ProgramJourneyException('ATTENDANCE_LOCKED', 'تم حفظ الحضور مسبقًا ولا يمكن تعديله إلا من فريق البرامج.', 423);
            }

            $now = now();
            $stamp = $now->format('Y-m-d H:i:s');
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'occurrence_id' => $occurrence->id,
                    'user_id'       => (int) $row['user_id'],
                    'status'        => (string) $row['status'],
                    'source'        => ($row['source'] ?? null) === ProgramAttendance::SOURCE_DIRECT ? ProgramAttendance::SOURCE_DIRECT : ProgramAttendance::SOURCE_SHEET,
                    'confirmed_by'  => $actor->id,
                    'confirmed_at'  => $stamp,
                    'notes'         => isset($row['notes']) && $row['notes'] !== '' ? (string) $row['notes'] : null,
                    'created_at'    => $stamp,
                    'updated_at'    => $stamp,
                ];
            }

            // ONE statement for the whole sheet (unique key occurrence + user), not a read and a write per participant
            ProgramAttendance::query()->upsert($payload, ['occurrence_id', 'user_id'], ['status', 'source', 'confirmed_by', 'confirmed_at', 'notes', 'updated_at']);

            $this->mirrorToLegacy($occurrence, $payload, $now);
        });
    }

    /**
     * Approves the sheet of a meeting (idempotent: the first approval's approver and time stay). After it only managers edit the rows.
     *
     * @throws ProgramJourneyException
     */
    public function approve(ProgramOccurrence $occurrence, User $actor, bool $actorIsManager = false): ProgramAttendanceSheet
    {
        $this->assertOpenForWriting($occurrence);

        return DB::transaction(function () use ($occurrence, $actor, $actorIsManager) {
            $this->lockOccurrence($occurrence);
            $sheet = $this->sheetFor($occurrence);

            if ($sheet->isApproved()) {
                return $sheet;
            }

            // a sheet cannot be signed off before the meeting began (a manager may close a past, empty meeting; nobody a future empty one)
            if ($occurrence->starts_at !== null && $occurrence->starts_at->isFuture()) {
                if (! $actorIsManager) {
                    throw new ProgramJourneyException('MEETING_NOT_STARTED', 'لا يمكن اعتماد كشف الحضور قبل بدء اللقاء.', 422);
                }
                if (! ProgramAttendance::query()->where('occurrence_id', $occurrence->id)->exists()) {
                    throw new ProgramJourneyException('EMPTY_SHEET', 'لا يمكن اعتماد كشف فارغ للقاء لم يبدأ بعد.', 422);
                }
            }

            // a sheet the old screen saved and locked BEFORE this meeting entered the journey (a backfilled meeting) was already announced
            // by that screen at the time («تم تسجيل حضورك» per save): approving it now records the decision and tells nobody again
            $announcedByTheOldScreen = $this->lockedBeforeTheJourney($occurrence);

            $sheet->forceFill(['status' => ProgramAttendanceSheet::APPROVED, 'approved_by' => $actor->id, 'approved_at' => now()])->save();
            $this->lockLegacy($occurrence, $actor);
            // after the approval is COMMITTED: a notice must never describe an approval that a later failure rolls back
            // (announceApproval swallows and logs its own failures, so it cannot break the request after the commit either)
            if (! $announcedByTheOldScreen) {
                DB::afterCommit(fn () => $this->announceApproval($occurrence, $actor));
            }

            return $sheet;
        });
    }

    /**
     * The attendance notices of a meeting that belongs to the program journey are sent HERE, once, when its sheet is approved (never per
     * save or per correction): «تم تسجيل حضورك» to each recorded participant, the repeated-absence / low-attendance / recovered notices of
     * the same students, and «تم إنهاء تسجيل الحضور» to the course instructor when somebody else approved. Every notice carries a persistent
     * idempotency key built from (meeting, participant, kind), so nothing can be sent twice, and a correction after approval sends nothing.
     * A failure here is logged, never fatal to the approval itself.
     */
    private function announceApproval(ProgramOccurrence $occurrence, User $actor): void
    {
        try {
            $course = Course::withTrashed()->with('instructor:id,user_id')->find($occurrence->course_id);
            if ($course === null) {
                return;
            }

            [$rows] = $this->attendanceFor($occurrence);
            if ($rows->isEmpty()) {
                return;
            }

            $courseTitle  = (string) $course->title;
            $sessionTitle = trim((string) $occurrence->title) !== '' ? (string) $occurrence->title : 'اللقاء';
            $courseId     = (int) $course->id;
            $key          = fn (int $userId, string $kind): string => "program-attendance-approved:{$occurrence->id}:{$userId}:{$kind}";

            $settings        = app(AttendanceSettingsService::class);
            $stats           = app(AttendanceStatisticsService::class);
            $absenceLimit    = (int) $settings->get('repeated_absence_threshold');
            $lowAttendance   = $settings->get('low_attendance_notification_threshold');

            // the legacy rows of these students in this course: percentage before this meeting and after it (a meeting with no legacy
            // row, e.g. a one-session workshop, leaves both equal and so crosses nothing)
            $userIds    = $rows->keys()->map(fn ($id) => (int) $id)->all();
            $legacyRows = Attendance::query()->whereIn('user_id', $userIds)
                ->where(function ($q) use ($courseId) {
                    $q->whereHas('session', fn ($q2) => $q2->where('course_id', $courseId))
                        ->orWhereHas('courseSession', fn ($q2) => $q2->where('course_id', $courseId));
                })->get(['id', 'user_id', 'status', 'session_id', 'course_session_id'])->groupBy('user_id');
            $isThisMeeting = fn (Attendance $a): bool => ($occurrence->course_session_id !== null && (int) $a->course_session_id === (int) $occurrence->course_session_id)
                || ($occurrence->lms_session_id !== null && (int) $a->session_id === (int) $occurrence->lms_session_id);

            foreach ($rows as $userId => $row) {
                $userId = (int) $userId;
                $status = (string) $row->status;

                NotificationService::attendanceMarked($userId, $courseTitle, $sessionTitle, $status, $courseId, $key($userId, 'marked'));

                if ($status === AttendanceStatus::ABSENT && $absenceLimit > 0
                    && $stats->forStudent($userId, $courseId)['current_absence_streak'] === $absenceLimit) {
                    NotificationService::repeatedAbsence($userId, $courseTitle, $absenceLimit, $courseId, $key($userId, 'absence'));
                }

                $after = $legacyRows->get($userId, collect());
                if ($after->isNotEmpty() && $lowAttendance !== null) {
                    $before = $stats->computeFromRows($after->reject($isThisMeeting)->values());
                    $now    = $stats->computeFromRows($after->values());
                    $wasBelow = $before['attendance_percentage'] < $lowAttendance && $before['total'] > 0;
                    $isBelow  = $now['attendance_percentage'] < $lowAttendance;

                    if (! $wasBelow && $isBelow) {
                        NotificationService::lowAttendanceWarning($userId, $courseTitle, $now['attendance_percentage'], $courseId, $key($userId, 'low'));
                    } elseif ($wasBelow && ! $isBelow) {
                        NotificationService::attendanceRecovered($userId, $courseTitle, $now['attendance_percentage'], $courseId, $key($userId, 'recovered'));
                    }
                }
            }

            $instructorUserId = $course->instructor?->user_id;
            if ($instructorUserId && (int) $instructorUserId !== (int) $actor->id) {
                NotificationService::classAttendanceCompleted(
                    (int) $instructorUserId, $courseTitle, $sessionTitle,
                    $rows->where('status', AttendanceStatus::PRESENT)->count(), $rows->count(), $courseId,
                    "program-attendance-approved:{$occurrence->id}:{$instructorUserId}:completed",
                );
            }
        } catch (\Throwable $e) {
            Log::warning('program attendance approval notices failed', ['occurrence_id' => $occurrence->id, 'error' => $e->getMessage()]);
        }
    }

    // ── statistics ───────────────────────────────────────────────────────────

    /**
     * Per-meeting counts and the number of DIFFERENT participants confirmed (present | late) in at least one meeting.
     *
     * @return array{registered: int, unique_attended: int, occurrences: array<int, array{registered: int, tried_join: int, confirmed: int, sheet_status: string}>}
     */
    public function statsForCourse(Course|int $course): array
    {
        $courseId    = $course instanceof Course ? $course->id : $course;
        $occurrences = ProgramOccurrence::query()->where('course_id', $courseId)->orderBy('starts_at')->orderBy('id')->get();
        $ids         = $occurrences->pluck('id');

        $registered = $this->activeRegistrations($courseId)->count();

        $tried  = ProgramJoinAttempt::query()->whereIn('occurrence_id', $ids)->selectRaw('occurrence_id, COUNT(*) as c')->groupBy('occurrence_id')->pluck('c', 'occurrence_id');
        $sheets = ProgramAttendanceSheet::query()->whereIn('occurrence_id', $ids)->pluck('status', 'occurrence_id');

        $programRows = ProgramAttendance::query()->whereIn('occurrence_id', $ids)->get(['occurrence_id', 'user_id', 'status']);
        $withProgramRows = $programRows->pluck('occurrence_id')->unique()->flip();

        /** @var array<int, array<int, true>> $attended  occurrence id => set of user ids */
        $attended = [];
        foreach ($programRows->whereIn('status', ProgramAttendance::ATTENDED) as $row) {
            $attended[(int) $row->occurrence_id][(int) $row->user_id] = true;
        }

        // meetings that still have no program rows read the legacy ones
        $legacyOccurrences = $occurrences->filter(fn (ProgramOccurrence $o) => $o->course_session_id !== null && ! $withProgramRows->has($o->id));
        if ($legacyOccurrences->isNotEmpty()) {
            $byCourseSession = $legacyOccurrences->keyBy('course_session_id');
            $legacyRows = Attendance::query()->whereIn('course_session_id', $byCourseSession->keys())->whereIn('status', ProgramAttendance::ATTENDED)->get(['course_session_id', 'user_id']);
            foreach ($legacyRows as $row) {
                $attended[(int) $byCourseSession[$row->course_session_id]->id][(int) $row->user_id] = true;
            }
        }

        $perOccurrence = [];
        foreach ($occurrences as $occurrence) {
            $perOccurrence[(int) $occurrence->id] = [
                'registered'   => $registered,
                'tried_join'   => (int) ($tried[$occurrence->id] ?? 0),
                'confirmed'    => count($attended[(int) $occurrence->id] ?? []),
                'sheet_status' => (string) ($sheets[$occurrence->id] ?? ProgramAttendanceSheet::DRAFT),
            ];
        }

        $unique = collect($attended)->flatMap(fn (array $set) => array_keys($set))->unique()->count();

        return ['registered' => $registered, 'unique_attended' => $unique, 'occurrences' => $perOccurrence];
    }

    // ── internals ────────────────────────────────────────────────────────────

    /** @throws ProgramJourneyException */
    private function assertOpenForWriting(ProgramOccurrence $occurrence): void
    {
        if ($occurrence->isCancelled()) {
            throw new ProgramJourneyException('OCCURRENCE_CANCELLED', 'هذا اللقاء ملغى، فلا يُسجَّل له حضور.', 422);
        }
    }

    private function lockOccurrence(ProgramOccurrence $occurrence): void
    {
        // a row lock on the meeting serializes two simultaneous saves / an approval racing an edit (a no-op on SQLite)
        ProgramOccurrence::query()->whereKey($occurrence->id)->lockForUpdate()->value('id');
    }

    private function sheetFor(ProgramOccurrence $occurrence): ProgramAttendanceSheet
    {
        try {
            return ProgramAttendanceSheet::query()->firstOrCreate(['occurrence_id' => $occurrence->id], ['status' => ProgramAttendanceSheet::DRAFT]);
        } catch (UniqueConstraintViolationException) {
            return ProgramAttendanceSheet::query()->where('occurrence_id', $occurrence->id)->firstOrFail();
        }
    }

    /**
     * Active enrollments of a program, one per participant (the newest when a person has several), guests without an account kept one
     * per registration.
     *
     * @return Collection<int, Registration>
     */
    private function activeRegistrations(int $courseId): Collection
    {
        $registrations = Registration::query()
            ->where('course_id', $courseId)
            ->whereIn('status', RegistrationStatus::activeEnrollment())
            ->orderByDesc('id')
            ->get();

        // the shared identity rule: the registration's account, else the verified account with the same e-mail (a guest who opened one)
        $effective = ProgramAccess::effectiveUserIds($registrations);
        foreach ($registrations as $registration) {
            $registration->setAttribute('effective_user_id', $effective[(int) $registration->id] ?? null);
        }

        return $registrations
            ->unique(fn (Registration $r) => $r->effective_user_id ? 'u'.$r->effective_user_id : 'r'.$r->id)
            ->values();
    }

    /**
     * The confirmed rows of a meeting keyed by user id, and whether they came from the legacy table.
     *
     * @return array{0: Collection<int, ProgramAttendance|Attendance>, 1: bool}
     */
    private function attendanceFor(ProgramOccurrence $occurrence): array
    {
        $rows = ProgramAttendance::query()->with('confirmer:id,name')->where('occurrence_id', $occurrence->id)->get();
        if ($rows->isNotEmpty()) {
            return [$rows->keyBy('user_id'), false];
        }

        if ($occurrence->course_session_id === null && $occurrence->lms_session_id === null) {
            return [collect(), false];
        }

        $legacy = Attendance::query()
            ->where(function ($q) use ($occurrence) {
                if ($occurrence->course_session_id !== null) {
                    $q->where('course_session_id', $occurrence->course_session_id);
                }
                if ($occurrence->lms_session_id !== null) {
                    $q->orWhere('session_id', $occurrence->lms_session_id);
                }
            })
            ->get();

        return [$legacy->keyBy('user_id'), true];
    }

    /** @param ProgramJoinAttempt|null $attempt @param ProgramAttendance|Attendance|null $attendance @return array<string, mixed> */
    private function row(string $key, ?int $userId, ?int $registrationId, ?string $name, ?string $email, ?string $registrationStatus, bool $isRegistered, bool $readOnly, ?ProgramJoinAttempt $attempt, mixed $attendance, bool $legacy): array
    {
        return [
            'key'                 => $key,
            'user_id'             => $userId,
            'registration_id'     => $registrationId,
            'name'                => $name,
            'email'               => $email,
            'registration_status' => $registrationStatus,
            'is_registered'       => $isRegistered,
            'read_only'           => $readOnly,
            'join_attempt'        => $attempt ? [
                'count'    => (int) $attempt->attempts_count,
                'first_at' => $attempt->first_attempt_at?->clone()->utc()->toIso8601ZuluString(),
                'last_at'  => $attempt->last_attempt_at?->clone()->utc()->toIso8601ZuluString(),
            ] : null,
            'attendance'          => $attendance === null ? null : ($legacy ? [
                'status'       => (string) $attendance->status,
                'source'       => self::SOURCE_LEGACY,
                'notes'        => $attendance->notes,
                'confirmed_by' => null,
                'confirmed_at' => ($attendance->checked_in_at ?? $attendance->created_at)?->clone()->utc()->toIso8601ZuluString(),
            ] : [
                'status'       => (string) $attendance->status,
                'source'       => (string) $attendance->source,
                'notes'        => $attendance->notes,
                'confirmed_by' => $attendance->confirmer ? ['id' => (int) $attendance->confirmer->id, 'name' => (string) $attendance->confirmer->name] : null,
                'confirmed_at' => $attendance->confirmed_at?->clone()->utc()->toIso8601ZuluString(),
            ]),
        ];
    }

    private function statusValue(mixed $status): string
    {
        return $status instanceof \BackedEnum ? (string) $status->value : (string) $status;
    }

    /**
     * One-way mirror into the legacy `attendances` table (statistics, progress, certificates read it). Same transaction as the caller.
     * The curriculum session is loaded ONCE and the rows are written in two statements (existing rows updated by status group, new ones
     * inserted together), not one read-and-write per participant.
     *
     * @param  list<array<string, mixed>>  $payload  the program_attendances rows just written (user_id, status, notes)
     */
    private function mirrorToLegacy(ProgramOccurrence $occurrence, array $payload, \DateTimeInterface $at): void
    {
        if ($occurrence->course_session_id === null || $payload === []) {
            return;
        }

        $classGroupId = CourseSession::withTrashed()->whereKey($occurrence->course_session_id)->value('class_group_id');
        $stamp        = $at->format('Y-m-d H:i:s');

        $userIds  = array_map(fn (array $r) => (int) $r['user_id'], $payload);
        $existing = Attendance::query()->where('course_session_id', $occurrence->course_session_id)->whereIn('user_id', $userIds)->pluck('id', 'user_id');

        $inserts = [];
        foreach ($payload as $row) {
            $status = (string) $row['status'];
            $values = [
                'session_id'     => null,
                'class_group_id' => $classGroupId,
                'status'         => $status,
                'notes'          => $row['notes'],
                'checked_in_at'  => in_array($status, ProgramAttendance::ATTENDED, true) ? $stamp : null,
                'updated_at'     => $stamp,
            ];

            if ($existing->has((int) $row['user_id'])) {
                Attendance::query()->whereKey($existing[(int) $row['user_id']])->update($values);
            } else {
                $inserts[] = $values + ['course_session_id' => $occurrence->course_session_id, 'user_id' => (int) $row['user_id'], 'created_at' => $stamp];
            }
        }

        if ($inserts !== []) {
            Attendance::query()->insert($inserts);
        }
    }

    /** The legacy instructor screen's lock of this meeting's curriculum / live session (its first save locks it). */
    private function isLegacyLocked(ProgramOccurrence $occurrence): bool
    {
        if ($occurrence->course_session_id === null && $occurrence->lms_session_id === null) {
            return false;
        }

        return AttendanceLock::query()->where(function ($q) use ($occurrence) {
            if ($occurrence->course_session_id !== null) {
                $q->where('course_session_id', $occurrence->course_session_id);
            }
            if ($occurrence->lms_session_id !== null) {
                $q->orWhere('session_id', $occurrence->lms_session_id);
            }
        })->exists();
    }

    /** The old screen's lock of this meeting is older than the meeting's place in the journey (the occurrence was backfilled after it). */
    private function lockedBeforeTheJourney(ProgramOccurrence $occurrence): bool
    {
        if ($occurrence->created_at === null || ($occurrence->course_session_id === null && $occurrence->lms_session_id === null)) {
            return false;
        }

        return AttendanceLock::query()->where(function ($q) use ($occurrence) {
            if ($occurrence->course_session_id !== null) {
                $q->where('course_session_id', $occurrence->course_session_id);
            }
            if ($occurrence->lms_session_id !== null) {
                $q->orWhere('session_id', $occurrence->lms_session_id);
            }
        })->where('locked_at', '<', $occurrence->created_at)->exists();
    }

    /** An approved sheet also locks the legacy instructor screen of that curriculum / live session (it would otherwise diverge from the sheet). */
    private function lockLegacy(ProgramOccurrence $occurrence, User $actor): void
    {
        if ($occurrence->course_session_id !== null) {
            AttendanceLock::query()->firstOrCreate(
                ['course_session_id' => $occurrence->course_session_id],
                ['locked_by' => $actor->id, 'locked_at' => now()],
            );
        }

        if ($occurrence->lms_session_id !== null) {
            AttendanceLock::query()->firstOrCreate(
                ['session_id' => $occurrence->lms_session_id],
                ['locked_by' => $actor->id, 'locked_at' => now()],
            );
        }
    }
}
