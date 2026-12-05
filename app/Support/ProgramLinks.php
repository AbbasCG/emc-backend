<?php

namespace App\Support;

use App\Models\Course;
use App\Models\ProgramOccurrence;

/**
 * The public links of the program journey, built in ONE place: the share page of a program and of one of its meetings.
 * They carry the course slug and the meeting code only; the external meeting link is never part of a URL built here.
 */
final class ProgramLinks
{
    public static function frontendUrl(): string
    {
        return rtrim((string) (config('program_journey.frontend_url') ?: config('app.frontend_url') ?: 'http://localhost'), '/');
    }

    public static function programUrl(Course $course): string
    {
        return self::frontendUrl().'/programs/'.rawurlencode((string) $course->slug);
    }

    public static function sessionUrl(Course $course, ProgramOccurrence $occurrence): string
    {
        return self::programUrl($course).'/sessions/'.rawurlencode((string) $occurrence->code);
    }
}
