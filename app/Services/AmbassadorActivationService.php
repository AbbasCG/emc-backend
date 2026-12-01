<?php

namespace App\Services;

use App\Exceptions\AmbassadorActivationException;
use App\Mail\AmbassadorStatusChangedMail;
use App\Models\AmbassadorApplication;
use App\Models\NotificationLog;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns an approved ambassador's ACCOUNT on: the account's role becomes `ambassador`, the profile is switched on, and ONE acceptance
 * message is queued. The ambassador record is the approved application (see AmbassadorProfileService); this class owns what ties it to
 * the account.
 *
 * ONE ROLE PER ACCOUNT. The system stores a single role per user, so activating an account REPLACES its role. That is silent only for a
 * learner account (`student`), whose learning records (courses, certificates, invoices) are untouched by a role change because learning
 * is not a role. Any other role (administrative, operational, a volunteer or department role…) is replaced only after an explicit
 * confirmation from a person who holds `ambassadors.activate_account`, and an administrator-level account only by a super admin.
 *
 * Two entry points, one rule set:
 *   - atApproval(): called inside the transaction that approves the application; activates by itself only when that is safe (a linked,
 *     active, verified-email learner account AND the server saw the applicant submit while signed in to it); otherwise the approval
 *     stands and the state is «pending link» / «pending activation», for the manual action (which asks an admin to confirm ownership).
 *   - activate(): the manual action «تفعيل حساب السفير» for ambassadors approved earlier (or whose first attempt was held back).
 * Both are idempotent: activating twice changes nothing and sends nothing more, so a double click or a replay is harmless.
 */
final class AmbassadorActivationService
{
    /** Roles that may be replaced without asking: a plain learner, or an account that already is an ambassador. */
    public const SAFE_ROLES = ['student', 'ambassador'];

    /** Accounts only a super admin may re-role (the same line UserRoleController draws for privileged roles). */
    private const SUPER_ADMIN_ONLY_TARGETS = ['super_admin', 'tech_admin', 'executive_admin', 'admin'];

    public const STATE_ACTIVATED = 'activated';
    public const STATE_PENDING_LINK = 'pending_link';
    public const STATE_PENDING_ACTIVATION = 'pending_activation';
    /** The platform created the account and sent an invitation that has not been completed yet (the list loads `has_pending_invitation`). */
    public const STATE_PENDING_INVITATION = 'pending_invitation';

    // ── What the screen shows ────────────────────────────────────────────────

    /** pending_link | pending_invitation | pending_activation | activated, or null for a record that is not an ambassador. */
    public static function stateOf(AmbassadorApplication $a): ?string
    {
        if ($a->ambassador_status === null) {
            return null;
        }
        if ($a->account_activated_at !== null) {
            return self::STATE_ACTIVATED;
        }
        if (! $a->user_id) {
            return self::STATE_PENDING_LINK;
        }

        // `has_pending_invitation` is loaded by the list (one subquery); a record read on its own asks the table
        $pending = $a->getAttribute('has_pending_invitation');
        if ($pending === null) {
            $pending = AmbassadorInvitationService::hasOpenInvitation($a);
        }

        return $pending ? self::STATE_PENDING_INVITATION : self::STATE_PENDING_ACTIVATION;
    }

    /**
     * Everything the details screen needs to decide what to offer, in one array (never the applicant's own data).
     *
     * @return array<string, mixed>
     */
    public function describe(AmbassadorApplication $a, ?User $viewer): array
    {
        $user = $a->user_id ? User::withTrashed()->find($a->user_id) : null;
        $invitations = app(AmbassadorInvitationService::class);
        $inviteOpen = $user !== null && $a->account_activated_at === null && AmbassadorInvitationService::hasOpenInvitation($a);
        $blockers = [];
        if ($a->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
            $blockers[] = 'status_not_active';
        }
        if ($inviteOpen) {
            // the account is waiting for its owner to complete the invitation: nobody activates it by hand in the meantime
            $blockers[] = 'invitation_pending';
        }
        if (! $user) {
            $blockers[] = 'no_account';
        } else {
            if ($user->trashed() || ! $user->is_active) {
                $blockers[] = 'account_inactive';
            }
            if ($user->email_verified_at === null) {
                $blockers[] = 'email_unverified';
            }
        }

        $needsConfirmation = $user !== null && ! in_array($user->role, self::SAFE_ROLES, true);

        $proven = $user !== null && AmbassadorProfileService::ownershipProven($a, $user);

        // an approved, active ambassador nobody is linked to: may the platform create the account? Or does an account already use the email?
        $unlinkedActive = ! $a->user_id && $a->ambassador_status === AmbassadorApplication::AMBASSADOR_ACTIVE;
        $matches = $unlinkedActive ? $invitations->accountsMatching($a) : [];
        $canManage = $viewer !== null && self::canActivate($viewer);

        return [
            'state' => self::stateOf($a),
            // «إنشاء حساب سفير وإرسال دعوة»: only when no account has the email; otherwise the case is shown for review
            'can_invite' => $canManage && $unlinkedActive && $matches === [] && filter_var(trim((string) $a->email), FILTER_VALIDATE_EMAIL) !== false,
            'email_matches' => $canManage ? $matches : [],
            'invitation' => $invitations->panel($a, $viewer),
            // for the linked account, or for the ONE account that already uses the email of a record nobody is linked to
            'verification' => $canManage ? app(AmbassadorVerificationService::class)->panel($a, $viewer) : null,
            'account' => $user ? [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role,
                'email_verified' => $user->email_verified_at !== null, 'is_active' => (bool) $user->is_active && ! $user->trashed(),
            ] : null,
            'blockers' => $blockers,
            'requires_role_confirmation' => $needsConfirmation,
            // did the applicant submit while signed in to this account (proven by the server), or must an admin confirm ownership?
            'ownership' => $user === null ? null : ($proven ? 'proven' : 'unproven'),
            'requires_ownership_confirmation' => $user !== null && ! $proven && $a->account_activated_at === null,
            'activated_at' => $a->account_activated_at?->toIso8601String(),
            'activated_by' => $a->account_activated_by ? User::query()->whereKey($a->account_activated_by)->value('name') : null,
            'role_before' => $a->activation_role_before,
            'email' => $this->emailState($a),
            'can_activate' => $viewer !== null && self::canActivate($viewer) && $blockers === [] && $a->account_activated_at === null,
            // an approved record nobody is linked to yet: an authorised admin links the account after verifying ownership
            // who submitted the application (a signed-in account), so the admin can see whether it came from inside the linked account
            'submitter' => $a->created_by ? ['id' => (int) $a->created_by, 'name' => User::query()->whereKey($a->created_by)->value('name'), 'verified_source' => $a->submitter_proof === AmbassadorProfileService::PROOF_FIRST_PARTY] : null,
            // an approved record nobody is linked to yet (or whose account was deleted / deactivated): an authorised admin links the
            // account after verifying ownership
            'can_link' => $viewer !== null && self::canActivate($viewer) && ($user === null || $user->trashed() || ! $user->is_active)
                && ! $inviteOpen
                && $a->account_activated_at === null && $a->ambassador_status === AmbassadorApplication::AMBASSADOR_ACTIVE,
        ];
    }

    /** @return array{kind: ?string, status: ?string, error: ?string, queued_at: ?string} */
    public function emailState(AmbassadorApplication $a): array
    {
        $log = $a->acceptance_email_log_id ? NotificationLog::query()->find($a->acceptance_email_log_id) : null;

        return [
            'kind' => $a->acceptance_email_kind,
            'status' => $log?->status,
            'error' => $log && $log->status === 'failed' ? mb_substr((string) $log->error_message, 0, 160) : null,
            'queued_at' => $log?->queued_at ? (string) $log->queued_at : null,
        ];
    }

    public static function canActivate(?User $user): bool
    {
        return $user !== null
            && ($user->isSuperAdmin() || $user->isTechAdmin() || $user->hasPermission(Permissions::AMBASSADORS_ACTIVATE_ACCOUNT));
    }

    // ── At approval ──────────────────────────────────────────────────────────

    /**
     * Call INSIDE the transaction that approved the application (after AmbassadorProfileService::syncWithApplicationStatus): activates
     * the linked account when that is safe and queues the single acceptance message, or leaves the approval standing as pending.
     *
     * @return ?string the state (activated | pending_link | pending_activation), or null when the ambassador is paused / retired:
     *                 nothing is activated or queued here, so the caller sends the ordinary status message instead
     */
    public function atApproval(AmbassadorApplication $a, User $actor): ?string
    {
        $a->refresh();  // the caller's model predates the row locks taken elsewhere: decide on the current row

        if ($a->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
            // approved again after a pause / retirement: the workflow never reinstates, so nothing is activated
            return null;
        }

        if ($a->account_activated_at !== null) {
            return self::STATE_ACTIVATED;
        }

        $user = $a->user_id ? User::query()->lockForUpdate()->find($a->user_id) : null;
        if ($user && $user->is_active && $user->email_verified_at !== null && in_array($user->role, self::SAFE_ROLES, true) && $user->id !== $actor->id
            && AmbassadorProfileService::ownershipProven($a, $user)) {
            // The role changes by itself ONLY when the server proved the applicant submitted while signed in to this very account (a
            // matching email, even a verified one, proves nothing about who typed it), and the account is a plain learner. Everything
            // else stands as «بانتظار التفعيل» for the manual action, which asks an admin to confirm ownership (and the role, if any).
            $this->switchOn($a, $user, $actor, 'approval', 'application_signed_in');
            $this->queueAcceptanceEmail($a, AmbassadorStatusChangedMail::VARIANT_ACTIVATED);

            return self::STATE_ACTIVATED;
        }

        $this->queueAcceptanceEmail($a, $user ? AmbassadorStatusChangedMail::VARIANT_PENDING_ACTIVATION : AmbassadorStatusChangedMail::VARIANT_PENDING_LINK);

        return $user ? self::STATE_PENDING_ACTIVATION : self::STATE_PENDING_LINK;
    }

    // ── The manual link ──────────────────────────────────────────────────────

    /**
     * «ربط الحساب»: an authorised admin links an approved, unlinked record to the account they verified belongs to the applicant. The
     * account is named by `email` (an exact match) or `user_id`. Needs `confirm_ownership` (the admin attests they verified it), and
     * the person who submitted the application cannot be the one who vouches for it; nobody links their own account. Writes the link
     * with who confirmed it to the audit log. Linking changes no role and sends no message (activation does).
     *
     * @return array{state: ?string, already: bool, user_id: int}
     */
    public function link(AmbassadorApplication $a, User $actor, ?int $userId, ?string $email, bool $confirmOwnership): array
    {
        return DB::transaction(function () use ($a, $actor, $userId, $email, $confirmOwnership) {
            $locked = AmbassadorApplication::query()->lockForUpdate()->findOrFail($a->id);

            if ($locked->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
                throw new AmbassadorActivationException('status_not_active', 'لا يُربط حساب بسجل سفير حالته ليست «نشط».');
            }

            $target = null;
            if ($userId) {
                $target = User::query()->find($userId);
            } elseif ($email !== null && trim($email) !== '') {
                $matches = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->limit(2)->get();
                $target = $matches->count() === 1 ? $matches->first() : null;
            }
            if (! $target) {
                throw new AmbassadorActivationException('account_not_found', 'لم يُعثر على حساب واحد مطابق. أدخل البريد الكامل للحساب أو معرّفه.', 404);
            }

            if ((int) $locked->user_id === (int) $target->id) {
                return ['state' => self::stateOf($locked), 'already' => true, 'user_id' => $target->id];
            }
            if ($locked->user_id && $locked->account_activated_at === null && AmbassadorInvitationService::hasOpenInvitation($locked)) {
                // the platform created this account and its owner has not completed the invitation: the record is not free to move
                throw new AmbassadorActivationException('invitation_pending', 'أُنشئ لهذا السفير حساب بدعوة لم تكتمل بعد، فلا يُربط بحساب آخر. أرسل رابطًا جديدًا إن انتهت صلاحية الدعوة.', 409);
            }
            if ($locked->user_id) {
                // a link to an account that no longer exists or can no longer sign in does not hold the record
                $current = User::withTrashed()->find($locked->user_id);
                if ($current && ! $current->trashed() && $current->is_active) {
                    throw new AmbassadorActivationException('already_linked', 'هذا السجل مرتبط بحساب آخر مسبقًا.', 409);
                }
                $locked->user_id = null;
            }
            if (! $target->is_active) {
                throw new AmbassadorActivationException('account_inactive', 'الحساب المطلوب غير نشط.');
            }
            if ($target->email_verified_at === null) {
                throw new AmbassadorActivationException('email_unverified', 'بريد الحساب المطلوب غير موثَّق؛ لا يُربط حساب لم تتحقق ملكيته.');
            }
            if (in_array($target->role, self::SUPER_ADMIN_ONLY_TARGETS, true) && ! $actor->isSuperAdmin()) {
                throw new AmbassadorActivationException('forbidden_role', 'لا يربط حسابًا بهذا المستوى إلا المشرف الأعلى.', 403);
            }
            if ($locked->account_activated_at !== null) {
                throw new AmbassadorActivationException('already_activated', 'هذا السجل مفعَّل لحساب سابق؛ لا يُربط بحساب آخر قبل مراجعته.', 409);
            }
            if ($target->id === $actor->id) {
                throw new AmbassadorActivationException('self_link', 'لا يمكنك ربط حسابك أنت بنفسك.', 403);
            }
            if ($locked->created_by !== null && (int) $locked->created_by === (int) $actor->id) {
                throw new AmbassadorActivationException('submitter_cannot_confirm', 'لا يمكنك تأكيد ملكية حساب لطلب قدّمتَه أنت بنفسك. يؤكدها مشرف آخر.', 403);
            }
            if (! $confirmOwnership) {
                throw new AmbassadorActivationException(
                    'needs_ownership_confirmation',
                    'تحقّق من أن مقدّم الطلب يملك هذا الحساب (البريد المتطابق وحده لا يثبت ذلك) ثم أكّد الملكية صراحةً للمتابعة.',
                    409,
                );
            }

            if (! app(AmbassadorProfileService::class)->linkAccount($locked, $target, 'manual', [
                'ownership' => 'admin_confirmed', 'confirmed_by' => $actor->id, 'submitted_by' => $locked->created_by,
                'submitter_proof' => $locked->submitter_proof, 'matches_submitter' => $locked->created_by !== null && (int) $locked->created_by === (int) $target->id,
            ])) {
                throw new AmbassadorActivationException('account_taken', 'هذا الحساب مرتبط بسفير آخر مسبقًا.', 409);
            }

            return ['state' => self::stateOf($locked->fresh()), 'already' => false, 'user_id' => $target->id];
        });
    }

    // ── The manual action ────────────────────────────────────────────────────

    /**
     * «تفعيل حساب السفير». Refusals are AmbassadorActivationException (a machine reason + an Arabic message). A second call for an
     * already-activated account returns the same result and changes nothing.
     *
     * @return array{state: string, role_before: ?string, already: bool}
     */
    public function activate(AmbassadorApplication $a, User $actor, bool $confirmRoleReplace, ?string $expectedRole = null, bool $confirmOwnership = false): array
    {
        return DB::transaction(function () use ($a, $actor, $confirmRoleReplace, $expectedRole, $confirmOwnership) {
            $locked = AmbassadorApplication::query()->lockForUpdate()->findOrFail($a->id);

            if ($locked->account_activated_at !== null) {
                return ['state' => self::STATE_ACTIVATED, 'role_before' => $locked->activation_role_before, 'already' => true];
            }
            if ($locked->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
                throw new AmbassadorActivationException('status_not_active', 'لا يمكن تفعيل حساب سفير حالته ليست «نشط». غيّر حالة السفير أولًا.');
            }
            if (! $locked->user_id) {
                throw new AmbassadorActivationException('no_account', 'لا يوجد حساب مرتبط بهذا السفير بعد («بانتظار ربط الحساب»).');
            }

            if (AmbassadorInvitationService::hasOpenInvitation($locked)) {
                throw new AmbassadorActivationException('invitation_pending', 'أُنشئ هذا الحساب بدعوة لم تكتمل بعد؛ يُفعَّل ملف السفير عندما يكمل صاحبه الدعوة بتعيين كلمة المرور.', 409);
            }

            $user = User::query()->lockForUpdate()->find($locked->user_id);
            if (! $user || ! $user->is_active) {
                throw new AmbassadorActivationException('account_inactive', 'الحساب المرتبط غير نشط.');
            }
            if ($user->email_verified_at === null) {
                throw new AmbassadorActivationException('email_unverified', 'بريد الحساب المرتبط غير موثَّق؛ لا يُفعَّل حساب لم تتحقق ملكيته.');
            }
            if ($user->id === $actor->id) {
                throw new AmbassadorActivationException('self_activation', 'لا يمكنك تفعيل حسابك أنت بنفسك.', 403);
            }

            // Ownership: proven by the server when the application was submitted while signed in to this account; otherwise an admin must
            // confirm they verified that the applicant owns it (the email on the form is only text somebody typed).
            $proven = AmbassadorProfileService::ownershipProven($locked, $user);
            if (! $proven && $locked->created_by !== null && (int) $locked->created_by === (int) $actor->id) {
                // the person who submitted this application cannot also be the one who vouches that it belongs to that account
                throw new AmbassadorActivationException('submitter_cannot_confirm', 'لا يمكنك تأكيد ملكية حساب لطلب قدّمتَه أنت بنفسك. يؤكدها مشرف آخر.', 403);
            }
            if (! $proven && ! $confirmOwnership) {
                throw new AmbassadorActivationException(
                    'needs_ownership_confirmation',
                    'لم يثبت أن مقدّم الطلب يملك هذا الحساب (لم يُقدَّم الطلب من داخله). تحقّق من الملكية ثم أكّدها صراحةً للمتابعة.',
                    409,
                );
            }

            if (! in_array($user->role, self::SAFE_ROLES, true)) {
                if (in_array($user->role, self::SUPER_ADMIN_ONLY_TARGETS, true) && ! $actor->isSuperAdmin()) {
                    throw new AmbassadorActivationException('forbidden_role', 'لا يستبدل دورًا بهذا المستوى إلا المشرف الأعلى.', 403);
                }
                // the confirmation is for the role the admin SAW: if the account's role changed since, it is not a confirmation of this one
                if (! $confirmRoleReplace || $expectedRole !== $user->role) {
                    throw new AmbassadorActivationException(
                        'needs_confirmation',
                        'يحمل هذا الحساب الدور «'.$user->role.'». النظام يخزّن دورًا واحدًا لكل حساب، واستبداله بـ«سفير» يغيّر صلاحيات الحساب. أكّد الاستبدال صراحةً للمتابعة.',
                        409,
                    );
                }
            }

            $before = $user->role;
            $this->switchOn($locked, $user, $actor, 'manual', $proven ? 'application_signed_in' : 'admin_confirmed');
            $this->queueAcceptanceEmail($locked, AmbassadorStatusChangedMail::VARIANT_ACTIVATED);

            return ['state' => self::STATE_ACTIVATED, 'role_before' => $before, 'already' => false];
        });
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /** The role change, the activation columns and the audit trail: all inside the caller's transaction. */
    private function switchOn(AmbassadorApplication $a, User $user, User $actor, string $via, string $ownership): void
    {
        $before = $user->role;
        if ($before !== 'ambassador') {
            $user->update(['role' => 'ambassador']);
            $user->flushPermissionCache();
            app(ActivityLogger::class)->log('user_role_changed', $user, oldValues: ['role' => $before], newValues: ['role' => 'ambassador']);
        }

        $a->update([
            'account_activated_at' => now(),
            'account_activated_by' => $actor->id,
            'activation_role_before' => $before,
        ]);

        AuditLogService::log(
            'ambassador.account_activated',
            'AmbassadorApplication',
            $a->id,
            $a->full_name,
            ['role' => $before, 'account_activated' => false],
            ['role' => 'ambassador', 'account_activated' => true, 'user_id' => $user->id],
            ['via' => $via, 'ownership' => $ownership, 'submitted_by' => $a->created_by, 'account_id' => $user->id, 'ambassador_number' => $a->ambassador_number],
        );
    }

    /**
     * Reserves the message inside the transaction (so two requests cannot both send) and queues it AFTER the commit. One message per
     * kind: a pending notice is sent once, and «activated» is sent once, whenever it first becomes true. A notice is never sent after
     * the activation message, and a second notice for the same state is never sent.
     */
    private function queueAcceptanceEmail(AmbassadorApplication $a, string $kind): void
    {
        $current = $a->acceptance_email_kind;
        $isUpgradeToActivated = $kind === AmbassadorStatusChangedMail::VARIANT_ACTIVATED && $current !== AmbassadorStatusChangedMail::VARIANT_ACTIVATED;
        if ($current !== null && ! $isUpgradeToActivated) {
            return;
        }

        $a->update(['acceptance_email_kind' => $kind, 'acceptance_email_log_id' => null]);

        $applicationId = $a->id;
        DB::afterCommit(function () use ($applicationId, $kind) {
            $application = AmbassadorApplication::query()->find($applicationId);
            if (! $application) {
                return;
            }

            $account = $kind === AmbassadorStatusChangedMail::VARIANT_ACTIVATED && $application->user_id ? User::query()->find($application->user_id) : null;
            $to = $account?->email ?: $application->email;
            $frontend = rtrim((string) config('app.frontend_url', config('app.url')), '/');
            $url = match ($kind) {
                AmbassadorStatusChangedMail::VARIANT_ACTIVATED => $frontend.'/dashboard/ambassador/profile',
                AmbassadorStatusChangedMail::VARIANT_PENDING_LINK => $frontend.'/register',
                default => $frontend.'/login',
            };

            $mail = new AmbassadorStatusChangedMail(
                $application->full_name, 'approved', null, null, $kind, $application->ambassador_number, $url,
            );

            $logId = EmailService::dispatch(
                'ambassador_status_changed',
                $to,
                $application->full_name,
                $account?->id,
                $mail,
                $kind === AmbassadorStatusChangedMail::VARIANT_ACTIVATED ? 'تم تفعيل ملفك كسفير — منصة EMC' : 'تمت الموافقة على طلبك كسفير للتحول الرقمي — منصة EMC',
                ['ambassador_application_id' => $application->id, 'kind' => $kind],
            );

            if ($logId !== null) {
                AmbassadorApplication::query()->whereKey($applicationId)->update(['acceptance_email_log_id' => $logId]);
            } else {
                // reserved but never logged: the panel shows «لم تُرسل بعد» and this line says why
                Log::error('Ambassador acceptance email could not be queued', ['ambassador_application_id' => $applicationId, 'kind' => $kind]);
            }
        });
    }
}
