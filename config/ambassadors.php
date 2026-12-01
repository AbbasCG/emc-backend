<?php

/*
|--------------------------------------------------------------------------
| Ambassadors: account invitations and email-verification sending
|--------------------------------------------------------------------------
*/

$env = static fn (string $key, mixed $default = null): mixed => env($key, $default);

return [
    /** How long an «إكمال الدعوة» link stays valid. It is also single use. */
    'invitation_ttl_hours' => (int) $env('AMBASSADOR_INVITATION_TTL_HOURS', 72),

    /** Minimum wait between two messages for the same invitation (a double click or a retry must not send twice). */
    'invitation_resend_seconds' => (int) $env('AMBASSADOR_INVITATION_RESEND_SECONDS', 60),

    /** An account that was sent a verification message in this many minutes is not sent another (single or bulk). */
    'verification_cooldown_minutes' => (int) $env('AMBASSADOR_VERIFICATION_COOLDOWN_MINUTES', 10),

    /** The most records one bulk «إرسال التوثيق» may name. */
    'verification_batch_max' => (int) $env('AMBASSADOR_VERIFICATION_BATCH_MAX', 200),

    /** How long a bulk request's result is remembered, so a replay of the SAME request sends nothing new. */
    'verification_batch_memory_minutes' => 30,
];
