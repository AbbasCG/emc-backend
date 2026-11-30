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
 *     active, verified-email learner account); otherwise the approval stands and the state is «pending link» / «pending activation».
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

    // ── What the screen shows ────────────────────────────────────────────────

    /** pending_link | pending_activation | activated, or null for a record that is not an ambassador. */
    public static function stateOf(AmbassadorApplication $a): ?string
    {
        if ($a->ambassador_status === null) {
            return null;
        }
        if ($a->account_activated_at !== null) {
            return self::STATE_ACTIVATED;
        }

        return $a->user_id ? self::STATE_PENDING_ACTIVATION : self::STATE_PENDING_LINK;
    }

    /**
     * Everything the details screen needs to decide what to offer, in one array (never the applicant's own data).
     *
     * @return array<string, mixed>
     */
    public function describe(AmbassadorApplication $a, ?User $viewer): array
    {
        $user = $a->user_id ? User::withTrashed()->find($a->user_id) : null;
        $blockers = [];
        if ($a->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
            $blockers[] = 'status_not_active';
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

        return [
            'state' => self::stateOf($a),
            'account' => $user ? [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role,
                'email_verified' => $user->email_verified_at !== null, 'is_active' => (bool) $user->is_active && ! $user->trashed(),
            ] : null,
            'blockers' => $blockers,
            'requires_role_confirmation' => $needsConfirmation,
            'activated_at' => $a->account_activated_at?->toIso8601String(),
            'activated_by' => $a->account_activated_by ? User::query()->whereKey($a->account_activated_by)->value('name') : null,
            'role_before' => $a->activation_role_before,
            'email' => $this->emailState($a),
            'can_activate' => $viewer !== null && self::canActivate($viewer) && $blockers === [] && $a->account_activated_at === null,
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
        if ($user && $user->is_active && $user->email_verified_at !== null && in_array($user->role, self::SAFE_ROLES, true) && $user->id !== $actor->id) {
            // approving is the authority to turn a verified LEARNER account (student / ambassador) into an ambassador; replacing any other
            // role is never done here: it needs the manual action, its explicit confirmation and `ambassadors.activate_account`
            $this->switchOn($a, $user, $actor, 'approval');
            $this->queueAcceptanceEmail($a, AmbassadorStatusChangedMail::VARIANT_ACTIVATED);

            return self::STATE_ACTIVATED;
        }

        $this->queueAcceptanceEmail($a, $user ? AmbassadorStatusChangedMail::VARIANT_PENDING_ACTIVATION : AmbassadorStatusChangedMail::VARIANT_PENDING_LINK);

        return $user ? self::STATE_PENDING_ACTIVATION : self::STATE_PENDING_LINK;
    }

    // ── The manual action ────────────────────────────────────────────────────

    /**
     * «تفعيل حساب السفير». Refusals are AmbassadorActivationException (a machine reason + an Arabic message). A second call for an
     * already-activated account returns the same result and changes nothing.
     *
     * @return array{state: string, role_before: ?string, already: bool}
     */
    public function activate(AmbassadorApplication $a, User $actor, bool $confirmRoleReplace, ?string $expectedRole = null): array
    {
        return DB::transaction(function () use ($a, $actor, $confirmRoleReplace, $expectedRole) {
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
            $this->switchOn($locked, $user, $actor, 'manual');
            $this->queueAcceptanceEmail($locked, AmbassadorStatusChangedMail::VARIANT_ACTIVATED);

            return ['state' => self::STATE_ACTIVATED, 'role_before' => $before, 'already' => false];
        });
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /** The role change, the activation columns and the audit trail: all inside the caller's transaction. */
    private function switchOn(AmbassadorApplication $a, User $user, User $actor, string $via): void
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
            ['via' => $via, 'ambassador_number' => $a->ambassador_number],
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
