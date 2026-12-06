<?php

namespace App\Services;

use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Mailable;

/**
 * The ONE way a programme mail leaves the platform (schedule confirmation / update, registration confirmation, evaluation invitation).
 *
 * The ledger row (program_notifications, UNIQUE dedupe_key) is inserted BEFORE anything is dispatched. Only the call that created (or
 * claimed) the row sends, so a concurrent request, a queue retry or an approval-then-publish sequence cannot send the same message
 * twice. The mail itself still goes through the existing EmailService (queue 'emails', notification_logs, EmailDeliveryPolicy).
 *
 * A row never stays `pending` forever and a failure never consumes the message for good:
 *   - an address that can never receive mail is `skipped` («no_valid_recipient»): final;
 *   - a dispatch that failed (EmailService swallowed an exception) is `failed` with `attempts` counted: RETRYABLE. The same call made
 *     again (or `programs:reconcile-notifications`) claims the row and sends it, up to MAX_ATTEMPTS times.
 * A row that already has a notification_log belongs to the mail queue (its own retries); it is never re-dispatched from here.
 */
class ProgramNotificationSender
{
    /** A ledger row is retried this many times at most (the first attempt included). */
    public const MAX_ATTEMPTS = 5;

    public const ERROR_NO_RECIPIENT = 'no_valid_recipient';
    public const ERROR_DISPATCH     = 'dispatch_failed';

    /**
     * @return ProgramNotification|null the ledger row (queued / skipped), or null when this exact message was already recorded (and is
     *                                  not retryable) OR when the dispatch FAILED (the row stays `failed`, retryable; a caller that
     *                                  treats «sent» as a precondition, like the evaluation invitation, rolls its own work back).
     */
    public static function send(
        string $type,
        string $dedupeKey,
        Course $course,
        ?ProgramOccurrence $occurrence,
        ?User $user,
        string $email,
        string $name,
        Mailable $mailable,
        string $subject,
        array $payload = [],
        ?string $scheduleHash = null,
        array $logPayload = [],   // extra keys for the notification_logs payload (e.g. the evaluation's invitation_id + mail_round)
    ): ?ProgramNotification {
        $dedupeKey = mb_substr($dedupeKey, 0, 190);

        try {
            $row = ProgramNotification::create([
                'course_id'         => $course->id,
                'occurrence_id'     => $occurrence?->id,
                'type'              => $type,
                'recipient_user_id' => $user?->id,
                'recipient_email'   => mb_strtolower(trim($email)),
                'dedupe_key'        => $dedupeKey,
                'schedule_hash'     => $scheduleHash,
                'payload'           => $payload ?: null,
                'status'            => ProgramNotification::PENDING,
                'attempts'          => 1,   // this call is the first attempt
            ]);
        } catch (QueryException $e) {
            // 23000 = integrity constraint (the UNIQUE dedupe_key): this message was already recorded.
            if (! self::isDuplicate($e)) {
                throw $e;
            }

            // ...unless the earlier attempt failed before it reached the mail queue: then this call takes it over and retries.
            $existing = ProgramNotification::query()->where('dedupe_key', $dedupeKey)->first();
            if ($existing === null || ! self::claim($existing)) {
                return null;
            }
            $row = $existing->fresh();
        }

        return self::dispatchRow($row, $email, $name, $user?->id, $mailable, $subject, $course->id, $occurrence?->id, $logPayload) === ProgramNotification::FAILED
            ? null
            : $row->fresh();
    }

    /**
     * Take a ledger row over for ONE more delivery attempt: only a row nobody has dispatched (no notification_log), that is `failed`,
     * or `pending` and either never attempted or stale (its worker died), and that has attempts left. Optimistic: of two concurrent
     * claimers exactly one wins.
     */
    public static function claim(ProgramNotification $row, int $staleAfterMinutes = 10): bool
    {
        if ($row->notification_log_id || (int) $row->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }
        if (! in_array($row->status, [ProgramNotification::PENDING, ProgramNotification::FAILED], true)) {
            return false;
        }

        $cutoff = now()->subMinutes($staleAfterMinutes);

        return ProgramNotification::query()
            ->whereKey($row->id)
            ->whereNull('notification_log_id')
            ->where('attempts', $row->attempts)
            ->where('status', $row->status)
            ->where(function ($q) use ($cutoff) {
                $q->where('attempts', 0)->orWhere('status', ProgramNotification::FAILED)->orWhere('updated_at', '<=', $cutoff);
            })
            ->update(['status' => ProgramNotification::PENDING, 'attempts' => (int) $row->attempts + 1, 'error' => null, 'updated_at' => now()]) === 1;
    }

    /**
     * Dispatch an already-claimed ledger row and record the outcome. Never throws for a mail problem.
     *
     * @return string ProgramNotification::QUEUED | SKIPPED | FAILED
     */
    public static function dispatchRow(
        ProgramNotification $row,
        string $email,
        string $name,
        ?int $userId,
        Mailable $mailable,
        string $subject,
        int $courseId,
        ?int $occurrenceId = null,
        array $logPayload = [],
    ): string {
        // an address that can never receive mail is a final SKIP (EmailService would return null for it too, which is how a FAILURE
        // looks as well, so the two are told apart here, before dispatching)
        if (! self::deliverable($email)) {
            $row->update(['status' => ProgramNotification::SKIPPED, 'error' => self::ERROR_NO_RECIPIENT]);

            return ProgramNotification::SKIPPED;
        }

        $logId = EmailService::dispatch(
            (string) $row->type,
            $email,
            $name,
            $userId,
            $mailable,
            $subject,
            ['program_notification_id' => $row->id, 'course_id' => $courseId, 'occurrence_id' => $occurrenceId] + $logPayload,
            ['related_course_id' => $courseId],
        );

        if ($logId === null) {
            // EmailService logged the exception: the message did NOT leave. Keep the row retryable instead of letting the unique
            // key swallow it for good.
            $row->update(['status' => ProgramNotification::FAILED, 'error' => self::ERROR_DISPATCH]);

            return ProgramNotification::FAILED;
        }

        // EmailService also returns the id of the audit row it writes for a message the SETTINGS stopped (the central pause, the person's
        // own «متوقف», a central default that is off): status skipped_*, nothing is queued. That is a FINAL outcome, not «queued»: the row
        // is skipped now (with the log id, so nothing ever dispatches it again) instead of waiting for refresh() to notice.
        $log = NotificationLog::query()->find($logId);
        if ($log !== null && str_starts_with((string) $log->status, 'skipped')) {
            // a mail the queued job itself withheld (a sync queue runs it before we get here) keeps the precise reason it recorded
            // (only an evaluation mail ProgramEvaluationControlService::withhold() stopped; every other type keeps the log status)
            $atSend = ProgramEvaluationControlService::withheldReason($log->payload);
            $row->update(['status' => ProgramNotification::SKIPPED, 'notification_log_id' => $logId, 'error' => $atSend ?? (string) $log->status]);

            return ProgramNotification::SKIPPED;
        }

        $row->update(['status' => ProgramNotification::QUEUED, 'notification_log_id' => $logId, 'error' => null]);

        return ProgramNotification::QUEUED;
    }

    /** Marks a claimed row that cannot be delivered right now (retried later while it has attempts left). */
    public static function fail(ProgramNotification $row, string $reason): void
    {
        $row->update(['status' => ProgramNotification::FAILED, 'error' => $reason]);
    }

    /** Marks a row final: nothing will be sent for it (the recipient or the program no longer qualifies). */
    public static function skip(ProgramNotification $row, string $reason): void
    {
        $row->update(['status' => ProgramNotification::SKIPPED, 'error' => $reason]);
    }

    /** The checks EmailService makes before it queues anything: an invalid or erased address is not a failure. */
    public static function deliverable(string $email): bool
    {
        $email = trim($email);

        return $email !== ''
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && ! str_ends_with(strtolower($email), '@'.AccountErasureService::DELETED_DOMAIN);
    }

    /** Bring a ledger row in line with its notification_logs row (sent / failed / skipped by settings). */
    public static function refresh(ProgramNotification $row): ProgramNotification
    {
        if (! $row->notification_log_id) {
            return $row;
        }

        $log = NotificationLog::query()->find($row->notification_log_id);
        if (! $log) {
            return $row;
        }

        $map = [
            'sent'                    => ProgramNotification::SENT,
            'delivered'               => ProgramNotification::SENT,
            'failed'                  => ProgramNotification::FAILED,
            'skipped_disabled'        => ProgramNotification::SKIPPED,
            'skipped_user_preference' => ProgramNotification::SKIPPED,
            'pending'                 => ProgramNotification::QUEUED,
        ];

        $status = $map[$log->status] ?? $row->status;
        // a skip whose precise reason was recorded at send time (payload.skip_reason, e.g. evaluation_paused) keeps the ledger's own error
        $keepReason = $status === ProgramNotification::SKIPPED && ProgramEvaluationControlService::withheldReason($log->payload) !== null
            && trim((string) $row->error) !== '';
        $row->forceFill([
            'status'  => $status,
            'sent_at' => $log->sent_at ?? $row->sent_at,
            'error'   => $status === ProgramNotification::FAILED ? ($log->error_message ?: 'failed')
                : ($status === ProgramNotification::SKIPPED ? ($keepReason ? $row->error : $log->status) : null),
        ])->save();

        return $row;
    }

    private static function isDuplicate(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate entry');
    }
}
