<?php

/*
|--------------------------------------------------------------------------
| Program journey (workshops + courses)
|--------------------------------------------------------------------------
*/

return [

    /*
     | The «انضمام» button opens this many minutes BEFORE a meeting starts (and stays open until it ends). The server enforces it;
     | the button only mirrors it.
     */
    'join_opens_minutes_before' => (int) env('PROGRAM_JOIN_OPENS_MINUTES_BEFORE', 10),

    /*
     | E-mail verification shipped on this day (Y-m-d, the start of that day in Europe/Amsterdam). An account created BEFORE it that is
     | still unverified (it never got a verification mail) may use the program journey (share page, join, join card): see
     | App\Support\ProgramEmailCheck. Matching a guest registration by e-mail still needs a verified e-mail. Empty / invalid = no grace.
     */
    'email_verification_required_since' => (string) env('PROGRAM_EMAIL_VERIFICATION_REQUIRED_SINCE', '2026-10-13'),

    /*
     | The dashboard join card (GET /api/student/program-join-cards) lists a meeting whose «انضمام» opens within this many hours (and
     | until it ends).
     */
    'dashboard_join_horizon_hours' => (int) env('PROGRAM_DASHBOARD_JOIN_HORIZON_HOURS', 24),

    /*
     | PMD-1: the programs manager dashboard («يحتاج متابعة») flags a meeting without an effective join link when it starts within this
     | many hours (high when under 24 hours).
     */
    'dashboard_link_warning_hours' => (int) env('PROGRAM_DASHBOARD_LINK_WARNING_HOURS', 72),

    /*
     | PMD-1: «يحتاج متابعة» lists a course meeting whose attendance sheet is not approved only when it ended within this many days, so
     | old history (e.g. meetings backfilled by programs:backfill-occurrences) never floods the list.
     */
    'dashboard_sheet_lookback_days' => (int) env('PROGRAM_DASHBOARD_SHEET_LOOKBACK_DAYS', 30),

    /*
     | Round 8: a registration counts as «اقتراح اللوحة» (acquisition_source dashboard_suggestion) only when the SAME account clicked an
     | action of that workshop's suggestion card (recorded by the server, POST /api/student/workshop-suggestions/{course}/engage) at most
     | this many days before registering. 0 = never attributed. See App\Support\RegistrationSource::resolve().
     */
    'suggestion_attribution_days' => (int) env('PROGRAM_SUGGESTION_ATTRIBUTION_DAYS', 7),

    /*
     | The evaluation invitation goes out this many minutes AFTER the program's last meeting ends (and only once its attendance sheets
     | are approved).
     */
    'evaluation_delay_minutes' => (int) env('PROGRAM_EVALUATION_DELAY_MINUTES', 30),

    /*
     | Round 8: evaluation invitations are issued automatically ONLY when this is true. While false (the default), the scheduler skips
     | `programs:send-evaluations`, and a real run of the command refuses (exit 1, nothing written or sent) unless it is given `--force`
     | (a deliberate manual run after reviewing `--dry-run`). `--dry-run` always works. Mails of invitations ALREADY issued and queued
     | are not affected (the per-program control of round 6 still decides at send time).
     */
    'evaluations_auto_send' => filter_var(env('PROGRAM_EVALUATIONS_AUTO_SEND', false), FILTER_VALIDATE_BOOL),

    /*
     | Origin of the SPA that program mail and share links point at. Falls back to FRONTEND_URL (the value of config('app.frontend_url')), then APP_URL.
     */
    'frontend_url' => rtrim((string) (env('PROGRAM_JOURNEY_FRONTEND_URL') ?: env('FRONTEND_URL', env('APP_URL', 'http://localhost'))), '/'),

    /*
     | An evaluation link stays usable this many days after it was issued; after that the page says it expired.
     */
    'evaluation_expires_days' => (int) env('PROGRAM_EVALUATION_EXPIRES_DAYS', 30),

    /*
     | A schedule announcement (confirmation / update mail) is queued this many minutes after the change, and waits again while the
     | program is still being edited, so ten quick saves send ONE update. 0 = announce at once (the test default).
     */
    'announce_delay_minutes' => (int) env('PROGRAM_ANNOUNCE_DELAY_MINUTES', env('APP_ENV') === 'testing' ? 0 : 2),

    /*
     | `programs:reconcile-notifications` (every 10 minutes) re-sends ledger rows left `pending` / `failed` for longer than this.
     */
    'reconcile_after_minutes' => (int) env('PROGRAM_RECONCILE_AFTER_MINUTES', 10),

];
