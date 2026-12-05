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
     | The evaluation invitation goes out this many minutes AFTER the program's last meeting ends (and only once its attendance sheets
     | are approved).
     */
    'evaluation_delay_minutes' => (int) env('PROGRAM_EVALUATION_DELAY_MINUTES', 30),

    /*
     | Origin of the SPA that program mail and share links point at. Falls back to FRONTEND_URL (the value of config('app.frontend_url')), then APP_URL.
     */
    'frontend_url' => rtrim((string) (env('PROGRAM_JOURNEY_FRONTEND_URL') ?: env('FRONTEND_URL', env('APP_URL', 'http://localhost'))), '/'),

    /*
     | An evaluation link stays usable this many days after it was issued; after that the page says it expired.
     */
    'evaluation_expires_days' => (int) env('PROGRAM_EVALUATION_EXPIRES_DAYS', 30),

];
