<?php

namespace App\Services;

use App\Models\AmbassadorApplication;
use App\Models\User;
use App\Support\Permissions;

/**
 * The ambassador record behind «ملف السفير». There is NO second table: the ambassador is the approved ambassador application, which
 * carries the account link (user_id), the number (ambassador_number, issued once) and the ambassador's own status
 * (ambassador_status: active | paused | former; NULL = never approved).
 *
 * The three statuses in play are kept apart on purpose: the application's workflow `status`, the ambassador's `ambassador_status`,
 * and the account's `users.is_active`. Pausing an ambassador never touches the account, its roles or its sign-in.
 */
final class AmbassadorProfileService
{
    /**
     * The number an applicant already received on applying (AMB-YYYY-NNNNNN). Derived from the id, so it is unique and stable;
     * issued into `ambassador_number` once and never recomputed from then on.
     */
    public static function numberFor(AmbassadorApplication $application): string
    {
        $year = $application->created_at?->format('Y') ?? date('Y');

        return 'AMB-'.$year.'-'.str_pad((string) $application->id, 6, '0', STR_PAD_LEFT);
    }

    /** Who may see and change the ambassador's own status: root, or an account holding `ambassadors.change_status`. */
    public static function canChangeStatus(?User $user): bool
    {
        return $user !== null
            && ($user->isSuperAdmin() || $user->isTechAdmin() || $user->hasPermission(Permissions::AMBASSADORS_CHANGE_STATUS));
    }

    /** The ambassador record of an account, or null. Looked up ONLY through the account itself — never through a client-sent id. */
    public static function recordFor(User $user): ?AmbassadorApplication
    {
        return AmbassadorApplication::query()
            ->where('user_id', $user->id)
            ->whereNotNull('ambassador_status')
            ->first();
    }

    /**
     * Keeps the ambassador record in step with the APPLICATION's status. Call it inside the transaction that changed the status.
     *   → approved                         : the person becomes an ambassador (number issued once, status active unless already
     *                                        active / paused), and a verified account with the same email is linked;
     *   approved → anything else           : an active or paused ambassador becomes «لم يعد سفيرًا» (former), recorded in the audit log.
     */
    public function syncWithApplicationStatus(AmbassadorApplication $application, string $from, string $to): void
    {
        if ($to === 'approved') {
            $before = $application->ambassador_status;
            $changes = [];

            if (! $application->ambassador_number) {
                $changes['ambassador_number'] = self::numberFor($application);
            }
            if ($before === null || $before === AmbassadorApplication::AMBASSADOR_FORMER) {
                $changes['ambassador_status'] = AmbassadorApplication::AMBASSADOR_ACTIVE;
            }
            if ($changes !== []) {
                $application->update($changes);
            }
            if (isset($changes['ambassador_status'])) {
                $this->audit($application, $before, $changes['ambassador_status'], 'تفعيل تلقائي عند اعتماد الطلب');
            }

            $this->linkByEmail($application);

            return;
        }

        if ($from === 'approved'
            && in_array($application->ambassador_status, [AmbassadorApplication::AMBASSADOR_ACTIVE, AmbassadorApplication::AMBASSADOR_PAUSED], true)) {
            $before = $application->ambassador_status;
            $application->update(['ambassador_status' => AmbassadorApplication::AMBASSADOR_FORMER]);
            $this->audit($application, $before, AmbassadorApplication::AMBASSADOR_FORMER, 'خرج الطلب من حالة «معتمد»');
        }
    }

    /**
     * Links the record to the account that has the SAME email, when that is safe: the record is not linked yet, the account exists,
     * is active, has a VERIFIED email, and is not already the ambassador of another record. Never changes the account's role.
     */
    public function linkByEmail(AmbassadorApplication $application): ?User
    {
        if ($application->user_id || ! $application->email) {
            return null;
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($application->email))])
            ->where('is_active', true)
            ->whereNotNull('email_verified_at')
            ->first();

        if (! $user || AmbassadorApplication::query()->where('user_id', $user->id)->exists()) {
            return null;
        }

        $application->update(['user_id' => $user->id]);

        return $user;
    }

    /**
     * Changes the ambassador's own status on behalf of $actor and writes who, when, and the old and new value to the audit log.
     * Authorization (the `ambassadors.change_status` permission) is the caller's job; the record must already be an ambassador.
     */
    public function changeStatus(AmbassadorApplication $application, string $to, ?string $reason = null): void
    {
        $from = $application->ambassador_status;
        if ($from === $to) {
            return;
        }

        $application->update(['ambassador_status' => $to]);
        $this->audit($application, $from, $to, $reason);
    }

    private function audit(AmbassadorApplication $application, ?string $from, string $to, ?string $reason): void
    {
        AuditLogService::log(
            'ambassador.status_changed',
            'AmbassadorApplication',
            $application->id,
            $application->full_name,
            ['ambassador_status' => $from],
            ['ambassador_status' => $to, 'reason' => $reason],
            ['ambassador_number' => $application->ambassador_number],
        );
    }
}
