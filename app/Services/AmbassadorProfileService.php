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
    /** `submitter_proof` value: `created_by` was written from a real first-party sign-in (see the migration that adds the column). */
    public const PROOF_FIRST_PARTY = 'first_party_session';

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

    /** The ambassador record linked to an account, whatever its state, or null. Looked up ONLY through the account itself. */
    public static function recordFor(User $user): ?AmbassadorApplication
    {
        return AmbassadorApplication::query()
            ->where('user_id', $user->id)
            ->whereNotNull('ambassador_status')
            ->first();
    }

    /**
     * The ambassador record an account may SEE and use («ملف السفير», the sidebar entry): linked to it AND either activated, or the
     * server proved the account's owner submitted the application. A link that rests on a matching email alone (or on a `created_by` of
     * unknown origin) opens nothing: it is not enough to show an applicant's data to whoever owns that address.
     */
    public static function visibleRecordFor(User $user): ?AmbassadorApplication
    {
        $record = self::recordFor($user);

        return $record && ($record->account_activated_at !== null || self::ownershipProven($record, $user)) ? $record : null;
    }

    /**
     * Keeps the ambassador record in step with the APPLICATION's status. Call it inside the transaction that changed the status.
     *   → approved                : the person becomes an ambassador when they were not one (number issued once, status active), and
     *                               the account the applicant was signed in to (proven) is linked: never one that only shares an email. A paused or former ambassador is NOT touched:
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

            $this->linkSubmitter($application);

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
     * Has the SERVER proven that whoever submitted this application is the owner of this account? Only when the application was
     * submitted while signed in to that very account AND `created_by` was written from a real first-party sign-in (`submitter_proof`).
     * An email that matches (even a verified one) proves only that somebody typed that address; a `created_by` recorded before the
     * marker existed (or from impersonation) cannot be trusted. None of those links an account or changes a role by itself.
     */
    public static function ownershipProven(AmbassadorApplication $application, User $user): bool
    {
        return $application->created_by !== null
            && (int) $application->created_by === (int) $user->id
            && $application->submitter_proof === self::PROOF_FIRST_PARTY;
    }

    /** The CLI's rule for linking in bulk: the same proof, plus an account that can actually sign in. */
    public static function canAutoLink(User $user, AmbassadorApplication $application): bool
    {
        return $user->is_active && $user->email_verified_at !== null && self::ownershipProven($application, $user);
    }

    /**
     * Links the record to the account its applicant was SIGNED IN to when submitting (proven by the server), and ONLY then. A matching
     * email, even a verified one, links nothing: the record stays «بانتظار ربط الحساب» until an authorised admin verifies ownership and
     * links it by hand (AmbassadorActivationService::link). Never changes the account's role. Returns the account, or null.
     */
    public function linkSubmitter(AmbassadorApplication $application, string $via = 'approval'): ?User
    {
        if ($application->user_id || ! $application->created_by) {
            return null;
        }

        $user = User::query()->whereKey($application->created_by)->first();
        if (! $user || ! self::canAutoLink($user, $application)) {
            return null;
        }

        return $this->linkAccount($application, $user, $via, ['ownership' => 'application_signed_in']) ? $user : null;
    }

    /**
     * Writes the link (and audits it with how it was made: «approval», «command» or «manual»). False when the account is taken by a
     * live record. A former ambassador who applies again MOVES their account to the new record; trashed records count too, because
     * they still occupy the unique slot.
     */
    public function linkAccount(AmbassadorApplication $application, User $user, string $via, array $meta = []): bool
    {
        if (! $this->freeAccountOf($user, $application)) {
            return false;
        }

        try {
            // a new link starts un-activated: an activation recorded for a previous account must not carry over
            $application->update(['user_id' => $user->id, 'account_activated_at' => null, 'account_activated_by' => null, 'activation_role_before' => null]);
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
            ['via' => $via, 'ambassador_number' => $application->ambassador_number] + $meta,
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
        // the activation belonged to THAT account: it never travels with the record to whoever is linked next
        $holder->account_activated_at = null;
        $holder->account_activated_by = null;
        $holder->activation_role_before = null;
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
