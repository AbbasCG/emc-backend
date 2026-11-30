<?php

namespace App\Services;

use App\Models\AmbassadorApplication;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The ambassador record behind «ملف السفير». There is NO second table: the ambassador is the approved ambassador application, which
 * carries the account link (user_id), the number (ambassador_number, issued once) and the ambassador's own status
 * (ambassador_status: active | paused | former; NULL = never approved).
 *
 * The three statuses in play are kept apart on purpose: the application's workflow `status`, the ambassador's `ambassador_status`,
 * and the account's `users.is_active`. Pausing an ambassador never touches the account, its roles or its sign-in.
 *
 * Who may change the ambassador's own status: only a holder of `ambassadors.change_status` (and root). The application workflow can
 * make a person an ambassador (approval) and retire them (leaving «approved»), but it never lifts a pause or revives a former
 * ambassador: that decision stays with the permission.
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

    /** A record that no longer needs its account: soft-deleted, never an ambassador, or «لم يعد سفيرًا». */
    public static function isRetired(AmbassadorApplication $record): bool
    {
        return $record->trashed()
            || $record->ambassador_status === null
            || $record->ambassador_status === AmbassadorApplication::AMBASSADOR_FORMER;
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
     *   → approved                : the person becomes an ambassador when they were not one (number issued once, status active), and
     *                               an eligible account with the same email is linked. A paused or former ambassador is NOT touched:
     *                               reinstating them is the permission's decision, not a side effect of the workflow;
     *   approved → anything else  : an active or paused ambassador becomes «لم يعد سفيرًا» (former), recorded in the audit log.
     */
    public function syncWithApplicationStatus(AmbassadorApplication $application, string $from, string $to): void
    {
        if ($to === 'approved') {
            $before = $application->ambassador_status;
            $changes = [];

            if (! $application->ambassador_number) {
                $changes['ambassador_number'] = self::numberFor($application);
            }
            if ($before === null) {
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
     * May the server link this record to this account WITHOUT a person choosing the account? Only when the match is not just an
     * email somebody typed:
     *   - the applicant applied while signed in to that very account (created_by), or
     *   - the account's email was verified BEFORE the application was submitted (so an account registered or verified afterwards with
     *     somebody else's address cannot claim the record).
     * Anything else is linked by a person: `php artisan ambassadors:link-accounts --application= --user= --apply`.
     */
    public static function canAutoLink(User $user, AmbassadorApplication $application): bool
    {
        if ($application->created_by && (int) $application->created_by === (int) $user->id) {
            return true;
        }

        return $user->email_verified_at !== null
            && $application->created_at !== null
            && $user->email_verified_at->lte($application->created_at);
    }

    /**
     * Has the SERVER proven that whoever submitted this application is the owner of this account? Only when the application was
     * submitted while signed in to that very account (`created_by`, written from the authenticated request, never from the form).
     * An email that matches (even a verified one) proves only that somebody typed that address, so it never changes a role by itself.
     */
    public static function ownershipProven(AmbassadorApplication $application, User $user): bool
    {
        return $application->created_by !== null && (int) $application->created_by === (int) $user->id;
    }

    /**
     * Links the record to the account that has the SAME email, when that is safe: the record is not linked yet, the account exists,
     * is active, has a VERIFIED email that qualifies (canAutoLink), and does not hold another LIVE ambassador record. Never changes
     * the account's role. Returns the account, or null when nothing was linked.
     */
    public function linkByEmail(AmbassadorApplication $application, string $via = 'approval'): ?User
    {
        if ($application->user_id || ! $application->email) {
            return null;
        }

        // The account the applicant was SIGNED IN to when submitting comes first: the server saw that, whatever email they typed in the
        // form. Only then the account that merely has the same email.
        $user = $application->created_by
            ? User::query()->whereKey($application->created_by)->where('is_active', true)->whereNotNull('email_verified_at')->first()
            : null;

        $user ??= User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($application->email))])
            ->where('is_active', true)
            ->whereNotNull('email_verified_at')
            ->first();

        if (! $user || ! self::canAutoLink($user, $application)) {
            return null;
        }

        return $this->linkAccount($application, $user, $via) ? $user : null;
    }

    /**
     * Writes the link (and audits it with how it was made: «approval», «command» or «manual»). False when the account is taken by a
     * live record. A former ambassador who applies again MOVES their account to the new record; trashed records count too, because
     * they still occupy the unique slot.
     */
    public function linkAccount(AmbassadorApplication $application, User $user, string $via): bool
    {
        if (! $this->freeAccountOf($user, $application)) {
            return false;
        }

        try {
            $application->update(['user_id' => $user->id]);
        } catch (UniqueConstraintViolationException) {
            // Two approvals for the same email raced: the other one holds the account. The approval itself must not fail over a link.
            $application->user_id = null;

            return false;
        }

        AuditLogService::log(
            'ambassador.account_linked',
            'AmbassadorApplication',
            $application->id,
            $application->full_name,
            ['user_id' => null],
            ['user_id' => $user->id],
            ['via' => $via, 'ambassador_number' => $application->ambassador_number],
        );

        return true;
    }

    /**
     * Makes the account available for $for: true when it holds no other ambassador record, or only a RETIRED one (soft-deleted, never
     * approved, «لم يعد سفيرًا»), whose link is released. An ACTIVE or PAUSED record keeps its account.
     */
    public function freeAccountOf(User $user, AmbassadorApplication $for): bool
    {
        $holder = AmbassadorApplication::withTrashed()->where('user_id', $user->id)->where('id', '!=', $for->id)->first();
        if (! $holder) {
            return true;
        }

        if (! self::isRetired($holder)) {
            return false;
        }

        $holder->user_id = null;
        $holder->saveQuietly();

        return true;
    }

    /**
     * Changes the ambassador's own status and writes who, when, and the old and new value to the audit log.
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
