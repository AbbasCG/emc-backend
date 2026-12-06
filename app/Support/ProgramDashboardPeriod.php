<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The period of the programs manager's dashboard (PMD-1 §1), in ONE place: `from` / `to` (Y-m-d) are LOCAL days in the viewer's
 * timezone `tz` (an IANA id, validated with `timezone:all_with_bc`, so the legacy ids some browsers still report, e.g.
 * Asia/Calcutta or Europe/Kiev, are accepted), turned into UTC instants that the queries compare with the stored UTC
 * meeting times. Without `tz` the days are Netherlands days (Europe/Amsterdam), exactly the behaviour the overviews had before.
 *
 * start = from 00:00:00 in tz → UTC; end = to 23:59:59 in tz → UTC (DST-correct: the day is built in tz, then converted).
 */
final class ProgramDashboardPeriod
{
    public const DEFAULT_TIMEZONE = 'Europe/Amsterdam';

    /**
     * The validation rule of the optional `tz` query parameter (invalid → 422). `all_with_bc`: every current IANA id plus the
     * backward-compatible aliases browsers can still send (Asia/Calcutta, Europe/Kiev, Asia/Saigon, Asia/Rangoon ...).
     */
    public const TZ_RULE = 'nullable|timezone:all_with_bc';

    /** The validation rules of `from` / `to`: a Y-m-d day inside a sane window (outside → 422). */
    public const FROM_RULE = 'nullable|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2100-12-31';

    public const TO_RULE = 'nullable|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2100-12-31|after_or_equal:from';

    public static function zone(?string $tz): string
    {
        return $tz !== null && $tz !== '' ? $tz : self::DEFAULT_TIMEZONE;
    }

    /** The first instant of the local day `from` in tz, in UTC (null without a `from`). */
    public static function start(?string $from, ?string $tz): ?CarbonImmutable
    {
        return $from !== null && $from !== '' ? CarbonImmutable::createFromFormat('Y-m-d', $from, self::zone($tz))->startOfDay()->utc() : null;
    }

    /** The last instant of the local day `to` in tz, in UTC (null without a `to`). */
    public static function end(?string $to, ?string $tz): ?CarbonImmutable
    {
        return $to !== null && $to !== '' ? CarbonImmutable::createFromFormat('Y-m-d', $to, self::zone($tz))->endOfDay()->utc() : null;
    }
}
