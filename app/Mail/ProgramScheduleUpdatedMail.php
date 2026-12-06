<?php

namespace App\Mail;

/** Program journey: المدرّب والمسجّلين عند تغيّر موعد معتمد. All its wording and times are built by App\Services\ProgramMailBuilder. */
class ProgramScheduleUpdatedMail extends ProgramMailBase
{
    protected function viewName(): string
    {
        return 'emails.program-schedule-updated';
    }
}
