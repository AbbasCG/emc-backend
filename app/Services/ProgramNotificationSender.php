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
 * The ledger row (program_notifications, UNIQUE dedupe_key) is inserted BEFORE anything is dispatched. Only the call that created the
 * row sends, so a concurrent request, a queue retry or an approval-then-publish sequence cannot send the same message twice. The mail
 * itself still goes through the existing EmailService (queue 'emails', notification_logs, EmailDeliveryPolicy).
 */
class ProgramNotificationSender
{
    /**
     * @return ProgramNotification|null the new ledger row, or null when this exact message was already recorded.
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
            ]);
        } catch (QueryException $e) {
            // 23000 = integrity constraint (the UNIQUE dedupe_key): this message was already recorded elsewhere.
            if ((string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate entry')) {
                return null;
            }
            throw $e;
        }

        $logId = EmailService::dispatch(
            $type,
            $email,
            $name,
            $user?->id,
            $mailable,
            $subject,
            ['program_notification_id' => $row->id, 'course_id' => $course->id, 'occurrence_id' => $occurrence?->id],
            ['related_course_id' => $course->id],
        );

        if ($logId === null) {
            $row->update(['status' => ProgramNotification::SKIPPED, 'error' => 'no_valid_recipient']);

            return $row;
        }

        $row->update(['status' => ProgramNotification::QUEUED, 'notification_log_id' => $logId]);

        return $row;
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
        $row->forceFill([
            'status'  => $status,
            'sent_at' => $log->sent_at ?? $row->sent_at,
            'error'   => $status === ProgramNotification::FAILED ? ($log->error_message ?: 'failed') : ($status === ProgramNotification::SKIPPED ? $log->status : null),
        ])->save();

        return $row;
    }
}
