<?php

namespace App\Services;

use App\Exceptions\ProgramJourneyException;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\ProgramEvaluationControl as Control;
use App\Models\ProgramEvaluationControlEvent;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramNotification;
use App\Models\User;
use App\Support\Permissions;
use App\Support\ProgramAccess;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The per-program control of the post-program evaluation (round 6): the ONE place that decides whether a program's evaluation is
 * open, paused, expired or cancelled, and the only writer of `program_evaluation_controls`.
 *
 * Stored `status`: scheduled (default) | open | paused | cancelled. `expired` is DERIVED from the effective end (expiresOf()), never
 * stored. Precedence everywhere (admin state, sending, the public page): cancelled > expired > paused > open/scheduled.
 *
 * Validity: `7d` / `30d` count from the FIRST ACTUAL OPENING (`first_opened_at` = the moment the program's first invitation was issued,
 * stamped once inside the issuing transaction); `custom` is an absolute moment; `none` never expires. Reopening never extends; changing
 * the validity is the only way to. Cancel is final. Answers and their reports are never touched by any of this.
 *
 * Legacy programs (invitations issued before this round, no control row): the effective first opening is MIN(invitations.sent_at).
 *
 * Every write runs in a transaction that holds the control row `lockForUpdate` (created on the first write when missing).
 */
class ProgramEvaluationControlService
{
    public const TIMEZONE = 'Europe/Amsterdam';

    /** Why a program's evaluation must not issue, send or accept anything right now (also the skip reasons of the mail job). */
    public const BLOCK_CANCELLED = 'evaluation_cancelled';
    public const BLOCK_EXPIRED   = 'evaluation_expired';
    public const BLOCK_PAUSED    = 'evaluation_paused';
    public const NOT_ELIGIBLE    = 'not_eligible';
    /** the program was unpublished / cancelled / deleted while a withheld mail waited: final */
    public const PROGRAM_UNAVAILABLE = 'program_unavailable';
    /** a queued mail of an earlier round of the invitation (its token was rotated since): never sent, the invitation is not touched */
    public const SUPERSEDED      = 'superseded';

    /** payload.withheld_by on a mail log this service withheld at send time: only such a log's payload.skip_reason is trusted elsewhere */
    public const WITHHELD_BY     = 'program_evaluation';

    /** Derived state shown to the admin. */
    public const STATE_CANCELLED = 'cancelled';
    public const STATE_EXPIRED   = 'expired';
    public const STATE_PAUSED    = 'paused';
    public const STATE_OPEN      = 'open';
    public const STATE_WAITING   = 'scheduled_waiting';

    /** The Arabic name of each effective state (the words of the frontend's evaluation control card, EFFECTIVE_STATE_AR). */
    public const STATE_LABELS_AR = [
        self::STATE_WAITING   => 'بانتظار الموعد',
        self::STATE_OPEN      => 'مفتوح',
        self::STATE_PAUSED    => 'موقوف مؤقتًا',
        self::STATE_EXPIRED   => 'منتهي',
        self::STATE_CANCELLED => 'ملغى',
    ];

    public const ACTION_OPEN      = 'open';
    public const ACTION_PAUSE     = 'pause';
    public const ACTION_REOPEN    = 'reopen';
    public const ACTION_VALIDITY  = 'validity';
    public const ACTION_CANCEL    = 'cancel';
    public const ACTION_AUTO_OPEN = 'auto_open';

    public const CANCEL_CONFIRMATION = 'CANCEL';

    public const TRANSITION_NOT_ALLOWED = 'EVALUATION_TRANSITION_NOT_ALLOWED';

    public const HISTORY_LIMIT = 50;

    /** action => the stored statuses it is allowed from (further narrowed by the effective state, see allowedActions()) */
    private const ALLOWED_FROM = [
        self::ACTION_OPEN     => [Control::SCHEDULED],
        self::ACTION_PAUSE    => [Control::SCHEDULED, Control::OPEN],
        self::ACTION_REOPEN   => [Control::PAUSED],
        self::ACTION_VALIDITY => [Control::SCHEDULED, Control::OPEN, Control::PAUSED],
        self::ACTION_CANCEL   => [Control::SCHEDULED, Control::OPEN, Control::PAUSED],
    ];

    // ── reading ─────────────────────────────────────────────────────────────

    /** The default validity: config program_journey.evaluation_expires_days (7 → 7d, anything else → 30d). */
    public static function defaultMode(): string
    {
        return (int) config('program_journey.evaluation_expires_days', 30) === 7 ? Control::MODE_7D : Control::MODE_30D;
    }

    /**
     * THE function that computes the effective end of a program's evaluation (UTC). 7d / 30d: first opening + N days (null while the
     * evaluation was never opened); custom: the chosen moment; none: null (never).
     */
    public static function computeExpiresAt(string $mode, ?CarbonInterface $customAt, ?CarbonInterface $firstOpenedAt): ?Carbon
    {
        return match ($mode) {
            Control::MODE_7D     => $firstOpenedAt ? Carbon::instance($firstOpenedAt)->utc()->addDays(7) : null,
            Control::MODE_30D    => $firstOpenedAt ? Carbon::instance($firstOpenedAt)->utc()->addDays(30) : null,
            Control::MODE_CUSTOM => $customAt ? Carbon::instance($customAt)->utc() : null,
            default              => null,
        };
    }

    public function expiresOf(Control $control): ?Carbon
    {
        return self::computeExpiresAt((string) $control->validity_mode, $control->custom_expires_at, $control->first_opened_at);
    }

    /**
     * The control of a program for READING: its row, or (no row yet) an unsaved one holding the defaults and, for a program whose
     * invitations were issued before this round, the legacy first opening MIN(sent_at).
     */
    public function find(int $courseId): Control
    {
        return Control::query()->where('course_id', $courseId)->first() ?? $this->defaults($courseId);
    }

    /**
     * The control row of a program, created when missing, LOCKED for the rest of the caller's transaction. Must run inside one.
     */
    public function lockFor(int $courseId): Control
    {
        $row = Control::query()->where('course_id', $courseId)->lockForUpdate()->first();
        if ($row !== null) {
            return $row;
        }

        $defaults = $this->defaults($courseId);
        $now      = now()->utc()->format('Y-m-d H:i:s');
        // INSERT IGNORE: of two concurrent first writers exactly one creates the row, the other simply locks it below
        DB::table('program_evaluation_controls')->insertOrIgnore([
            'course_id'       => $courseId,
            'status'          => $defaults->status,
            'validity_mode'   => $defaults->validity_mode,
            'first_opened_at' => $defaults->first_opened_at?->utc()->format('Y-m-d H:i:s'),
            'expires_at'      => $this->expiresOf($defaults)?->format('Y-m-d H:i:s'),
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        return Control::query()->where('course_id', $courseId)->lockForUpdate()->firstOrFail();
    }

    /** cancelled > expired > paused > null (nothing blocks). */
    public function blockReason(Control $control, ?CarbonInterface $now = null): ?string
    {
        $now ??= now();
        if ($control->status === Control::CANCELLED) {
            return self::BLOCK_CANCELLED;
        }
        $expiresAt = $this->expiresOf($control);
        if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($now)) {
            return self::BLOCK_EXPIRED;
        }
        if ($control->status === Control::PAUSED) {
            return self::BLOCK_PAUSED;
        }

        return null;
    }

    public function effectiveState(Control $control, ?CarbonInterface $now = null): string
    {
        return match ($this->blockReason($control, $now)) {
            self::BLOCK_CANCELLED => self::STATE_CANCELLED,
            self::BLOCK_EXPIRED   => self::STATE_EXPIRED,
            self::BLOCK_PAUSED    => self::STATE_PAUSED,
            default               => $control->first_opened_at !== null ? self::STATE_OPEN : self::STATE_WAITING,
        };
    }

    /**
     * The actions allowed NOW (the UI also needs can_manage): from the stored status, narrowed by the effective state. An EXPIRED
     * evaluation offers only validity (the one way to extend) and cancel, plus reopen when it is stored paused; cancelled offers nothing.
     *
     * @return list<string>
     */
    public function allowedActions(Control $control, ?CarbonInterface $now = null): array
    {
        $allowed = array_keys(array_filter(self::ALLOWED_FROM, fn (array $from) => in_array($control->status, $from, true)));
        if ($this->blockReason($control, $now) === self::BLOCK_EXPIRED) {
            $allowed = array_intersect($allowed, [self::ACTION_VALIDITY, self::ACTION_CANCEL, self::ACTION_REOPEN]);
        }

        return array_values($allowed);
    }

    /**
     * May this person change a program's evaluation? Exactly the gate of the write routes: the program pages' read gate (a programs
     * role or manage_programs) AND program_evaluations.manage; super_admin / tech_admin pass both (as the middlewares do). The
     * controller refuses an impersonation session on top of this.
     */
    public static function canManage(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($user->isSuperAdmin() || $user->isTechAdmin()) {
            return true;
        }

        return (RoleMiddleware::passes($user, ProgramAccess::MANAGER_ROLES) || $user->hasPermission(Permissions::MANAGE_PROGRAMS))
            && $user->hasPermission(Permissions::PROGRAM_EVALUATIONS_MANAGE);
    }

    /**
     * The admin payload of GET /api/admin/programs/{course}/evaluation-control (and of every write). Datetimes ISO-8601 UTC.
     *
     * @return array<string, mixed>
     */
    public function payload(Course $course, ?User $viewer): array
    {
        $control = $this->find($course->id);
        $now     = now();

        $eligibility = app(ProgramEvaluationService::class)->eligibility($course, $now);
        $dueAt       = $eligibility['last_end'] !== null
            ? Carbon::instance($eligibility['last_end'])->utc()->addMinutes(ProgramEvaluationService::delayMinutes())
            : null;

        $invitations = ProgramEvaluationInvitation::query()->where('course_id', $course->id);

        $history = ProgramEvaluationControlEvent::query()
            ->where('course_id', $course->id)
            ->with('actor:id,name')
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->map(fn (ProgramEvaluationControlEvent $e) => [
                'action'       => (string) $e->action,
                'from_status'  => $e->from_status,
                'to_status'    => $e->to_status,
                'old_validity' => $e->old_validity,
                'new_validity' => $e->new_validity,
                'actor'        => $e->actor ? ['id' => (int) $e->actor->id, 'name' => (string) $e->actor->name] : null,
                'created_at'   => self::iso($e->created_at),
            ])->all();

        return [
            'status'            => (string) $control->status,
            'effective_state'   => $this->effectiveState($control, $now),
            'validity_mode'     => (string) $control->validity_mode,
            'custom_expires_at' => self::iso($control->custom_expires_at),
            'first_opened_at'   => self::iso($control->first_opened_at),
            'expires_at'        => self::iso($this->expiresOf($control)),
            'due_at'            => self::iso($dueAt),
            // why the first invitations have not gone out yet (null once the schedule allows): not_ended | sheets_pending | ...
            'waiting_reason'    => $control->first_opened_at === null && ! $eligibility['eligible'] ? $eligibility['reason'] : null,
            'paused_at'         => self::iso($control->paused_at),
            'cancelled_at'      => self::iso($control->cancelled_at),
            'timezone'          => self::TIMEZONE,
            'counts'            => [
                'invited'  => (clone $invitations)->count(),
                'answered' => (clone $invitations)->whereNotNull('answered_at')->count(),
                'withheld' => (clone $invitations)->whereNull('answered_at')->whereNotNull('mail_withheld_reason')->count(),
            ],
            'can_manage'        => self::canManage($viewer),
            'allowed_actions'   => $this->allowedActions($control, $now),
            'history'           => $history,
        ];
    }

    // ── writing (admin) ─────────────────────────────────────────────────────

    /**
     * Apply one admin action. Throws 409 EVALUATION_TRANSITION_NOT_ALLOWED when the stored status does not allow it.
     *
     * @param  array{mode?: string, custom_expires_at?: ?CarbonInterface}  $validity  for ACTION_VALIDITY only (already validated)
     * @return array{still_expired: bool, changed: bool}
     */
    public function apply(Course $course, string $action, ?User $actor, array $validity = []): array
    {
        return DB::transaction(function () use ($course, $action, $actor, $validity) {
            // the course row is always taken before the control row: issueOutcome locks course -> control, reissueOutcome locks
            // invitation -> course -> control, and apply() holds no invitation lock, so no two paths wait on each other in reverse
            Course::withTrashed()->whereKey($course->id)->lockForUpdate()->first();
            $control = $this->lockFor($course->id);
            $from    = (string) $control->status;
            $now     = now();
            $fromEffective = $this->effectiveState($control, $now);

            if (! in_array($action, $this->allowedActions($control, $now), true)) {
                throw new ProgramJourneyException(self::TRANSITION_NOT_ALLOWED, $from === Control::CANCELLED
                    ? 'أُلغي تقييم هذا البرنامج نهائيًا ولا يقبل أي تغيير.'
                    : 'لا يمكن تنفيذ هذا الإجراء في الحالة الحالية للتقييم.', 409, ['status' => $from, 'effective_state' => $fromEffective]);
            }

            $oldValidity = $this->validitySnapshot($control);

            // the same validity saved again: nothing changes, nothing is recorded
            if ($action === self::ACTION_VALIDITY && $this->sameValidity($control, (string) $validity['mode'], $validity['custom_expires_at'] ?? null)) {
                return ['still_expired' => $this->blockReason($control, $now) === self::BLOCK_EXPIRED, 'changed' => false];
            }

            switch ($action) {
                case self::ACTION_OPEN:
                    // the admin's go-ahead only: no stamp, no earlier sending (the agreed schedule still decides when mail leaves)
                    $control->status = Control::OPEN;
                    break;

                case self::ACTION_PAUSE:
                    $control->status    = Control::PAUSED;
                    $control->paused_at = $now;
                    break;

                case self::ACTION_REOPEN:
                    // never touches the validity: a reopened program that is past its end stays expired (still_expired)
                    $control->status    = $control->first_opened_at !== null ? Control::OPEN : Control::SCHEDULED;
                    $control->paused_at = null;
                    break;

                case self::ACTION_VALIDITY:
                    $control->validity_mode     = (string) $validity['mode'];
                    $control->custom_expires_at = $validity['mode'] === Control::MODE_CUSTOM ? $validity['custom_expires_at'] : null;
                    break;

                case self::ACTION_CANCEL:
                    $control->status       = Control::CANCELLED;
                    $control->cancelled_at = $now;
                    break;
            }

            $control->expires_at = $this->expiresOf($control);
            $control->updated_by = $actor?->id;
            $control->save();

            $newValidity = $this->validitySnapshot($control);
            $changesValidity = $action === self::ACTION_VALIDITY;

            $toEffective = $this->effectiveState($control, $now);

            // the history reads in EFFECTIVE states (an expired program's cancel reads expired -> cancelled); the audit log keeps both
            ProgramEvaluationControlEvent::query()->create([
                'course_id'    => $course->id,
                'action'       => $action,
                'from_status'  => $fromEffective,
                'to_status'    => $toEffective,
                'old_validity' => $changesValidity ? $oldValidity : null,
                'new_validity' => $changesValidity ? $newValidity : null,
                'actor_id'     => $actor?->id,
            ]);

            AuditLogService::log(
                action: 'PROGRAM_EVALUATION_'.strtoupper($action),
                entityType: 'Course',
                entityId: (int) $course->id,
                entityName: (string) $course->title,
                oldValues: ['status' => $from, 'effective_state' => $fromEffective] + $oldValidity,
                newValues: ['status' => (string) $control->status, 'effective_state' => $toEffective] + $newValidity,
                description: "Program evaluation {$action}: {$fromEffective} -> {$toEffective}",
            );

            return ['still_expired' => $this->blockReason($control, $now) === self::BLOCK_EXPIRED, 'changed' => true];
        });
    }

    /**
     * Parse the Amsterdam wall time `YYYY-MM-DDTHH:mm` into UTC. Null when malformed or not a real moment (e.g. 30 February, or a time
     * in the hour SKIPPED by the spring change), so the caller answers 422. A time in the hour REPEATED by the autumn change resolves to
     * its FIRST occurrence (summer time, +02:00), as the frontend does (PHP alone would pick the second one).
     */
    public static function parseLocal(string $value): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) !== 1) {
            return null;
        }
        try {
            $wall = Carbon::createFromFormat('Y-m-d\TH:i', $value, 'UTC');   // the wall time read as if it were UTC
        } catch (\Throwable) {
            return null;
        }
        if ($wall === null || $wall->format('Y-m-d\TH:i') !== $value) {
            return null;
        }

        // every offset in force around that day; keep the instants whose Amsterdam wall time is exactly the value, take the earliest
        $zone = new \DateTimeZone(self::TIMEZONE);
        $found = [];
        foreach ([-1, 0, 1] as $days) {
            $offset  = $zone->getOffset($wall->clone()->addDays($days));
            $instant = $wall->clone()->subSeconds($offset);
            if ($instant->clone()->setTimezone(self::TIMEZONE)->format('Y-m-d\TH:i') === $value) {
                $found[$instant->getTimestamp()] = $instant;
            }
        }
        if ($found === []) {
            return null;
        }
        ksort($found);

        return reset($found)->utc()->startOfMinute();
    }

    // ── the issuing side (called by ProgramEvaluationService inside its locked transaction) ──

    /**
     * Stamp the FIRST ACTUAL OPENING on the locked control row (once; never moved) and recompute the end. A `scheduled` program becomes
     * `open`; the history records it as the system's `auto_open`. No-op when already opened.
     */
    public function stampFirstOpening(Control $control, CarbonInterface $now): void
    {
        if ($control->first_opened_at !== null) {
            return;
        }

        $fromEffective = $this->effectiveState($control, $now);
        $oldValidity   = $this->validitySnapshot($control);

        $control->first_opened_at = Carbon::instance($now)->utc();
        if ($control->status === Control::SCHEDULED) {
            $control->status = Control::OPEN;
        }
        $control->expires_at = $this->expiresOf($control);
        $control->save();

        ProgramEvaluationControlEvent::query()->create([
            'course_id'    => $control->course_id,
            'action'       => self::ACTION_AUTO_OPEN,
            'from_status'  => $fromEffective,
            'to_status'    => $this->effectiveState($control, $now),
            'old_validity' => $oldValidity,
            'new_validity' => $this->validitySnapshot($control),
            'actor_id'     => null,
        ]);
    }

    // ── the sending side (SendLoggedEmailJob) ───────────────────────────────

    /**
     * Right before an evaluation invitation mail leaves: may it? Null = yes. Otherwise evaluation_paused | evaluation_cancelled |
     * evaluation_expired (the program) or not_eligible (the person no longer qualifies). A log that is not an evaluation invitation of a
     * known invitation answers null (nothing to decide here).
     */
    public function sendTimeVerdict(NotificationLog $log): ?string
    {
        // a message that already left is history: never withheld afterwards
        if ($log->sent_at !== null || in_array((string) $log->status, ['sent', 'delivered'], true)) {
            return null;
        }

        $payload = is_array($log->payload) ? $log->payload : [];
        $invitation = $this->invitationOfLog($log);
        if (isset($payload['invitation_id']) && $invitation === null) {
            return self::SUPERSEDED;   // the invitation it was written for is gone
        }
        if ($invitation === null || $invitation->answered_at !== null) {
            return null;
        }
        // round binding: a job of an EARLIER round carries a token that was rotated since; it never leaves
        if (isset($payload['mail_round']) && (int) $payload['mail_round'] !== (int) $invitation->mail_round) {
            return self::SUPERSEDED;
        }

        $block = $this->blockReason($this->find((int) $invitation->course_id));
        if ($block !== null) {
            return $block;
        }

        $course = Course::withTrashed()->find($invitation->course_id);
        $user   = User::query()->find($invitation->user_id);
        if ($course === null || $user === null || ! app(ProgramEvaluationService::class)->stillQualifies($course, $user)) {
            return self::NOT_ELIGIBLE;
        }

        return null;
    }

    /**
     * Record a mail stopped at send time: the log is skipped (never sent, never failed, not retried), the ledger row is skipped with the
     * reason, and the invitation remembers it. Only `evaluation_paused` is sent again (ProgramEvaluationService::resendWithheld) once the
     * program is reopened; every other reason is final. A `superseded` (stale round) mail never touches the current invitation.
     */
    /**
     * The reason this service recorded when it withheld the mail at send time, or null for any other log (another notification type, or
     * an evaluation mail the email SETTINGS stopped, whose payload.skip_reason comes from EmailDeliveryPolicy and keeps its old meaning).
     */
    public static function withheldReason(mixed $payload): ?string
    {
        if (! is_array($payload) || ($payload['withheld_by'] ?? null) !== self::WITHHELD_BY) {
            return null;
        }
        $reason = $payload['skip_reason'] ?? null;

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    public function withhold(NotificationLog $log, string $reason): void
    {
        $payload = is_array($log->payload) ? $log->payload : [];
        $log->update([
            'status'  => 'skipped_disabled',
            'payload' => array_merge($payload, ['skip_reason' => $reason, 'skipped_at_send' => true, 'withheld_by' => self::WITHHELD_BY]),
        ]);

        $ledgerId = $payload['program_notification_id'] ?? null;
        if ($ledgerId) {
            ProgramNotification::query()->whereKey($ledgerId)->update(['status' => ProgramNotification::SKIPPED, 'error' => $reason, 'notification_log_id' => $log->id]);
        }

        $invitation = $reason === self::SUPERSEDED ? null : $this->invitationOfLog($log);
        if ($invitation !== null && $invitation->answered_at === null) {
            ProgramEvaluationInvitation::query()->whereKey($invitation->id)->whereNull('answered_at')
                ->update(['mail_withheld_at' => now(), 'mail_withheld_reason' => $reason]);
        }
    }

    private function invitationOfLog(NotificationLog $log): ?ProgramEvaluationInvitation
    {
        $payload  = is_array($log->payload) ? $log->payload : [];
        if (isset($payload['invitation_id'])) {
            return ProgramEvaluationInvitation::query()->find((int) $payload['invitation_id']);
        }
        $ledgerId = $payload['program_notification_id'] ?? null;
        if (! $ledgerId) {
            return null;
        }
        $ledger = ProgramNotification::query()->find($ledgerId);
        if ($ledger === null || $ledger->recipient_user_id === null) {
            return null;
        }

        return ProgramEvaluationInvitation::query()
            ->where('course_id', $ledger->course_id)->where('user_id', $ledger->recipient_user_id)->first();
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function defaults(int $courseId): Control
    {
        $legacy = ProgramEvaluationInvitation::query()->where('course_id', $courseId)->min('sent_at');

        $control = new Control();
        $control->forceFill([
            'course_id'       => $courseId,
            // a legacy program whose invitations already went out is a RUNNING evaluation: stored open, so «open» is not offered
            'status'          => $legacy !== null ? Control::OPEN : Control::SCHEDULED,
            'validity_mode'   => self::defaultMode(),
            'first_opened_at' => $legacy !== null ? Carbon::parse($legacy, 'UTC') : null,
        ]);
        $control->expires_at = $this->expiresOf($control);

        return $control;
    }

    private function sameValidity(Control $control, string $mode, ?CarbonInterface $customAt): bool
    {
        if ((string) $control->validity_mode !== $mode) {
            return false;
        }
        if ($mode !== Control::MODE_CUSTOM) {
            return true;
        }

        return $control->custom_expires_at !== null && $customAt !== null && $control->custom_expires_at->equalTo($customAt);
    }

    /** @return array{mode: string, custom_expires_at: ?string, expires_at: ?string} */
    private function validitySnapshot(Control $control): array
    {
        return [
            'mode'              => (string) $control->validity_mode,
            'custom_expires_at' => self::iso($control->custom_expires_at),
            'expires_at'        => self::iso($this->expiresOf($control)),
        ];
    }

    public static function iso(?CarbonInterface $at): ?string
    {
        return $at === null ? null : Carbon::instance($at)->utc()->toIso8601ZuluString();
    }
}
