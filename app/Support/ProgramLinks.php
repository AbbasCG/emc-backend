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
        return self::sessionUrlByCode($course, (string) $occurrence->code);
    }

    public static function sessionUrlByCode(Course $course, string $code): string
    {
        return self::programUrl($course).'/sessions/'.rawurlencode($code);
    }

    /**
     * The EMC page a participant joins a meeting from: the meeting's own page when it has an occurrence code, else the program page.
     * It never carries the external meeting link.
     */
    public static function joinPageUrl(Course $course, ?string $occurrenceCode = null): string
    {
        return $occurrenceCode !== null && $occurrenceCode !== '' ? self::sessionUrlByCode($course, $occurrenceCode) : self::programUrl($course);
    }

    /**
     * The occurrence codes of legacy session rows in ONE query (so a list does not ask per row).
     *
     * @param  'course_session'|'lms_session'  $kind
     * @param  iterable<int|null>  $sessionIds
     * @return array<int, string>  session id => occurrence code
     */
    public static function occurrenceCodes(string $kind, iterable $sessionIds): array
    {
        $column = $kind === 'lms_session' ? 'lms_session_id' : 'course_session_id';
        $ids    = collect($sessionIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return ProgramOccurrence::query()->whereIn($column, $ids->all())->pluck('code', $column)
            ->mapWithKeys(fn ($code, $id) => [(int) $id => (string) $code])->all();
    }
}
