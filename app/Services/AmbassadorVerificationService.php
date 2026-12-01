<?php

namespace App\Services;

use App\Exceptions\AmbassadorActivationException;
use App\Models\AmbassadorApplication;
use App\Models\EmailSetting;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * «إرسال رسالة توثيق البريد» for approved ambassadors whose EXISTING account has an unverified email, one at a time or for a selection.
 *
 * It uses the platform's own verification (EmailVerificationService: a signed, expiring link through the email queue and notification_logs)
 * and changes nothing else: no role, no activation, no link. After the person verifies, linking / activation continue under the existing
 * ownership rules. Who is NOT eligible, and why, is decided here for both the single send and the bulk send, so the preview a person
 * confirms is the very rule the send applies (and is re-applied at send time, because things change between the two).
 *
 * Nothing is sent twice: a recent message blocks the next one (cooldown), the per-account send is serialised by a lock, the platform's own
 * rate limit still applies, and a bulk request is identified by a `request_id` whose result is remembered, so replaying the same
 * request (a double click, a retry) sends nothing.
 */
final class AmbassadorVerificationService
{
    public const REASONS = [
        'not_found'             => 'السجل غير موجود',
        'ambassador_not_active' => 'السفير غير نشط (متوقف أو لم يعد سفيرًا)',
        'no_account'            => 'لا يوجد حساب مرتبط أو مطابق للبريد',
        'ambiguous_match'       => 'أكثر من حساب يطابق البريد؛ راجعها يدويًا',
        'invitation_pending'    => 'حساب أُنشئ بدعوة لم تكتمل (يُوثَّق بريده عند إكمالها)',
        'account_inactive'      => 'الحساب غير نشط أو محذوف',
        'already_verified'      => 'البريد موثَّق مسبقًا',
        'no_email'              => 'لا يوجد بريد للحساب',
        'forbidden_target'      => 'حساب مدير نظام: لا يرسل له غير المشرف الأعلى',
        'disabled'              => 'إرسال رسائل التوثيق متوقف من إعدادات البريد',
        'recently_sent'         => 'أُرسلت رسالة توثيق مؤخرًا',
        'throttled'             => 'تجاوز حد الإرسال لهذا الحساب؛ حاول لاحقًا',
    ];

    public function __construct(private readonly EmailVerificationService $verification)
    {
    }

    /**
     * @return array{eligible: bool, reason: ?string, user: ?User}
     */
    public function classify(AmbassadorApplication $a, User $actor): array
    {
        $no = fn (string $reason, ?User $user = null) => ['eligible' => false, 'reason' => $reason, 'user' => $user];

        if ($a->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
            return $no('ambassador_not_active');
        }

        // The account the message goes to: the one linked to the record or, for a record nobody is linked to, the ONE account that already
        // uses its email (several = ambiguous, nothing is sent). Sending changes no link, so the matching account is not «claimed».
        if ($a->user_id) {
            $user = User::withTrashed()->find($a->user_id);
        } else {
            $matches = $this->accountsWithEmailOf($a);
            if (count($matches) > 1) {
                return $no('ambiguous_match');
            }
            $user = $matches[0] ?? null;
        }
        if (! $user) {
            return $no('no_account');
        }
        if ($a->user_id && AmbassadorInvitationService::hasOpenInvitation($a)) {
            return $no('invitation_pending', $user);
        }
        if ($user->trashed() || ! $user->is_active) {
            return $no('account_inactive', $user);
        }
        if ($user->hasVerifiedEmail()) {
            return $no('already_verified', $user);
        }
        if (! $user->email) {
            return $no('no_email', $user);
        }
        if ($user->isSuperAdmin() && ! $actor->isSuperAdmin()) {
            return $no('forbidden_target', $user);
        }
        if (! EmailSetting::isEnabled(EmailVerificationService::TYPE)) {
            return $no('disabled', $user);
        }
        if ($this->sentRecently($user)) {
            return $no('recently_sent', $user);
        }

        return ['eligible' => true, 'reason' => null, 'user' => $user];
    }

    /** @return array<int, User> the accounts (deleted ones included) that use the application's email, at most 3 */
    private function accountsWithEmailOf(AmbassadorApplication $a): array
    {
        $email = mb_strtolower(trim((string) $a->email));

        return $email === '' ? [] : User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->limit(3)->get()->all();
    }

    /** Was a verification message queued or sent to this account within the cooldown? (A failed or held-back one does not count.) */
    public function sentRecently(User $user): bool
    {
        return NotificationLog::query()
            ->where('channel', 'email')
            ->where('type', EmailVerificationService::TYPE)
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subMinutes(max(1, (int) config('ambassadors.verification_cooldown_minutes', 30))))
            ->whereNotIn('status', ['failed', 'skipped_disabled', 'skipped_user_preference'])
            ->exists();
    }

    /** What the details screen shows about verification for the linked account. */
    public function panel(AmbassadorApplication $a, ?User $viewer): ?array
    {
        if ($viewer === null) {
            return null;
        }

        $c = $this->classify($a, $viewer);
        if ($c['user'] === null) {
            return null;   // nothing to verify: no account is linked or matches
        }
        $log = $c['user'] ? NotificationLog::query()->where('channel', 'email')->where('type', EmailVerificationService::TYPE)->where('user_id', $c['user']->id)->latest('id')->first() : null;

        return [
            'can_send' => $c['eligible'] && AmbassadorActivationService::canActivate($viewer),
            'reason'   => $c['reason'],
            'last'     => $log ? [
                'status'    => $log->status,
                'error'     => $log->status === 'failed' ? mb_substr((string) $log->error_message, 0, 160) : null,
                'queued_at' => $log->queued_at ? (string) $log->queued_at : (string) $log->created_at,
                'by'        => $log->triggered_by_user_id ? User::query()->whereKey($log->triggered_by_user_id)->value('name') : null,
            ] : null,
        ];
    }

    /**
     * One account. Returns ['sent' => bool, 'reason' => ?string]; a refusal has a reason from REASONS.
     *
     * @return array{sent: bool, reason: ?string, retry_after: ?int}
     */
    public function sendOne(AmbassadorApplication $a, User $actor): array
    {
        $c = $this->classify($a, $actor);
        if (! $c['eligible']) {
            return ['sent' => false, 'reason' => $c['reason'], 'retry_after' => null];
        }
        $user = $c['user'];

        // two requests for the same account at the same moment: one sends, the other is told a message is on its way
        $lock = Cache::lock('ambassador-verification:'.$user->id, 15);
        if (! $lock->get()) {
            return ['sent' => false, 'reason' => 'recently_sent', 'retry_after' => null];
        }

        try {
            // re-decide inside the lock: the winner of a race has already queued its message
            if ($this->sentRecently($user) || $user->fresh()?->hasVerifiedEmail()) {
                return ['sent' => false, 'reason' => $user->fresh()?->hasVerifiedEmail() ? 'already_verified' : 'recently_sent', 'retry_after' => null];
            }

            $result = $this->verification->resend($user, $actor);
            if ($result['status'] !== EmailVerificationService::SEND_OK) {
                return ['sent' => false, 'reason' => match ($result['status']) {
                    EmailVerificationService::SEND_THROTTLED => 'throttled',
                    EmailVerificationService::SEND_ALREADY_VERIFIED => 'already_verified',
                    EmailVerificationService::SEND_DISABLED => 'disabled',
                    default => 'no_email',
                }, 'retry_after' => $result['retry_after']];
            }

            AuditLogService::log(
                'ambassador.verification_sent', 'AmbassadorApplication', $a->id, $a->full_name, null, null,
                ['by' => $actor->id, 'account_id' => $user->id, 'ambassador_number' => $a->ambassador_number],
            );

            return ['sent' => true, 'reason' => null, 'retry_after' => null];
        } finally {
            $lock->release();
        }
    }

    // ── Bulk ─────────────────────────────────────────────────────────────────

    /**
     * What a send for these records WOULD do, without sending anything.
     *
     * @param  array<int, int>  $ids
     * @return array{eligible: int, excluded: int, total: int, eligible_ids: array<int,int>, excluded_items: array<int, array{id:int, name:?string, reason:string, label:string}>, by_reason: array<string,int>}
     */
    public function preview(array $ids, User $actor): array
    {
        $ids = $this->cleanIds($ids);
        $apps = AmbassadorApplication::query()->whereIn('id', $ids)->get()->keyBy('id');

        $eligible = [];
        $excluded = [];
        foreach ($ids as $id) {
            $a = $apps->get($id);
            if (! $a) {
                $excluded[] = ['id' => $id, 'name' => null, 'reason' => 'not_found', 'label' => self::REASONS['not_found']];

                continue;
            }
            $c = $this->classify($a, $actor);
            if ($c['eligible']) {
                $eligible[] = $id;
            } else {
                $excluded[] = ['id' => $id, 'name' => $this->nameFor($a, (string) $c['reason']), 'reason' => (string) $c['reason'], 'label' => self::REASONS[$c['reason']] ?? (string) $c['reason']];
            }
        }

        $byReason = [];
        foreach ($excluded as $e) {
            $byReason[$e['reason']] = ($byReason[$e['reason']] ?? 0) + 1;
        }

        return [
            'total' => count($ids), 'eligible' => count($eligible), 'excluded' => count($excluded),
            'eligible_ids' => $eligible, 'excluded_items' => $excluded, 'by_reason' => $byReason,
        ];
    }

    /**
     * Sends to the eligible records of the selection. `$requestId` identifies this request: the SAME id again returns the remembered
     * result and sends nothing (a double click, a retry, a replay); the same request running twice at once is refused.
     *
     * @param  array<int, int>  $ids
     * @return array{sent: int, excluded: int, total: int, results: array<int, array{id:int, name:?string, sent:bool, reason:?string, label:?string}>, replayed: bool}
     *
     * @throws AmbassadorActivationException
     */
    public function sendBatch(array $ids, string $requestId, User $actor): array
    {
        $ids = $this->cleanIds($ids);
        $memoryKey = 'ambassador-verification-batch:'.$actor->id.':'.$requestId;

        if (is_array($known = Cache::get($memoryKey))) {
            return ['replayed' => true] + $known;
        }

        $lock = Cache::lock($memoryKey.':running', 300);
        if (! $lock->get()) {
            throw new AmbassadorActivationException('in_progress', 'هذا الطلب قيد التنفيذ الآن. لا تكرّر الضغط.', 409);
        }

        try {
            if (is_array($known = Cache::get($memoryKey))) {
                return ['replayed' => true] + $known;
            }

            $apps = AmbassadorApplication::query()->whereIn('id', $ids)->get()->keyBy('id');
            $results = [];
            $sent = 0;
            foreach ($ids as $id) {
                $a = $apps->get($id);
                if (! $a) {
                    $results[] = ['id' => $id, 'name' => null, 'sent' => false, 'reason' => 'not_found', 'label' => self::REASONS['not_found']];

                    continue;
                }

                $r = $this->sendOne($a, $actor);   // re-decides at send time
                $sent += $r['sent'] ? 1 : 0;
                $results[] = ['id' => $id, 'name' => $this->nameFor($a, (string) $r['reason']), 'sent' => $r['sent'], 'reason' => $r['reason'], 'label' => $r['reason'] ? (self::REASONS[$r['reason']] ?? $r['reason']) : null];
            }

            $summary = ['sent' => $sent, 'excluded' => count($results) - $sent, 'total' => count($ids), 'results' => $results];
            Cache::put($memoryKey, $summary, now()->addMinutes((int) config('ambassadors.verification_batch_memory_minutes', 30)));

            AuditLogService::log(
                'ambassador.verification_batch', 'AmbassadorApplication', null, null, null, null,
                ['by' => $actor->id, 'requested' => count($ids), 'sent' => $sent, 'request_id' => $requestId],
            );

            return ['replayed' => false] + $summary;
        } finally {
            $lock->release();
        }
    }

    /** @param array<int, mixed> $ids @return array<int, int> distinct positive ids, in the order given, never more than the limit */
    private function cleanIds(array $ids): array
    {
        $clean = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $clean[(int) $id] = (int) $id;
            }
        }

        return array_values(array_slice($clean, 0, max(1, (int) config('ambassadors.verification_batch_max', 200))));
    }

    /** The batch result names only records that are accepted ambassadors: an id of someone who was never accepted reveals nothing about them. */
    private function nameFor(AmbassadorApplication $a, string $reason): ?string
    {
        return $reason === 'ambassador_not_active' ? null : (string) $a->full_name;
    }
}
