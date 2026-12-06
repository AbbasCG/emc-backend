<?php

namespace App\Support;

use App\Models\User;
use App\Services\AccountErasureService;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * «Is this account's e-mail good enough for the PROGRAM JOURNEY?» (share page action, join, the dashboard join card). The ONE place
 * that answers it.
 *
 * E-mail verification shipped on 2026-10-13; accounts created before it never received a verification mail and stay unverified. For
 * the program journey only, such a LEGACY account gets a grace: it passes when
 *   - it was created before the cutoff (config program_journey.email_verification_required_since, a Y-m-d day read as the start of
 *     that day in Europe/Amsterdam; empty or invalid = no grace, strict for everyone),
 *   - its e-mail has not changed since the cutoff (users.email_changed_at, kept by the User model): a new address is unproven,
 *   - it is active and not soft-deleted,
 *   - it is not anonymized (AccountErasureService: anonymized_at, an @deleted.invalid address),
 *   - it has an e-mail.
 * A verified account always passes. Nothing is written: `email_verified_at` stays NULL and every other screen keeps showing the
 * truth («غير موثق»).
 *
 * What the grace does NOT change: matching a guest registration to an account BY E-MAIL still needs a verified e-mail
 * (Registration::scopeForStudentVerified, ProgramAccess::effectiveUserIds, ProgramParticipantsService EFFECTIVE_USER_SQL); a legacy
 * account only uses the registrations that carry its own user_id.
 */
final class ProgramEmailCheck
{
    public static function passes(User $user): bool
    {
        if ($user->email_verified_at !== null) {
            return true;
        }

        return self::legacyGrace($user);
    }

    /**
     * True when the account passes only through the legacy grace (unverified, created before the cutoff).
     * Expects a FULLY loaded User (the authenticated one is): a partial select without email_changed_at cannot prove the address is
     * unchanged, so it gets no grace (fail closed).
     */
    public static function legacyGrace(User $user): bool
    {
        if ($user->email_verified_at !== null) {
            return false;
        }
        if (! array_key_exists('email_changed_at', $user->getAttributes())) {
            return false;
        }

        $cutoff = self::cutoff();
        $email  = trim((string) $user->email);

        return $cutoff !== null
            && $user->created_at !== null
            && CarbonImmutable::instance($user->created_at)->utc()->lessThan($cutoff)
            // the address it has today is the one it had before the launch (a new address is unproven: users.email_changed_at)
            && ($user->email_changed_at === null || CarbonImmutable::instance($user->email_changed_at)->utc()->lessThan($cutoff))
            && (bool) ($user->is_active ?? false)
            && ! $user->trashed()
            && $user->anonymized_at === null
            && $email !== ''
            && ! str_ends_with(strtolower($email), '@'.AccountErasureService::DELETED_DOMAIN);
    }

    /** The first instant (UTC) from which an account must verify its e-mail, or null (no grace). */
    public static function cutoff(): ?CarbonImmutable
    {
        $raw = trim((string) config('program_journey.email_verification_required_since', ''));
        if ($raw === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $raw, 'Europe/Amsterdam');
        } catch (Throwable) {
            return null;
        }

        // reject an impossible date that PHP would silently roll over (2026-02-31)
        return $day !== false && $day->format('Y-m-d') === $raw ? $day->startOfDay()->utc() : null;
    }
}
