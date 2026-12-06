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
use Illuminate\Support\Facades\Gate;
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

    /** Any manual write to a workshop sheet (round 4): its attendance is recorded by the accepted join itself, finally. */
    public const WORKSHOP_ATTENDANCE_AUTOMATIC = 'WORKSHOP_ATTENDANCE_AUTOMATIC';
    public const WORKSHOP_ATTENDANCE_AUTOMATIC_AR = 'حضور الورشة يُسجَّل تلقائيًا عند الانضمام عبر EMC، ولا يُعدَّل يدويًا.';

    public const MODE_AUTO   = 'auto';     // workshop
    public const MODE_MANUAL = 'manual';   // course

    /** Row `state` values that are not an attendance status. */
    public const STATE_UNMARKED       = 'unmarked';         // course, no status yet
    public const STATE_NOT_JOINED_YET = 'not_joined_yet';   // workshop, no attendance, the meeting has not ended
    public const STATE_NOT_JOINED     = 'not_joined';       // workshop, no attendance, the meeting ended

    // ── reading ──────────────────────────────────────────────────────────────

    /** A one-session workshop (the access rule, ProgramAccess::isOneSession): its attendance is automatic (mode `auto`). */
    public function isWorkshop(ProgramOccurrence $occurrence): bool
    {
        return ProgramAccess::oneSessionCourseIds([(int) $occurrence->course_id]) !== [];
    }

    /** upcoming | live | ended | cancelled, on the server clock. */
    public function meetingState(ProgramOccurrence $occurrence): string
    {
        if ($occurrence->isCancelled()) {
            return 'cancelled';
        }
        $now = now();
        if ($occurrence->starts_at !== null && $occurrence->starts_at->greaterThan($now)) {
            return 'upcoming';
        }
        if ($occurrence->ends_at !== null && $occurrence->ends_at->lessThan($now)) {
            return 'ended';
        }

        return 'live';
    }

    /**
     * The roster of a meeting: {occurrence, mode, kind, can_edit, can_save, meeting_state, sheet, groups:{registered,tried_join,confirmed},
     * rows, summary}. `groups` hold the same row objects `rows` does (a row appears in every group it belongs to). `can_edit` / `can_save`
     * are decided for `$viewer` (false without one).
     *
     * @return array<string, mixed>
     */
    public function roster(ProgramOccurrence $occurrence, ?User $viewer = null): array
    {
        $workshop     = $this->isWorkshop($occurrence);
        $meetingState = $this->meetingState($occurrence);
        $sheet        = $this->sheetPayload($occurrence, $workshop);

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

        // the round-4 card fields: a state for every row (an attendance status, or why there is none), the first accepted join, the source,
        // and `markable`: whether this person may be marked on this meeting (registered with an account, and on a class-scoped meeting an
        // active member of that class; the same set record() accepts and a confirmed save must cover)
        $joinOver    = in_array($meetingState, ['ended', 'cancelled'], true);
        $markableIds = array_flip($this->markableUserIds($occurrence));
        $rows = $rows->map(function (array $r) use ($workshop, $joinOver, $markableIds) {
            $r['markable'] = $r['user_id'] !== null && isset($markableIds[(int) $r['user_id']]);
            $r['state'] = $r['attendance'] !== null
                ? (string) $r['attendance']['status']
                : ($workshop ? ($joinOver ? self::STATE_NOT_JOINED : self::STATE_NOT_JOINED_YET) : self::STATE_UNMARKED);
            $r['joined_at'] = $r['join_attempt']['first_at'] ?? null;
            $r['source']    = $r['attendance']['source'] ?? null;

            return $r;
        });

        $rows = $rows->sortBy(fn (array $r) => mb_strtolower((string) ($r['name'] ?? '')).'|'.$r['key'])->values();

        $groups = [
            'registered' => $rows->filter(fn (array $r) => $r['is_registered'])->values()->all(),
            'tried_join' => $rows->filter(fn (array $r) => $r['join_attempt'] !== null)->values()->all(),
            'confirmed'  => $rows->filter(fn (array $r) => $r['attendance'] !== null && in_array($r['attendance']['status'], ProgramAttendance::ATTENDED, true))->values()->all(),
        ];

        // registered participants WITH an account and no status: the ones a confirmed course save must still mark, and a workshop's «لم ينضم»
        $markable = $workshop ? [] : array_keys($markableIds);
        $unmarkedRegistered = $rows->filter(fn (array $r) => $r['is_registered'] && $r['user_id'] !== null && $r['attendance'] === null && in_array((int) $r['user_id'], $markable, true))->count();
        $notAttendedRegistered = $rows->filter(fn (array $r) => $r['is_registered'] && $r['user_id'] !== null
            && ! ($r['attendance'] !== null && in_array($r['attendance']['status'], ProgramAttendance::ATTENDED, true)))->count();

        $canEdit = ! $workshop && $meetingState !== 'cancelled' && $viewer !== null
            && Gate::forUser($viewer)->allows('recordAttendance', $occurrence)
            && (! $sheet['legacy_locked'] || ProgramAccess::canManage($viewer));

        return [
            'occurrence'    => $occurrence->toApi(),
            'mode'          => $workshop ? self::MODE_AUTO : self::MODE_MANUAL,
            'kind'          => $workshop ? 'workshop' : 'course',
            'can_edit'      => $canEdit,
            'can_save'      => $canEdit,
            'meeting_state' => $meetingState,
            'sheet'         => $sheet,
            'groups'        => $groups,
            'rows'          => $rows->all(),
            'summary'       => [
                'registered' => count($groups['registered']),
                'tried_join' => count($groups['tried_join']),
                'confirmed'  => count($groups['confirmed']),
                // present = present | late (the «الحضور المؤكد» rule); the counts that do not apply to this kind are 0
                'present'    => count($groups['confirmed']),
                'absent'     => $rows->filter(fn (array $r) => $r['attendance'] !== null && $r['attendance']['status'] === ProgramAttendance::ABSENT)->count(),
                'unmarked'   => $workshop ? 0 : $unmarkedRegistered,
                'not_joined' => $workshop ? $notAttendedRegistered : 0,
            ],
        ];
    }

    /**
     * `legacy_locked`: a DRAFT sheet whose rows were already saved (and locked) by the old instructor attendance screen. Its rows can no
     * longer be edited except by programs management; what is left to do is to review and approve it («اعتماد الكشف»).
     * Round 4: `confirmed` (a course sheet saved and confirmed = approved), `confirmed_at` / `confirmed_by` (aliases of approved_*, null
     * for a workshop, whose attendance has no sheet approval), `awaiting_save` (a course meeting that started and is not confirmed yet).
     *
     * @return array{status: string, approved_at: string|null, approved_by: array{id: int, name: string}|null, legacy_locked: bool, confirmed: bool, confirmed_at: string|null, confirmed_by: array{id: int, name: string}|null, awaiting_save: bool}
     */
    public function sheetPayload(ProgramOccurrence $occurrence, ?bool $workshop = null): array
    {
        $workshop ??= $this->isWorkshop($occurrence);
        $sheet  = ProgramAttendanceSheet::query()->with('approver:id,name')->where('occurrence_id', $occurrence->id)->first();
        $status = $sheet?->status ?? ProgramAttendanceSheet::DRAFT;

        $approvedAt = $sheet?->approved_at?->clone()->utc()->toIso8601ZuluString();
        $approvedBy = $sheet?->approver ? ['id' => (int) $sheet->approver->id, 'name' => (string) $sheet->approver->name] : null;
        $confirmed  = ! $workshop && $status === ProgramAttendanceSheet::APPROVED;
        $started    = $occurrence->starts_at !== null && ! $occurrence->starts_at->isFuture();

        return [
            'status'        => $status,
            'approved_at'   => $approvedAt,
            'approved_by'   => $approvedBy,
            'legacy_locked' => $status !== ProgramAttendanceSheet::APPROVED && $this->isLegacyLocked($occurrence),
            'confirmed'     => $confirmed,
            'confirmed_at'  => $workshop ? null : $approvedAt,
            'confirmed_by'  => $workshop ? null : $approvedBy,
            'awaiting_save' => ! $workshop && ! $confirmed && $started && ! $occurrence->isCancelled(),
        ];
    }

    public function isApproved(ProgramOccurrence $occurrence): bool
    {
        return ProgramAttendanceSheet::query()->where('occurrence_id', $occurrence->id)->where('status', ProgramAttendanceSheet::APPROVED)->exists();
    }

    // ── writing ──────────────────────────────────────────────────────────────

    /**
     * A workshop participant whose «انضم الآن» the server just ACCEPTED (ProgramJoinService::join, inside its transaction): recorded
     * `present`, source `emc`, confirmed_by null, confirmed_at = that first accepted join. Once and finally:
     *   - no row yet          -> inserted (INSERT IGNORE on the unique key occurrence + user: two simultaneous joins write one row);
     *   - present / late row  -> left exactly as it is (a later join changes nothing, nothing is ever downgraded or overwritten);
     *   - absent / excused row (set by hand before the join was automatic, any source) -> becomes present / emc: the server saw this
     *     person join (product decision, r5). The row it replaces is NOT lost: its previous status, source, confirmed_by, confirmed_at
     *     and notes go to the audit log (audit_logs via AuditLogService: action UPDATE, entity ProgramAttendance + id, old_values /
     *     new_values, metadata reason `emc_join_upgrade` + occurrence / user / first join time; the actor is the participant whose own
     *     join changed it: a join is refused while an administrator is impersonating, 403 IMPERSONATION_READ_ONLY). The row's own notes
     *     are kept as they were.
     *   - no program row but a hand-set absent / excused LEGACY row (`attendances` of this curriculum session, the meeting still read
     *     through the legacy fallback) -> the program row is inserted present / emc and the same audit entry is written, its old_values
     *     taken from that legacy row (source `legacy`, confirmed_by null, confirmed_at = its checked_in_at or created_at).
     *   The history entry is written INSIDE the join's transaction, deliberately: the upgrade and its history are stored together or not
     *   at all (the product owner asked for the history to be kept, so a failing audit write fails the join rather than lose it).
     *   The legacy `attendances` mirror changes only that user's row of this curriculum session: status present, checked_in_at = the
     *   first accepted join, its notes left exactly as they were; nothing else in the legacy table is deleted or rewritten, and the
     *   legacy row's previous value is in the same audit entry (`legacy_before`).
     *   An upgrade can only come from an ACCEPTED join, i.e. inside the meeting window: the workshop is live, so its evaluation is not
     *   due yet and this is never retroactive (an ended workshop with old absent rows gets no new presence and no invitation).
     */
    public function recordJoinPresence(ProgramOccurrence $occurrence, User $user, \DateTimeInterface $firstJoinAt): void
    {
        $stamp = $firstJoinAt->format('Y-m-d H:i:s');
        $now   = now()->format('Y-m-d H:i:s');
        $row   = [
            'occurrence_id' => $occurrence->id,
            'user_id'       => $user->id,
            'status'        => ProgramAttendance::PRESENT,
            'source'        => ProgramAttendance::SOURCE_EMC,
            'confirmed_by'  => null,
            'confirmed_at'  => $stamp,
            'notes'         => null,
        ];

        // the participant's legacy row of this curriculum session, read BEFORE anything is written (the mirror changes it below)
        $legacy = $occurrence->course_session_id !== null
            ? Attendance::query()->where('course_session_id', $occurrence->course_session_id)->where('user_id', $user->id)->lockForUpdate()->first()
            : null;

        $written = ProgramAttendance::query()->insertOrIgnore([$row + ['created_at' => $now, 'updated_at' => $now]]);
        if ($written > 0) {
            // a new program row over a hand-set absent / excused LEGACY row: that legacy state is the history of this upgrade
            if ($legacy !== null && ! in_array((string) $legacy->status, ProgramAttendance::ATTENDED, true)) {
                $id = (int) ProgramAttendance::query()->where('occurrence_id', $occurrence->id)->where('user_id', $user->id)->value('id');
                $at = $legacy->checked_in_at ?? $legacy->created_at;
                $this->auditJoinUpgrade($occurrence, $user, $id, [
                    'status'       => (string) $legacy->status,
                    'source'       => self::SOURCE_LEGACY,
                    'confirmed_by' => null,
                    'confirmed_at' => $at !== null ? \Carbon\Carbon::parse($at)->utc()->format('Y-m-d H:i:s') : null,
                    'notes'        => $legacy->notes,
                ], $stamp, $legacy);
            }
        } else {
            $previous = ProgramAttendance::query()
                ->where('occurrence_id', $occurrence->id)->where('user_id', $user->id)
                ->whereNotIn('status', ProgramAttendance::ATTENDED)
                ->lockForUpdate()->first();
            if ($previous !== null) {
                $written = ProgramAttendance::query()->whereKey($previous->id)
                    ->whereNotIn('status', ProgramAttendance::ATTENDED)
                    ->update(['status' => ProgramAttendance::PRESENT, 'source' => ProgramAttendance::SOURCE_EMC, 'confirmed_by' => null, 'confirmed_at' => $stamp, 'updated_at' => $now]);
                if ($written > 0) {
                    $this->auditJoinUpgrade($occurrence, $user, (int) $previous->id, [
                        'status'       => (string) $previous->status,
                        'source'       => (string) $previous->source,
                        'confirmed_by' => $previous->confirmed_by !== null ? (int) $previous->confirmed_by : null,
                        'confirmed_at' => $previous->confirmed_at?->clone()->utc()->format('Y-m-d H:i:s'),
                        'notes'        => $previous->notes,
                    ], $stamp, $legacy);
                }
            }
        }

        if ($written > 0) {
            // the legacy mirror keeps that row's notes, and its checked_in_at is the first accepted join (not the time of this write)
            $this->mirrorToLegacy($occurrence, [$row], now(), keepNotes: true, checkedInAt: $firstJoinAt);
        }
    }

    /**
     * Confirms attendance rows (`sheet` = from the roll-call sheet, `direct` = staff recorded a registered participant who is in the
     * meeting). Idempotent per (meeting, participant): the latest row wins.
     *
     * `$confirmOnSave` (the program-journey attendance API, round 4): a save at / after the meeting's start is the CONFIRMED save. Every
     * registered participant with an account must then have a status in the saved result (else 422 INCOMPLETE_SHEET, nothing written),
     * and the sheet becomes `approved` («محفوظ ومؤكد») in the same transaction, keeping the first confirmer and time. A save before the
     * start stays a draft. The legacy instructor screen passes false (it approves on its own first save after the start).
     *
     * A workshop sheet is never written by hand (409 WORKSHOP_ATTENDANCE_AUTOMATIC): its attendance is recorded by the accepted join.
     *
     * A correction AFTER the sheet was confirmed (a manager changing present -> absent, say) changes the attendance and nothing else
     * about the past: the evaluation eligibility follows the corrected rows (ProgramEvaluationService::stillQualifies, so the form
     * reads `not_eligible` and a submit is 403 NOT_ELIGIBLE), while the «تم تسجيل حضورك» notice already sent at the confirmation stays
     * on record exactly as it was sent (its platform_notifications / program_notifications rows are neither deleted nor rewritten) and
     * no new notice is sent for the correction (approve() announces once per meeting).
     *
     * @param  list<array{user_id: int, status: string, source?: string|null, notes?: string|null}>  $rows
     *
     * @throws ProgramJourneyException
     */
    public function record(ProgramOccurrence $occurrence, User $actor, array $rows, bool $actorIsManager, bool $confirmOnSave = false): void
    {
        $this->assertOpenForWriting($occurrence);
        $this->assertNotWorkshop($occurrence);

        if (count($rows) > self::MAX_ROWS) {
            throw new ProgramJourneyException('TOO_MANY_ROWS', 'عدد الصفوف أكبر من الحد المسموح في الحفظ الواحد ('.self::MAX_ROWS.').', 422);
        }

        // one row per participant: the LAST one of the request wins (a duplicate user_id never writes twice)
        $rows = collect($rows)->keyBy(fn (array $row) => (int) $row['user_id'])->values()->all();

        // registered participants, and for a class-scoped meeting only the active members of that class
        $markableIds = $this->markableUserIds($occurrence);
        $invalid = collect($rows)->pluck('user_id')->map(fn ($id) => (int) $id)->reject(fn (int $id) => in_array($id, $markableIds, true))->unique()->values();
        if ($invalid->isNotEmpty()) {
            throw new ProgramJourneyException('NOT_REGISTERED', 'بعض المشاركين غير مسجّلين في هذا البرنامج (أو ليسوا من صف هذا اللقاء)، فلا يمكن تسجيل حضورهم.', 422, ['invalid_user_ids' => $invalid->all()]);
        }

        DB::transaction(function () use ($occurrence, $actor, $rows, $actorIsManager, $confirmOnSave) {
            $this->lockOccurrence($occurrence);
            $sheet = $this->sheetFor($occurrence);

            if ($sheet->isApproved() && ! $actorIsManager) {
                throw new ProgramJourneyException('ATTENDANCE_SHEET_APPROVED', 'تم اعتماد كشف الحضور ولا يمكن تعديله إلا من فريق البرامج.', 423);
            }

            // the legacy instructor screen locks a meeting after its first save: that lock binds everyone but a manager
            if (! $actorIsManager && $this->isLegacyLocked($occurrence)) {
                throw new ProgramJourneyException('ATTENDANCE_LOCKED', 'تم حفظ الحضور مسبقًا ولا يمكن تعديله إلا من فريق البرامج.', 423);
            }

            // a meeting that still reads the legacy rows: they become its program rows first, so this save keeps the others
            $this->importLegacyRows($occurrence);

            // a row the accepted join recorded (source emc) is final: never overwritten by a sheet
            $fromEmc = ProgramAttendance::query()->where('occurrence_id', $occurrence->id)->where('source', ProgramAttendance::SOURCE_EMC)
                ->whereIn('user_id', array_map(fn (array $r) => (int) $r['user_id'], $rows))->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values();
            if ($fromEmc->isNotEmpty()) {
                throw new ProgramJourneyException('ATTENDANCE_FROM_EMC', 'حضور هذا المشارك سُجّل تلقائيًا عبر EMC ولا يُعدَّل.', 409, ['user_ids' => $fromEmc->all()]);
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

            // the confirmed save: at / after the start, complete, and the sheet is confirmed with it (a later correction keeps the first
            // confirmer and time, and announces nothing again)
            if ($confirmOnSave && $occurrence->starts_at !== null && ! $occurrence->starts_at->isFuture()) {
                $saved = ProgramAttendance::query()->where('occurrence_id', $occurrence->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
                $this->assertComplete($occurrence, $saved);
                $this->confirmSheet($occurrence, $sheet, $actor);
            }
        });
    }

    /**
     * Approves the sheet of a meeting (idempotent: the first approval's approver and time stay). After it only managers edit the rows.
     * `$requireComplete` (the program-journey API, round 4: «confirm what is saved»): every registered participant with an account must
     * already have a status (else 422 INCOMPLETE_SHEET). A workshop sheet has no approval at all (409 WORKSHOP_ATTENDANCE_AUTOMATIC).
     *
     * @throws ProgramJourneyException
     */
    public function approve(ProgramOccurrence $occurrence, User $actor, bool $actorIsManager = false, bool $requireComplete = false): ProgramAttendanceSheet
    {
        $this->assertOpenForWriting($occurrence);
        $this->assertNotWorkshop($occurrence);

        return DB::transaction(function () use ($occurrence, $actor, $actorIsManager, $requireComplete) {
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

            $this->importLegacyRows($occurrence);

            if ($requireComplete) {
                [$saved] = $this->attendanceFor($occurrence);
                $this->assertComplete($occurrence, $saved->keys()->map(fn ($id) => (int) $id)->all());
            }

            $this->confirmSheet($occurrence, $sheet, $actor);

            return $sheet;
        });
    }

    /** Marks a sheet approved (= confirmed) and schedules its notices. Call inside the caller's transaction, the meeting row locked. */
    private function confirmSheet(ProgramOccurrence $occurrence, ProgramAttendanceSheet $sheet, User $actor): void
    {
        if ($sheet->isApproved()) {
            return;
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
    }

    /**
     * Every registered participant WITH an account has a status among `$savedUserIds`; guests without an account cannot be marked.
     *
     * @param  list<int>  $savedUserIds
     *
     * @throws ProgramJourneyException  INCOMPLETE_SHEET (422) with `missing_user_ids`
     */
    private function assertComplete(ProgramOccurrence $occurrence, array $savedUserIds): void
    {
        $missing = collect($this->markableUserIds($occurrence))->reject(fn (int $id) => in_array($id, $savedUserIds, true))->unique()->sort()->values();

        if ($missing->isNotEmpty()) {
            throw new ProgramJourneyException('INCOMPLETE_SHEET', 'حدّد «حاضر» أو «غائب» لكل مشارك مسجّل قبل حفظ الكشف وتأكيده.', 422, ['missing_user_ids' => $missing->all()]);
        }
    }

    /**
     * Who may be marked on this meeting's sheet (and must be, for a confirmed save): the registered participants with an account, and for
     * a meeting of a class-scoped curriculum session only those who are also ACTIVE members of that class.
     *
     * @return list<int>
     */
    public function markableUserIds(ProgramOccurrence $occurrence): array
    {
        $ids = $this->activeRegistrations($occurrence->course_id)->pluck('effective_user_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();

        $classGroupId = $occurrence->course_session_id !== null
            ? CourseSession::withTrashed()->whereKey($occurrence->course_session_id)->value('class_group_id')
            : null;
        if ($classGroupId !== null) {
            $members = \App\Models\ClassGroupStudent::query()->where('class_group_id', $classGroupId)
                ->whereIn('status', \App\Models\ClassGroupStudent::ACTIVE_STATUSES)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $ids = $ids->filter(fn (int $id) => in_array($id, $members, true))->values();
        }

        return $ids->all();
    }

    /**
     * The first new-path write to a meeting that has legacy `attendances` rows and no program rows copies those rows into
     * program_attendances (source `legacy`, the same statuses the roster shows), inside the caller's transaction, so the sheet, the
     * completeness rule and the roster all read the same rows from then on. Nothing is mirrored back (they came from there).
     */
    private function importLegacyRows(ProgramOccurrence $occurrence): void
    {
        // only a meeting that still reads legacy rows, only the rows of ITS curriculum session (what the evaluation fallback counted, never
        // the lms `session_id` ones), and only people who may be marked on it (registered, and in its class when class-scoped). Any other
        // legacy row stays where it is, readable through attendanceFor() before this first write, never copied.
        if ($occurrence->course_session_id === null || ProgramAttendance::query()->where('occurrence_id', $occurrence->id)->exists()) {
            return;
        }
        $markable = $this->markableUserIds($occurrence);
        if ($markable === []) {
            return;
        }
        $rows = Attendance::query()->where('course_session_id', $occurrence->course_session_id)->whereIn('user_id', $markable)->get()->keyBy('user_id');
        if ($rows->isEmpty()) {
            return;
        }

        $now = now()->format('Y-m-d H:i:s');
        $payload = [];
        foreach ($rows as $userId => $row) {
            $at = $row->checked_in_at ?? $row->created_at;
            $payload[] = [
                'occurrence_id' => $occurrence->id,
                'user_id'       => (int) $userId,
                'status'        => (string) $row->status,
                'source'        => self::SOURCE_LEGACY,
                'confirmed_by'  => null,   // the legacy table keeps no confirmer
                'confirmed_at'  => $at !== null ? \Carbon\Carbon::parse($at)->utc()->format('Y-m-d H:i:s') : $now,
                'notes'         => $row->notes,
                'created_at'    => $now,
                'updated_at'    => $now,
            ];
        }

        ProgramAttendance::query()->insertOrIgnore($payload);
    }

    /** The history of an absent / excused row an accepted EMC join turned into present (see recordJoinPresence). */
    /** @param array{status: string, source: string, confirmed_by: ?int, confirmed_at: ?string, notes: ?string} $old */
    private function auditJoinUpgrade(ProgramOccurrence $occurrence, User $user, int $attendanceId, array $old, string $stamp, ?Attendance $legacy): void
    {
        \App\Services\AuditLogService::log(
            action: 'UPDATE',
            entityType: 'ProgramAttendance',
            entityId: $attendanceId,
            entityName: 'حضور اللقاء #'.$occurrence->id.' للمشارك #'.$user->id,
            oldValues: $old,
            newValues: [
                'status'       => ProgramAttendance::PRESENT,
                'source'       => ProgramAttendance::SOURCE_EMC,
                'confirmed_by' => null,
                'confirmed_at' => $stamp,
            ],
            extra: [
                'reason'         => 'emc_join_upgrade',
                'occurrence_id'  => (int) $occurrence->id,
                'course_id'      => (int) $occurrence->course_id,
                'user_id'        => (int) $user->id,
                'first_join_at'  => $stamp,
                'legacy_before'  => $legacy === null ? null : [
                    'status'        => (string) $legacy->status,
                    'checked_in_at' => $legacy->checked_in_at !== null ? \Carbon\Carbon::parse($legacy->checked_in_at)->utc()->format('Y-m-d H:i:s') : null,
                    'notes'         => $legacy->notes,
                ],
            ],
            description: 'تحويل الحضور إلى «حاضر» تلقائيًا بعد انضمام مقبول عبر EMC (كان: '.$old['status'].' / '.$old['source'].').',
            changedFields: ['status', 'source', 'confirmed_by', 'confirmed_at'],
        );
    }

    /** @throws ProgramJourneyException */
    private function assertNotWorkshop(ProgramOccurrence $occurrence): void
    {
        if ($this->isWorkshop($occurrence)) {
            throw new ProgramJourneyException(self::WORKSHOP_ATTENDANCE_AUTOMATIC, self::WORKSHOP_ATTENDANCE_AUTOMATIC_AR, 409);
        }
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
    /**
     * `$keepNotes`: the legacy row's notes are left as they are (the EMC join carries no notes of its own); `$checkedInAt`: the time
     * recorded as the check-in of an attended row (default `$at`, the time of the write).
     */
    private function mirrorToLegacy(ProgramOccurrence $occurrence, array $payload, \DateTimeInterface $at, bool $keepNotes = false, ?\DateTimeInterface $checkedInAt = null): void
    {
        if ($occurrence->course_session_id === null || $payload === []) {
            return;
        }

        $classGroupId = CourseSession::withTrashed()->whereKey($occurrence->course_session_id)->value('class_group_id');
        $stamp        = $at->format('Y-m-d H:i:s');
        $checkedIn    = ($checkedInAt ?? $at)->format('Y-m-d H:i:s');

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
                'checked_in_at'  => in_array($status, ProgramAttendance::ATTENDED, true) ? $checkedIn : null,
                'updated_at'     => $stamp,
            ];
            if ($keepNotes && $existing->has((int) $row['user_id'])) {
                unset($values['notes']);
            }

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
