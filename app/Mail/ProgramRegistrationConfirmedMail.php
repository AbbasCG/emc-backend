<?php

namespace App\Mail;

/** Program journey: المشارك عند تفعيل تسجيله. All its wording and times are built by App\Services\ProgramMailBuilder. */
class ProgramRegistrationConfirmedMail extends ProgramMailBase
{
    protected function viewName(): string
    {
        return 'emails.program-registration-confirmed';
    }
}
