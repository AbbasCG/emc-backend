<?php

namespace App\Support;

use App\Exceptions\ScheduleTimeException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Wall clock of the booking timezone (config app.booking_timezone, Europe/Amsterdam) <-> UTC instants.
 *
 * Staff type «20:00» meaning 20:00 in the Netherlands, in winter and in summer. Turning that into an instant is only well defined
 * when the wall-clock time exists exactly once:
 *   - nonexistent: the hour skipped when clocks go forward (2026-03-29 02:00..02:59 in Amsterdam);
 *   - ambiguous:   the hour repeated when clocks go back (2026-10-25 02:00..02:59 in Amsterdam).
 * Both throw ScheduleTimeException with an Arabic message instead of silently picking an instant (PHP / Carbon would quietly move a
 * nonexistent time forward and pick the first of an ambiguous pair).
 *
 * Detection uses the zone's own transition table (DateTimeZone::getTransitions) and, as a second guard, a round trip of the result.
 */
final class AmsterdamWallClock
{
    public static function zoneName(): string
    {
        return (string) config('app.booking_timezone', 'Europe/Amsterdam');
    }

    /**
     * The UTC instant of a wall-clock date + time in the booking timezone.
     *
     * @param  string|CarbonInterface  $date  'Y-m-d' (or any date string / Carbon: only its calendar date is used when $time is given;
     *                                         with $time = null the whole value is read as a wall-clock date-time)
     * @param  string|null  $time  'H:i' or 'H:i:s'
     *
     * @throws ScheduleTimeException  nonexistent or ambiguous at that moment
     */
    public static function toUtc(string|CarbonInterface $date, ?string $time = null): CarbonImmutable
    {
        if ($time === null) {
            $naive = $date instanceof CarbonInterface ? $date->format('Y-m-d H:i:s') : CarbonImmutable::parse($date)->format('Y-m-d H:i:s');
        } else {
            $ymd = $date instanceof CarbonInterface ? $date->format('Y-m-d') : CarbonImmutable::parse($date)->format('Y-m-d');
            $hm  = self::normaliseTime($time);
            $naive = "{$ymd} {$hm}";
        }

        $zone  = new DateTimeZone(self::zoneName());
        $utc   = new DateTimeZone('UTC');
        // the wall clock read as if it were UTC: comparable with `transition + offset`
        $wall  = (new DateTimeImmutable($naive, $utc))->getTimestamp();

        $transitions = $zone->getTransitions($wall - 2 * 86400, $wall + 2 * 86400);
        array_shift($transitions);   // element 0 is the state at the window start, not a transition
        foreach ($transitions as $i => $t) {
            // the offset before this transition = the offset of the element before it (the window-start state for the first one)
            $before = $i === 0 ? self::offsetAt($zone, $t['ts'] - 1) : $transitions[$i - 1]['offset'];
            $after  = (int) $t['offset'];
            if ($after > $before && $wall >= $t['ts'] + $before && $wall < $t['ts'] + $after) {
                throw ScheduleTimeException::nonexistent();
            }
            if ($after < $before && $wall >= $t['ts'] + $after && $wall < $t['ts'] + $before) {
                throw ScheduleTimeException::ambiguous();
            }
        }

        $local = new DateTimeImmutable($naive, $zone);
        // second guard: a time that does not round-trip was moved by the zone rules, so it did not exist
        if ($local->format('Y-m-d H:i:s') !== (new DateTimeImmutable($naive, $utc))->format('Y-m-d H:i:s')) {
            throw ScheduleTimeException::nonexistent();
        }

        return CarbonImmutable::createFromTimestamp($local->getTimestamp(), 'UTC');
    }

    /** Null when the wall-clock time is fine, otherwise the Arabic reason (the exception message). */
    public static function problem(string|CarbonInterface $date, ?string $time = null): ?string
    {
        try {
            self::toUtc($date, $time);

            return null;
        } catch (ScheduleTimeException $e) {
            return $e->getMessage();
        }
    }

    /** A UTC instant (or any Carbon / date string read as UTC) shown on the booking-timezone wall clock. */
    public static function toLocal(CarbonInterface|string $instant): CarbonImmutable
    {
        $c = $instant instanceof CarbonInterface ? CarbonImmutable::instance($instant) : CarbonImmutable::parse($instant, 'UTC');

        return $c->setTimezone(self::zoneName());
    }

    /**
     * A value typed into a date-time field («2026-07-24T20:00», «2026-07-24 20:00:00») or sent as a full instant («…Z», «…+02:00»).
     * With an explicit offset it IS an instant and is only normalised to UTC; without one it is wall-clock time of the booking zone
     * and goes through toUtc() (so nonexistent / ambiguous times are refused).
     *
     * @throws ScheduleTimeException
     */
    public static function parseInput(string $value): CarbonImmutable
    {
        $value = trim($value);
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $value) === 1 && preg_match('/\d{2}:\d{2}/', $value) === 1) {
            return CarbonImmutable::parse($value)->utc();
        }

        return self::toUtc(CarbonImmutable::parse($value, 'UTC'));
    }

    private static function normaliseTime(string $time): string
    {
        $time = trim($time);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $time, $m) !== 1) {
            return CarbonImmutable::parse($time)->format('H:i:s');
        }

        return sprintf('%02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
    }

    private static function offsetAt(DateTimeZone $zone, int $ts): int
    {
        return $zone->getOffset((new DateTimeImmutable('@'.$ts))->setTimezone($zone));
    }
}
