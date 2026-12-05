<?php

namespace App\Mail;

/** Program journey: المدرّب عند اعتماد الجدول. All its wording and times are built by App\Services\ProgramMailBuilder. */
class ProgramScheduleConfirmedMail extends ProgramMailBase
{
    protected function viewName(): string
    {
        return 'emails.program-schedule-confirmed';
    }
}
