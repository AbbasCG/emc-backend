<?php

namespace App\Support;

/**
 * Where a registration came from (`registrations.acquisition_source`). The client sends `source`; only these values are kept, anything
 * else (or nothing) is stored as NULL = unknown. Set once when the registration is created and never overwritten (Registration::booted).
 *
 *   dashboard_suggestion  «ورش يمكنك الانضمام إليها» on the student dashboard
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
}
