<?php

namespace App\Services;

use App\Exceptions\AmbassadorActivationException;
use App\Mail\AmbassadorAccountInvitationMail;
use App\Models\AmbassadorAccountInvitation;
use App\Models\AmbassadorApplication;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * «إنشاء حساب سفير وإرسال دعوة»: for an approved ambassador who has NO account yet.
 *
 *  1. invite(): in one transaction on the locked application, re-checks that no account matches the application's email (a match, even an
 *     ambiguous one, is shown for REVIEW and nothing is created), creates the account with the role `ambassador` (inactive, an unusable
 *     random password, email NOT verified), links it to the application WITHOUT activating the profile, stores the invitation (only the
 *     hash of the token) and queues ONE Arabic message with the link. Pressing twice, or two requests at once, create one account and
 *     send one message.
 *  2. complete (accept()): the person opens the link, chooses a password; that proves they control the mailbox, so the email is verified,
 *     the account becomes active and the ambassador profile is switched on. The link is single use and expires. The invitation never
 *     contains a password, and the page never receives one.
 *  3. reissue(): a fresh link (the previous one stops working) for an invitation that expired or was lost; rate limited.
 *
 * The account is held by the application until the invitation is completed (AmbassadorActivationService::link refuses to re-link it).
 */
final class AmbassadorInvitationService
{
    public const MAIL_TYPE = 'ambassador_account_invitation';

    /** Stored in ambassador_applications.acceptance_email_kind (varchar 24): MAIL_TYPE is longer than the column, so a short kind is used. */
    public const ACCEPTANCE_KIND = 'invitation';

    // ── Panel for the details screen ─────────────────────────────────────────

    /**
     * @return array{state: string, created_at: ?string, created_by: ?string, expires_at: ?string, used_at: ?string,
     *               email: array{status: ?string, error: ?string, queued_at: ?string}, can_resend: bool, can_cancel: bool}|null
     */
    public function panel(AmbassadorApplication $a, ?User $viewer): ?array
    {
        $inv = AmbassadorAccountInvitation::query()->where('ambassador_application_id', $a->id)->orderByDesc('id')->first();
        if (! $inv) {
            return null;
        }

        $state = match (true) {
            $inv->used_at !== null => 'completed',
            $inv->revoked_at !== null => 'revoked',
            $inv->isExpired() => 'expired',
            default => 'open',
        };
        $log = $inv->email_log_id ? NotificationLog::query()->find($inv->email_log_id) : null;
        $manages = $viewer !== null && AmbassadorActivationService::canActivate($viewer);   // who sent it and the transport error are for those who manage it

        return [
            'state'      => $state,
            'created_at' => $inv->created_at?->toIso8601String(),
            'created_by' => $manages && $inv->created_by ? User::query()->whereKey($inv->created_by)->value('name') : null,
            'expires_at' => $inv->expires_at?->toIso8601String(),
            'used_at'    => $inv->used_at?->toIso8601String(),
            'email'      => [
                'status'    => $log?->status,
                'error'     => $manages && $log && $log->status === 'failed' ? mb_substr((string) $log->error_message, 0, 160) : null,
                'queued_at' => $log?->queued_at ? (string) $log->queued_at : null,
            ],
            'can_resend' => $manages
                && in_array($state, ['open', 'expired'], true) && $a->account_activated_at === null
                && $a->ambassador_status === AmbassadorApplication::AMBASSADOR_ACTIVE,
            // cancelling needs no «active» status: it is how a record is released from an invitation that will never be completed
            'can_cancel' => $manages && $a->user_id !== null && in_array($state, ['open', 'expired'], true) && $a->account_activated_at === null,
        ];
    }

    /** Accounts that already use this application's email (never more than 3 are read), for review instead of a new account. */
    public function accountsMatching(AmbassadorApplication $a): array
    {
        $email = $this->normalizedEmail($a);
        if ($email === '') {
            return [];
        }

        return User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->limit(3)->get()
            ->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role,
                'email_verified' => $u->email_verified_at !== null, 'is_active' => (bool) $u->is_active && ! $u->trashed(), 'deleted' => $u->trashed(),
            ])->all();
    }

    /** Is there an open (not completed, not replaced) invitation for the account linked to this application? */
    public static function hasOpenInvitation(AmbassadorApplication $a): bool
    {
        if (! $a->user_id) {
            return false;
        }

        // an invitation counts only for the account the record is linked to NOW, and only while that account still exists (a deleted
        // account or a relinked record must not stay blocked by a link nobody can use)
        return AmbassadorAccountInvitation::query()
            ->where('ambassador_application_id', $a->id)->where('user_id', $a->user_id)
            ->whereNull('used_at')->whereNull('revoked_at')
            ->whereIn('user_id', User::query()->select('id'))
            ->exists();
    }

    /** @param int|null $hours the invitation's real validity window; null = the configured default */
    public function expiresText(?int $hours = null): string
    {
        $h = max(1, $hours ?? (int) config('ambassadors.invitation_ttl_hours', 72));
        if ($h % 24 === 0) {
            $d = intdiv($h, 24);

            return match (true) {
                $d === 1 => 'يوم واحد (24 ساعة)',
                $d === 2 => 'يومين',
                default => "{$d} أيام",
            };
        }

        return match (true) {
            $h === 1 => 'ساعة واحدة',
            $h === 2 => 'ساعتين',
            $h <= 10 => "{$h} ساعات",
            default => "{$h} ساعة",
        };
    }

    // ── 1. Create the account and invite ─────────────────────────────────────

    /**
     * @return array{already: bool, user_id: int, mail_queued?: bool}
     *
     * @throws AmbassadorActivationException
     */
    public function invite(AmbassadorApplication $a, User $actor): array
    {
        $queue = null;

        $result = DB::transaction(function () use ($a, $actor, &$queue) {
            $locked = AmbassadorApplication::query()->lockForUpdate()->findOrFail($a->id);
            $this->assertInvitable($locked);

            if ($locked->user_id) {
                // pressed twice (or two requests at once): the first one created the account and sent the message
                if (self::hasOpenInvitation($locked)) {
                    return ['already' => true, 'user_id' => (int) $locked->user_id];
                }
                throw new AmbassadorActivationException('already_linked', 'هذا السجل مرتبط بحساب مسبقًا؛ لا يُنشأ له حساب جديد.', 409);
            }

            $email = $this->normalizedEmail($locked);
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new AmbassadorActivationException('invalid_email', 'بريد مقدّم الطلب غير صالح؛ لا يمكن إنشاء حساب له.');
            }

            $existing = $this->accountsMatching($locked);
            if (count($existing) > 1) {
                throw new AmbassadorActivationException('ambiguous_match', 'يوجد أكثر من حساب مطابق لبريد مقدّم الطلب. راجع الحسابات ثم اربط الحساب الصحيح يدويًا.', 409, ['accounts' => $existing]);
            }
            if (count($existing) === 1) {
                throw new AmbassadorActivationException('account_exists', 'يوجد حساب ببريد مقدّم الطلب مسبقًا، فلا يُنشأ حساب جديد. راجعه ثم اربطه أو أرسل له رسالة توثيق.', 409, ['accounts' => $existing]);
            }

            try {
                $user = new User();
                $user->forceFill([
                    'name'                 => $locked->full_name,
                    'email'                => trim((string) $locked->email),
                    'password'             => Hash::make(Str::random(64)),   // unusable: the person chooses theirs when completing the invitation
                    'role'                 => 'ambassador',
                    'is_active'            => false,                          // no sign-in until the invitation is completed
                    'must_change_password' => false,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                // another request created an account with this email between our check and the insert
                throw new AmbassadorActivationException('account_exists', 'يوجد حساب ببريد مقدّم الطلب مسبقًا، فلا يُنشأ حساب جديد.', 409, ['accounts' => $this->accountsMatching($locked)]);
            }

            if (! app(AmbassadorProfileService::class)->linkAccount($locked, $user, 'invitation', ['invited_by' => $actor->id, 'ownership' => 'pending_invitation'])) {
                throw new AmbassadorActivationException('account_taken', 'تعذّر ربط الحساب الجديد بالسفير.', 409);
            }

            [$invitation, $token] = $this->newInvitation($locked, $user, $actor);
            $queue = [$locked->id, $invitation->id, $token, $actor->id];

            AuditLogService::log(
                'ambassador.account_invited', 'AmbassadorApplication', $locked->id, $locked->full_name,
                ['user_id' => null], ['user_id' => $user->id, 'role' => 'ambassador', 'account_active' => false],
                ['by' => $actor->id, 'ambassador_number' => $locked->ambassador_number, 'invitation_id' => $invitation->id],
            );

            return ['already' => false, 'user_id' => (int) $user->id];
        });

        if ($queue !== null) {
            $result['mail_queued'] = $this->queueMail(...$queue);
        }

        return $result;
    }

    // ── 3. A fresh link ──────────────────────────────────────────────────────

    /**
     * Revokes the open link and sends a new one. Refused when the invitation was already completed, and rate limited so a double click
     * or a retry cannot send two messages.
     *
     * @throws AmbassadorActivationException
     */
    public function reissue(AmbassadorApplication $a, User $actor): void
    {
        $queue = null;

        DB::transaction(function () use ($a, $actor, &$queue) {
            $locked = AmbassadorApplication::query()->lockForUpdate()->findOrFail($a->id);
            $this->assertInvitable($locked);

            if (! $locked->user_id) {
                throw new AmbassadorActivationException('no_invitation', 'لا توجد دعوة لهذا السجل. أنشئ الحساب وأرسل الدعوة أولًا.', 409);
            }
            if ($locked->account_activated_at !== null) {
                throw new AmbassadorActivationException('already_completed', 'اكتملت الدعوة وفُعِّل الحساب؛ لا حاجة لرابط جديد.', 409);
            }

            $latest = AmbassadorAccountInvitation::query()->where('ambassador_application_id', $locked->id)->orderByDesc('id')->first();
            if (! $latest || $latest->used_at !== null) {
                throw new AmbassadorActivationException('no_invitation', 'لا توجد دعوة مفتوحة لهذا السجل.', 409);
            }

            $key = $this->limiterKey($locked->id);
            if (RateLimiter::tooManyAttempts($key, 1)) {
                throw new AmbassadorActivationException('throttled', 'أُرسلت رسالة دعوة قبل قليل. انتظر قليلًا قبل إرسال رابط جديد.', 429, ['retry_after' => RateLimiter::availableIn($key)]);
            }

            $user = User::withTrashed()->lockForUpdate()->find($locked->user_id);
            if (! $user || $user->trashed()) {
                throw new AmbassadorActivationException('account_missing', 'الحساب الذي أُنشئ بالدعوة لم يعد موجودًا.', 409);
            }

            AmbassadorAccountInvitation::query()->where('ambassador_application_id', $locked->id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            [$invitation, $token] = $this->newInvitation($locked, $user, $actor);
            $queue = [$locked->id, $invitation->id, $token, $actor->id];

            AuditLogService::log(
                'ambassador.invitation_resent', 'AmbassadorApplication', $locked->id, $locked->full_name, null, null,
                ['by' => $actor->id, 'invitation_id' => $invitation->id, 'previous_invitation_id' => $latest->id],
            );
        });

        if ($queue !== null) {
            $this->queueMail(...$queue);
        }
    }

    // ── 4. Cancel an invitation that will never be completed ─────────────────

    /**
     * Revokes the open link and releases the record: the account the invitation created is deleted when it never became real (still
     * inactive, never verified, never signed in), so its email is free again; the record goes back to «no account».
     *
     * @return array{account_deleted: bool}
     *
     * @throws AmbassadorActivationException
     */
    public function cancel(AmbassadorApplication $a, User $actor): array
    {
        return DB::transaction(function () use ($a, $actor) {
            $locked = AmbassadorApplication::query()->lockForUpdate()->findOrFail($a->id);
            if (! $locked->user_id || AmbassadorAccountInvitation::query()->where('ambassador_application_id', $locked->id)->where('user_id', $locked->user_id)->doesntExist()) {
                throw new AmbassadorActivationException('no_invitation', 'لا توجد دعوة لهذا السجل.', 409);
            }
            if ($locked->account_activated_at !== null) {
                throw new AmbassadorActivationException('already_completed', 'اكتملت الدعوة وفُعِّل الحساب؛ لا يمكن إلغاؤها.', 409);
            }

            $deleted = $this->release($locked);
            AuditLogService::log(
                'ambassador.invitation_cancelled', 'AmbassadorApplication', $locked->id, $locked->full_name, null, null,
                ['by' => $actor->id, 'account_deleted' => $deleted],
            );

            return ['account_deleted' => $deleted];
        });
    }

    /** Called when the record itself is deleted: its open links stop working and an account that was never used is not left holding the email. */
    public function abandon(AmbassadorApplication $a): void
    {
        DB::transaction(function () use ($a) {
            $locked = AmbassadorApplication::query()->lockForUpdate()->find($a->id);
            if ($locked && $locked->user_id && $locked->account_activated_at === null) {
                $this->release($locked);
            } else {
                AmbassadorAccountInvitation::query()->where('ambassador_application_id', $a->id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            }
        });
    }

    /** A hard delete would cascade into records the law makes us keep (orders, invoices, manual payments, registrations). */
    private function hasFinancialHistory(int $userId): bool
    {
        foreach (['orders' => 'user_id', 'invoices' => 'user_id', 'manual_payments' => 'student_id', 'registrations' => 'user_id', 'financial_transactions' => 'user_id'] as $table => $column) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table) && DB::table($table)->where($column, $userId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Runs inside the caller's transaction. @return bool whether the (never used) account was deleted */
    private function release(AmbassadorApplication $locked): bool
    {
        AmbassadorAccountInvitation::query()->where('ambassador_application_id', $locked->id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $user = User::withTrashed()->lockForUpdate()->find($locked->user_id);
        $wasMadeByInvitation = $user && AmbassadorAccountInvitation::query()->where('ambassador_application_id', $locked->id)->where('user_id', $user->id)->exists();
        $neverUsed = $user && $user->role === 'ambassador' && ! $user->is_active && $user->email_verified_at === null && $user->last_login_at === null
            && $user->anonymized_at === null && ! $this->hasFinancialHistory($user->id);

        $locked->forceFill(['user_id' => null, 'acceptance_email_kind' => null, 'acceptance_email_log_id' => null, 'account_activated_at' => null,
            'account_activated_by' => null, 'activation_role_before' => null])->saveQuietly();

        if ($user && $wasMadeByInvitation && $neverUsed) {
            $user->tokens()->delete();
            $user->forceDelete();

            return true;
        }

        return false;
    }

    // ── 2. The person completes it ───────────────────────────────────────────

    /**
     * What the public page may show for a link: only whether it can still be used, the name and a masked email.
     *
     * @return array{status: string, name?: string, email_masked?: string}
     */
    public function inspect(string $token): array
    {
        $inv = $this->find($token);
        if (! $inv) {
            return ['status' => 'invalid'];
        }
        if ($inv->used_at !== null) {
            return ['status' => 'used'];
        }
        if ($inv->revoked_at !== null) {
            return ['status' => 'invalid'];
        }
        if ($inv->isExpired()) {
            return ['status' => 'expired'];
        }

        $app = AmbassadorApplication::query()->find($inv->ambassador_application_id);
        $user = User::query()->find($inv->user_id);
        if (! $app || ! $user || $app->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
            return ['status' => 'invalid'];
        }

        return ['status' => 'valid', 'name' => (string) $app->full_name, 'email_masked' => self::maskEmail((string) $user->email)];
    }

    /**
     * Sets the password, verifies the email, activates the account and the ambassador profile, and burns the link: all in one
     * transaction, so a second use of the same link (even at the same moment) is refused.
     *
     * @throws AmbassadorActivationException  reason: invalid | expired | used
     */
    public function accept(string $token, string $password): void
    {
        DB::transaction(function () use ($token, $password) {
            // the same lock order as reissue() (application, account, then the link) so the two can never deadlock
            $peek = $this->find($token);
            if ($peek) {
                AmbassadorApplication::query()->lockForUpdate()->find($peek->ambassador_application_id);
                User::query()->lockForUpdate()->find($peek->user_id);
            }
            $inv = $peek ? AmbassadorAccountInvitation::query()->lockForUpdate()->find($peek->id) : null;

            if (! $inv || $inv->revoked_at !== null) {
                throw new AmbassadorActivationException('invalid', 'رابط الدعوة غير صالح. اطلب من الإدارة رابطًا جديدًا.', 410);
            }
            if ($inv->used_at !== null) {
                throw new AmbassadorActivationException('used', 'استُخدم رابط الدعوة هذا من قبل. إذا كنت أكملته فسجّل الدخول، وإلا اطلب رابطًا جديدًا.', 410);
            }
            if ($inv->isExpired()) {
                throw new AmbassadorActivationException('expired', 'انتهت صلاحية رابط الدعوة. اطلب من الإدارة رابطًا جديدًا.', 410);
            }

            $app = AmbassadorApplication::query()->lockForUpdate()->find($inv->ambassador_application_id);
            $user = User::query()->lockForUpdate()->find($inv->user_id);

            // the record, the account and the link must still be the ones the invitation was made for
            if (! $app || ! $user
                || (int) $app->user_id !== (int) $user->id
                || $app->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE
                || $app->account_activated_at !== null
                || $user->role !== 'ambassador'
                || $user->is_active                       // activated by hand meanwhile: the link no longer describes this account
                || $user->email_verified_at !== null
                || mb_strtolower(trim((string) $user->email)) !== $this->normalizedEmail($app)) {
                throw new AmbassadorActivationException('invalid', 'رابط الدعوة لم يعد صالحًا لهذا السجل. اطلب من الإدارة رابطًا جديدًا.', 410);
            }

            $user->forceFill([
                'password'             => Hash::make($password),
                'email_verified_at'    => now(),
                'is_active'            => true,
                'must_change_password' => false,
                'remember_token'       => Str::random(60),
            ])->save();
            $user->tokens()->delete();
            $user->flushPermissionCache();

            $app->update([
                'account_activated_at'   => now(),
                'account_activated_by'   => $inv->created_by,
                'activation_role_before' => null,
            ]);
            $inv->update(['used_at' => now()]);

            AuditLogService::log(
                'ambassador.invitation_accepted', 'AmbassadorApplication', $app->id, $app->full_name,
                ['account_activated' => false, 'email_verified' => false], ['account_activated' => true, 'email_verified' => true],
                ['via' => 'invitation', 'account_id' => $user->id, 'invited_by' => $inv->created_by, 'invitation_id' => $inv->id, 'ambassador_number' => $app->ambassador_number],
            );
            AuditLogService::log('email_verified', 'User', $user->id, $user->name, null, null, ['via' => 'ambassador_invitation']);
        });
    }

    // ── Internals ────────────────────────────────────────────────────────────

    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $mask = fn (string $s) => $s === '' ? '' : mb_substr($s, 0, 1).str_repeat('•', max(2, min(6, mb_strlen($s) - 1)));
        $dot = strrpos($domain, '.');

        return $mask($local).'@'.($dot === false ? $mask($domain) : $mask(substr($domain, 0, $dot)).substr($domain, $dot));
    }

    private function find(string $token): ?AmbassadorAccountInvitation
    {
        return $token === '' ? null : AmbassadorAccountInvitation::query()->where('token_hash', AmbassadorAccountInvitation::hashToken($token))->first();
    }

    private function normalizedEmail(AmbassadorApplication $a): string
    {
        return mb_strtolower(trim((string) $a->email));
    }

    private function limiterKey(int $applicationId): string
    {
        return 'ambassador-invitation:'.$applicationId;
    }

    /** @throws AmbassadorActivationException */
    private function assertInvitable(AmbassadorApplication $a): void
    {
        if ($a->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
            throw new AmbassadorActivationException('status_not_active', 'لا تُرسل دعوة لسفير حالته ليست «نشط». غيّر حالة السفير أولًا.');
        }
    }

    /** @return array{0: AmbassadorAccountInvitation, 1: string} the invitation and the PLAIN token (which exists nowhere else) */
    private function newInvitation(AmbassadorApplication $a, User $user, User $actor): array
    {
        $token = Str::random(64);
        $invitation = AmbassadorAccountInvitation::create([
            'ambassador_application_id' => $a->id,
            'user_id'                   => $user->id,
            'token_hash'                => AmbassadorAccountInvitation::hashToken($token),
            'expires_at'                => now()->addHours(max(1, (int) config('ambassadors.invitation_ttl_hours', 72))),
            'created_by'                => $actor->id,
        ]);

        // the message about this event is the invitation; an earlier «register with this email» notice must not be followed by a second
        $a->update(['acceptance_email_kind' => self::ACCEPTANCE_KIND, 'acceptance_email_log_id' => null]);
        RateLimiter::hit($this->limiterKey($a->id), max(1, (int) config('ambassadors.invitation_resend_seconds', 60)));

        return [$invitation, $token];
    }

    /** The message must state the window THIS link really has (its own expires_at), not whatever the configuration says now. */
    private function validityHours(AmbassadorAccountInvitation $invitation): int
    {
        $minutes = max(1, $invitation->created_at->diffInMinutes($invitation->expires_at, true));

        return max(1, (int) ceil($minutes / 60));
    }

    /** Queued AFTER the commit, so a rolled-back creation never sends anything; the token travels only inside the message. */
    private function queueMail(int $applicationId, int $invitationId, string $token, int $actorId): bool
    {
        $queued = true;
        DB::afterCommit(function () use ($applicationId, $invitationId, $token, $actorId, &$queued) {
            $application = AmbassadorApplication::query()->find($applicationId);
            $invitation = AmbassadorAccountInvitation::query()->find($invitationId);
            $user = $invitation ? User::query()->find($invitation->user_id) : null;
            if (! $application || ! $invitation || ! $user) {
                $queued = false;

                return;
            }

            $frontend = rtrim((string) config('app.frontend_url', config('app.url')), '/');
            // the token is in the URL FRAGMENT: it is never sent to a server, a proxy log or a referrer
            $url = $frontend.'/ambassador-invitation#t='.$token;

            $logId = EmailService::dispatch(
                self::MAIL_TYPE,
                $user->email,
                (string) $application->full_name,
                $user->id,
                new AmbassadorAccountInvitationMail((string) $application->full_name, $url, $this->expiresText($this->validityHours($invitation)), $application->ambassador_number),
                'تم إنشاء حسابك كسفير في منصة EMC — أكمل الدعوة',
                // the log keeps who and what, never the link
                ['ambassador_application_id' => $application->id, 'invitation_id' => $invitationId],
                ['triggered_by_user_id' => $actorId],
            );

            if ($logId !== null) {
                $invitation->update(['email_log_id' => $logId]);
                AmbassadorApplication::query()->whereKey($applicationId)->update(['acceptance_email_log_id' => $logId]);
            } else {
                $queued = false;
                Log::error('Ambassador invitation email could not be queued', ['ambassador_application_id' => $applicationId, 'invitation_id' => $invitationId]);
            }
        });

        return $queued;
    }
}
