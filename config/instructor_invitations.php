<?php

/*
|--------------------------------------------------------------------------
| Instructors: «دعوة مدرب جديد» from inside course creation
|--------------------------------------------------------------------------
*/

$env = static fn (string $key, mixed $default = null): mixed => env($key, $default);

return [
    /** How long an invitation link stays valid. It is also single use. */
    'ttl_hours' => (int) $env('INSTRUCTOR_INVITATION_TTL_HOURS', 72),

    /** Minimum wait between two messages for the same invitation (a double click or a retry must not send twice). */
    'resend_seconds' => (int) $env('INSTRUCTOR_INVITATION_RESEND_SECONDS', 60),

    /** The most messages one address may be sent in an hour, whichever course or invitation they belong to. */
    'max_per_email_per_hour' => (int) $env('INSTRUCTOR_INVITATION_MAX_PER_EMAIL_PER_HOUR', 4),
];
