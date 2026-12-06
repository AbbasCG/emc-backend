<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a registration came from (`registrations.acquisition_source`). The client sends `source`; only these values are kept, anything
 * else (or nothing) is stored as NULL = unknown. Set once when the registration is created and never overwritten (Registration::booted).
 *
 *   dashboard_suggestion  «ورش يمكنك الانضمام إليها» on the student dashboard. Round 8: SERVER-ATTESTED, never taken from the client
 *                         alone (resolve()): written only when the same account clicked an action of that workshop's suggestion card
 *                         (program_suggestion_views.engaged_at) within program_journey.suggestion_attribution_days.
 *   whatsapp              the share page opened from a WhatsApp share (`?src=wa` or `utm_source=whatsapp`, mapped by the share page)
 *   share_link            the share page opened from any other link
 *   other                 a known client that is none of the above
 */
final class RegistrationSource
{
    public const DASHBOARD_SUGGESTION = 'dashboard_suggestion';
    public const WHATSAPP             = 'whatsapp';
    public const SHARE_LINK           = 'share_link';
    public const OTHER                = 'other';

    public const ALLOWED = [self::DASHBOARD_SUGGESTION, self::WHATSAPP, self::SHARE_LINK, self::OTHER];

    /**
     * @param  bool  $authenticated  whether the request comes from a signed-in account: `dashboard_suggestion` exists only on the
     *                               signed-in dashboard, so a guest sending it is stored as unknown (NULL)
     */
    public static function normalize(mixed $value, bool $authenticated = true): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        if ($value === self::DASHBOARD_SUGGESTION && ! $authenticated) {
            return null;
        }

        return in_array($value, self::ALLOWED, true) ? $value : null;
    }

    /**
     * Round 8: THE source written on a registration created (or a reused cancelled / soft-deleted row that has none yet) by any path that
     * accepts `source` (RegistrationController::store — the dashboard and the share page —, CheckoutController::checkout).
     *
     *   whatsapp claimed                          → whatsapp: an explicit tag (?src=wa / utm_source=whatsapp) always wins
     *   any other claim (dashboard_suggestion, share_link, other, nothing, garbage) + engagement → dashboard_suggestion: a recorded
     *                                               click beats the weak untagged claims (a signed-in user's plain visit to the share
     *                                               page claims share_link; a lost tab claims nothing)
     *   without engagement: dashboard_suggestion  → NULL (the claim alone is never trusted); share_link / other → kept; nothing → NULL
     *
     * "engagement" = a recorded click by THIS account on THIS workshop's suggestion card (hasEngagement()). A guest has no account, so
     * it never gets dashboard_suggestion. The engagement row is read, never consumed: a pay → pending → paid flow, or a return within
     * the window, stays attributed.
     */
    public static function resolve(mixed $claimed, ?int $userId, int $courseId, ?CarbonInterface $now = null): ?string
    {
        $source = self::normalize($claimed, $userId !== null);

        if ($source === self::WHATSAPP) {
            return $source;
        }

        if ($userId !== null && self::hasEngagement($userId, $courseId, $now)) {
            return self::DASHBOARD_SUGGESTION;
        }

        return $source === self::DASHBOARD_SUGGESTION ? null : $source;
    }

    /** Per process: whether the round-8 column exists (code deployed before `migrate` must not fail a registration). */
    private static ?bool $engagementColumn = null;

    /** Days a suggestion click keeps attributing a registration (config program_journey.suggestion_attribution_days, ≥ 0; 0 = never). */
    public static function attributionDays(): int
    {
        return max(0, (int) config('program_journey.suggestion_attribution_days', 7));
    }

    /**
     * Whether this account clicked an action of this workshop's suggestion card within the attribution window (the last N days). No
     * upper bound: a click stamped slightly "in the future" by another server's clock still counts. Before the round-8 migration has
     * run (no engaged_at column) the answer is false, never an error.
     */
    public static function hasEngagement(int $userId, int $courseId, ?CarbonInterface $now = null): bool
    {
        $days = self::attributionDays();
        if ($days === 0) {
            return false;
        }

        try {
            self::$engagementColumn ??= Schema::hasColumn('program_suggestion_views', 'engaged_at');
            if (! self::$engagementColumn) {
                return false;
            }
            $now = CarbonImmutable::instance($now ?? CarbonImmutable::now())->utc();

            return DB::table('program_suggestion_views')
                ->where('course_id', $courseId)->where('user_id', $userId)
                ->where('engaged_at', '>=', $now->subDays($days)->format('Y-m-d H:i:s'))
                ->exists();
        } catch (QueryException $e) {
            report($e);

            return false;
        }
    }

    /** Forget the cached column check (tests, or a process that ran the migration itself). */
    public static function flushSchemaCache(): void
    {
        self::$engagementColumn = null;
    }
}
