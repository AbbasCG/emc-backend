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

    /**
     * The public catalog page of a course (`/courses/{slug}`), on the SPA origin every catalog link already used (app.frontend_url).
     * The slug is percent-encoded: it may be Arabic (a readable program slug), and a raw one breaks a payment redirect or a mail link.
     *
     * @param  array<string, scalar>  $query
     */
    public static function coursePageUrl(Course $course, array $query = []): string
    {
        return self::coursePageUrlForSlug((string) $course->slug, $query);
    }

    /** @param  array<string, scalar>  $query */
    public static function coursePageUrlForSlug(string $slug, array $query = []): string
    {
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $url  = $base.'/courses'.($slug !== '' ? '/'.rawurlencode($slug) : '');

        return $query === [] ? $url : $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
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
     * Inside an HTTP request the answer is remembered per session id (misses too), so a list primes it once and every per-row check
     * after it (resources, ProgramAccess) reads the memo instead of the database. Any occurrence write forgets it (ProgramOccurrence
     * model events). Long-running console processes (queue workers, commands) never memoise.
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

        $memo = self::memo();
        if ($memo === null) {
            return self::queryCodes($column, $ids->all());
        }

        $known   = (array) ($memo->get(self::MEMO.$kind) ?? []);
        $missing = $ids->reject(fn (int $id) => array_key_exists($id, $known))->all();
        if ($missing !== []) {
            $found = self::queryCodes($column, $missing);
            foreach ($missing as $id) {
                $known[$id] = $found[$id] ?? null;
            }
            $memo->set(self::MEMO.$kind, $known);
        }

        $out = [];
        foreach ($ids as $id) {
            if (($known[$id] ?? null) !== null) {
                $out[$id] = (string) $known[$id];
            }
        }

        return $out;
    }

    /**
     * Whether these programs have a program-level meeting (no session row behind it): the single meeting of a one-session program,
     * joined from the program page. One query for the whole list, remembered per request like occurrenceCodes().
     *
     * @param  iterable<int|null>  $courseIds
     * @return array<int, bool>  course id => has one
     */
    public static function programLevelMeetings(iterable $courseIds): array
    {
        $ids = collect($courseIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $memo  = self::memo();
        $known = $memo !== null ? (array) ($memo->get(self::MEMO.'program') ?? []) : [];
        $missing = $ids->reject(fn (int $id) => array_key_exists($id, $known))->all();
        if ($missing !== []) {
            $with = ProgramOccurrence::query()->whereIn('course_id', $missing)->whereNull('course_session_id')->whereNull('lms_session_id')
                ->distinct()->pluck('course_id')->map(fn ($id) => (int) $id)->flip();
            foreach ($missing as $id) {
                $known[$id] = $with->has($id);
            }
            $memo?->set(self::MEMO.'program', $known);
        }

        return $ids->mapWithKeys(fn (int $id) => [$id => (bool) $known[$id]])->all();
    }

    /**
     * Whether these programs have ANY meeting in the journey (so their program page has something to join). One query per list.
     *
     * @param  iterable<int|null>  $courseIds
     * @return array<int, bool>  course id => has one
     */
    public static function programMeetings(iterable $courseIds): array
    {
        $ids = collect($courseIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $memo  = self::memo();
        $known = $memo !== null ? (array) ($memo->get(self::MEMO.'any') ?? []) : [];
        $missing = $ids->reject(fn (int $id) => array_key_exists($id, $known))->all();
        if ($missing !== []) {
            $with = ProgramOccurrence::query()->whereIn('course_id', $missing)->distinct()->pluck('course_id')->map(fn ($id) => (int) $id)->flip();
            foreach ($missing as $id) {
                $known[$id] = $with->has($id);
            }
            $memo?->set(self::MEMO.'any', $known);
        }

        return $ids->mapWithKeys(fn (int $id) => [$id => (bool) $known[$id]])->all();
    }

    /** Forget the per-request memo (an occurrence was written). */
    public static function forgetMemo(): void
    {
        $memo = self::memo();
        foreach (['course_session', 'lms_session', 'program', 'any'] as $kind) {
            $memo?->remove(self::MEMO.$kind);
        }
        // ProgramAccess's "is it a one-session program" answers read occurrence counts too (legacy program_type = 'workshop' shape)
        if (app()->bound('request')) {
            $bag = request()->attributes;
            foreach ($bag->keys() as $key) {
                if (str_starts_with((string) $key, 'program_access.one_session.')) {
                    $bag->remove($key);
                }
            }
        }
    }

    private const MEMO = 'program_links.codes.';

    /** @param  list<int>  $ids @return array<int, string> */
    private static function queryCodes(string $column, array $ids): array
    {
        return ProgramOccurrence::query()->whereIn($column, $ids)->pluck('code', $column)
            ->mapWithKeys(fn ($code, $id) => [(int) $id => (string) $code])->all();
    }

    /** The request's attribute bag, or null where a memo would outlive the data (queue workers, long-running commands). */
    private static function memo(): ?\Symfony\Component\HttpFoundation\ParameterBag
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        return app()->bound('request') ? request()->attributes : null;
    }
}
