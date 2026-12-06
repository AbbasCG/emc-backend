<?php

namespace App\Services\ProgramDetails;

use App\Http\Controllers\Admin\EmailSettingsController;
use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\ProgramNotification;
use App\Services\ProgramEvaluationControlService;
use App\Support\AmsterdamWallClock;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * GET /api/admin/programs/{course}/notifications: the exactly-once ledger of the program's mail (program_notifications) with the real
 * delivery state of every message (notification_logs).
 *
 * The status is COMPUTED from the log row with the same mapping as ProgramNotificationSender::refresh, but nothing is written: a GET
 * never changes the ledger. The mail itself, the recipient's meeting links and the course's meeting link are never part of the output.
 */
final class ProgramNotificationsService
{
    public const TYPES = ['program_schedule_confirmed', 'program_schedule_updated', 'program_registration_confirmed', 'program_evaluation_invite'];

    public const STATUS_LABELS_AR = [
        ProgramNotification::QUEUED  => 'بانتظار الإرسال',
        ProgramNotification::SENT    => 'أُرسلت',
        ProgramNotification::FAILED  => 'فشل الإرسال',
        ProgramNotification::SKIPPED => 'لم تُرسل',
    ];

    /** Why a message was not sent, in words an operator understands. */
    public const SKIP_REASONS_AR = [
        'skipped_user_preference' => 'أوقف المستلم هذا النوع من الرسائل في تفضيلاته.',
        'skipped_disabled'        => 'هذا النوع من الرسائل موقوف من إعدادات البريد في المنصة.',
        'no_valid_recipient'      => 'لا يوجد بريد إلكتروني صالح لهذا المستلم.',
        // round 6: an evaluation invitation stopped right before sending (payload.skip_reason of the log / the ledger error)
        'evaluation_paused'       => 'لم تُرسل لأن تقييم البرنامج كان موقوفًا مؤقتًا؛ تُرسل دعوة جديدة مرة واحدة بعد إعادة فتحه.',
        'evaluation_cancelled'    => 'لم تُرسل لأن تقييم البرنامج أُلغي.',
        'evaluation_expired'      => 'لم تُرسل لأن صلاحية تقييم البرنامج انتهت.',
        'not_eligible'            => 'لم تُرسل لأن المستلم لم يعد مؤهلًا للتقييم (تغيّر حضوره أو تسجيله).',
        'program_unavailable'     => 'لم تُرسل لأن البرنامج أُلغي أو لم يعد منشورًا.',
        'superseded'              => 'لم تُرسل لأنها نسخة قديمة من الدعوة حلّت محلها دعوة أحدث.',
    ];

    private const DETAIL_LIMIT = 300;

    /**
     * @param  array{type?: ?string, page?: int, per_page?: int}  $filters
     * @return array<string, mixed>
     */
    public function list(Course $course, array $filters): array
    {
        $query = ProgramNotification::query()
            ->where('course_id', $course->id)
            ->with(['occurrence:id,code,sequence', 'recipient:id,name'])
            ->orderByDesc('id');

        if (! empty($filters['type'])) {
            $query->where('type', (string) $filters['type']);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $page = $query->paginate($perPage, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));

        $logs = NotificationLog::query()
            ->whereIn('id', $page->getCollection()->pluck('notification_log_id')->filter()->all())
            ->get(['id', 'status', 'sent_at', 'error_message', 'recipient_name', 'payload'])
            ->keyBy('id');

        // the course's own meeting link, kept only to be sure it can never be echoed back from a stored payload
        $secrets = array_values(array_filter([(string) $course->meeting_link, (string) $course->location], fn (string $v) => str_starts_with($v, 'http')));

        return [
            'data' => $page->getCollection()->map(fn (ProgramNotification $n) => $this->row($n, $logs->get($n->notification_log_id), $secrets))->values()->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
                'last_page'    => $page->lastPage(),
                'types'        => collect(self::TYPES)->map(fn (string $t) => ['type' => $t, 'label_ar' => self::typeLabel($t)])->all(),
            ],
        ];
    }

    public static function typeLabel(string $type): string
    {
        return (string) (EmailSettingsController::LABELS[$type]['label'] ?? $type);
    }

    /** @return array<string, mixed> */
    private function row(ProgramNotification $n, ?NotificationLog $log, array $secrets): array
    {
        [$status, $reasonCode] = $this->resolve($n, $log);

        $error = null;
        $detail = null;
        if ($status === ProgramNotification::SKIPPED) {
            $error = self::SKIP_REASONS_AR[$reasonCode] ?? 'لم تُرسل الرسالة بسبب إعدادات البريد.';
        } elseif ($status === ProgramNotification::FAILED) {
            $error  = 'تعذّر إرسال الرسالة. يمكنك مراجعة سجل البريد لمعرفة التفاصيل.';
            $raw    = trim((string) ($log?->error_message ?: $n->error));
            $detail = $raw !== '' && $raw !== 'failed' ? mb_substr($raw, 0, self::DETAIL_LIMIT) : null;
        }

        return [
            'id'                => $n->id,
            'type'              => $n->type,
            'type_label_ar'     => self::typeLabel((string) $n->type),
            'occurrence'        => $n->occurrence ? ['id' => $n->occurrence->id, 'code' => $n->occurrence->code, 'sequence' => $n->occurrence->sequence] : null,
            'recipient_user_id' => $n->recipient_user_id,
            'recipient_name'    => $n->recipient?->name ?? ($log?->recipient_name ?: null),
            'recipient_email'   => $n->recipient_email,
            'status'            => $status,
            'status_label_ar'   => self::STATUS_LABELS_AR[$status] ?? $status,
            'sent_at'           => ($log?->sent_at ?? $n->sent_at)?->clone()->utc()->toIso8601ZuluString(),
            'created_at'        => $n->created_at?->clone()->utc()->toIso8601ZuluString(),
            'error'             => $error,
            'error_detail'      => $detail,
            'schedule_snapshot' => $this->scheduleSnapshot($n, $secrets),
        ];
    }

    /**
     * Same mapping as ProgramNotificationSender::refresh, without the write. Any «skipped_*» log status is a skip.
     *
     * @return array{0: string, 1: ?string} [status, reason code of a skip]
     */
    private function resolve(ProgramNotification $n, ?NotificationLog $log): array
    {
        if (! $log) {
            $status = $n->status === ProgramNotification::PENDING ? ProgramNotification::QUEUED : (string) $n->status;

            return [$status, $status === ProgramNotification::SKIPPED ? (string) $n->error : null];
        }

        $s = (string) $log->status;
        if (in_array($s, ['sent', 'delivered'], true)) {
            return [ProgramNotification::SENT, null];
        }
        if ($s === 'failed') {
            return [ProgramNotification::FAILED, null];
        }
        if (str_starts_with($s, 'skipped')) {
            // the precise reason the evaluation control recorded at send time wins when it has words (e.g. evaluation_paused), else the
            // log status; payload.skip_reason written by EmailDeliveryPolicy (e.g. not_eligible on a schedule mail) is NOT used here
            $reason = ProgramEvaluationControlService::withheldReason($log->payload);

            return [ProgramNotification::SKIPPED, is_string($reason) && isset(self::SKIP_REASONS_AR[$reason]) ? $reason : $s];
        }

        return [ProgramNotification::QUEUED, null];
    }

    /**
     * The previous / new meeting times an UPDATE mail carried (the ledger payload), so staff can see what each recipient was told.
     * Anything that looks like a meeting link is dropped.
     *
     * @return array<string, mixed>|null
     */
    private function scheduleSnapshot(ProgramNotification $n, array $secrets): ?array
    {
        if ($n->type !== 'program_schedule_updated' || ! is_array($n->payload)) {
            return null;
        }

        // ProgramLifecycle writes {previous: the meetings before, schedule: the meetings now}; `new` / `current` are accepted aliases
        $previous = $n->payload['previous'] ?? $n->payload['previous_schedule'] ?? null;
        $new      = $n->payload['schedule'] ?? $n->payload['new'] ?? $n->payload['new_schedule'] ?? $n->payload['current'] ?? null;
        if ($previous === null && $new === null) {
            return null;
        }

        return ['previous' => $this->meetings($previous, $secrets), 'new' => $this->meetings($new, $secrets)];
    }

    /**
     * A snapshot as a list of meetings, each with its instants as ISO strings (UTC and Netherlands time) beside the stored «Y-m-d H:i:s».
     *
     * @param  array<int, string>  $secrets
     * @return array<int|string, mixed>|null
     */
    private function meetings(mixed $snapshot, array $secrets): ?array
    {
        if (! is_array($snapshot)) {
            return null;
        }
        if (! array_is_list($snapshot)) {
            return $this->scrub($snapshot, $secrets);       // not a list of meetings: shown as stored, minus anything that is a link
        }

        return array_values(array_map(function ($m) use ($secrets) {
            $m = $this->scrub($m, $secrets);
            if (is_array($m)) {
                foreach (['starts_at', 'ends_at'] as $field) {
                    if (isset($m[$field]) && is_string($m[$field])) {
                        try {
                            $at = Carbon::parse($m[$field], 'UTC');
                            $m[$field.'_utc'] = $at->clone()->utc()->toIso8601ZuluString();
                            $m[$field.'_nl']  = AmsterdamWallClock::toLocal($at)->toIso8601String();
                        } catch (\Throwable) {
                            // an unreadable stored instant is left as it was
                        }
                    }
                }
            }

            return $m;
        }, $snapshot));
    }

    /**
     * Drops every key that names a link or a meeting, and every string that contains the course's own meeting link.
     *
     * @param  array<int, string>  $secrets
     */
    private function scrub(mixed $value, array $secrets): mixed
    {
        if (is_string($value)) {
            foreach ($secrets as $secret) {
                if ($secret !== '' && str_contains($value, $secret)) {
                    return null;
                }
            }

            return $value;
        }
        if (! is_array($value)) {
            return $value;
        }

        $out = [];
        foreach ($value as $k => $v) {
            if (is_string($k) && preg_match('/meeting|zoom|join_url|link/i', $k)) {
                continue;
            }
            $out[$k] = $this->scrub($v, $secrets);
        }

        return $out;
    }
}
