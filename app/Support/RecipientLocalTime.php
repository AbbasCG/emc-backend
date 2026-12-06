<?php

namespace App\Support;

use App\Models\ProgramOccurrence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * A program meeting as ONE recipient sees it: in their own timezone when they chose one (users.timezone), otherwise in the Netherlands
 * time the program is scheduled in, and then the label says so («بتوقيت هولندا»), so nobody reads Amsterdam times as their own.
 *
 * Latin digits, 24-hour time, Gregorian dates, Arabic day and month names. The Netherlands wall clock is always returned beside it
 * (`nl`), because the meeting is defined there and a recipient whose date differs («start_date_differs_from_nl») must be told.
 *
 *   ['timezone', 'timezone_label', 'is_fallback', 'start', 'end', 'day_name_ar', 'date_label', 'start_label', 'end_label',
 *    'ends_next_day', 'start_date_differs_from_nl', 'nl' => [same fields in the booking timezone]]
 */
final class RecipientLocalTime
{
    private const DAY_NAMES = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    private const MONTH_NAMES = [1 => 'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];

    /** Arabic names of the zones people actually have; anything else shows its IANA id. */
    private const ZONE_LABELS = [
        'Europe/Amsterdam'    => 'توقيت هولندا',
        'Asia/Riyadh'         => 'توقيت الرياض',
        'Asia/Dubai'          => 'توقيت دبي',
        'Asia/Kuwait'         => 'توقيت الكويت',
        'Asia/Qatar'          => 'توقيت الدوحة',
        'Asia/Bahrain'        => 'توقيت البحرين',
        'Asia/Muscat'         => 'توقيت مسقط',
        'Asia/Aden'           => 'توقيت عدن',
        'Asia/Baghdad'        => 'توقيت بغداد',
        'Asia/Amman'          => 'توقيت عمّان',
        'Asia/Beirut'         => 'توقيت بيروت',
        'Asia/Damascus'       => 'توقيت دمشق',
        'Asia/Jerusalem'      => 'توقيت القدس',
        'Asia/Gaza'           => 'توقيت غزة',
        'Africa/Cairo'        => 'توقيت القاهرة',
        'Africa/Khartoum'     => 'توقيت الخرطوم',
        'Africa/Tripoli'      => 'توقيت طرابلس',
        'Africa/Tunis'        => 'توقيت تونس',
        'Africa/Algiers'      => 'توقيت الجزائر',
        'Africa/Casablanca'   => 'توقيت الدار البيضاء',
        'Europe/London'       => 'توقيت لندن',
        'Europe/Paris'        => 'توقيت باريس',
        'Europe/Berlin'       => 'توقيت برلين',
        'Europe/Istanbul'     => 'توقيت إسطنبول',
        'America/New_York'    => 'توقيت نيويورك',
        'America/Los_Angeles' => 'توقيت لوس أنجلوس',
        'Asia/Karachi'        => 'توقيت كراتشي',
        'Asia/Kolkata'        => 'توقيت الهند',
        'Asia/Kuala_Lumpur'   => 'توقيت كوالالمبور',
        'Asia/Jakarta'        => 'توقيت جاكرتا',
        'Pacific/Auckland'    => 'توقيت أوكلاند',
        'UTC'                 => 'التوقيت العالمي (UTC)',
    ];

    /** The label shown instead of a zone name when the recipient has no timezone and the Netherlands time is used. */
    public const FALLBACK_LABEL = 'بتوقيت هولندا';

    /** @return array<string, mixed> */
    public static function for(ProgramOccurrence $occurrence, ?User $user): array
    {
        $zone      = self::validZone($user?->timezone);
        $isFallback = $zone === null;
        $zone      ??= AmsterdamWallClock::zoneName();

        $nl = self::describe($occurrence, AmsterdamWallClock::zoneName(), self::label(AmsterdamWallClock::zoneName()), false);

        $mine = $zone === AmsterdamWallClock::zoneName()
            ? $nl
            : self::describe($occurrence, $zone, self::label($zone), false);

        if ($isFallback) {
            $mine['timezone_label'] = self::FALLBACK_LABEL;
        }
        $mine['is_fallback']                = $isFallback;
        $mine['start_date_differs_from_nl'] = $mine['start']->format('Y-m-d') !== $nl['start']->format('Y-m-d');
        $mine['nl']                         = $nl;

        return $mine;
    }

    /** The Arabic label of an IANA zone: the known name, else the id itself. */
    public static function label(string $zone): string
    {
        return self::ZONE_LABELS[$zone] ?? $zone;
    }

    /** @var array<string, string>|null  lower-cased IANA id => canonical id (built once per process) */
    private static ?array $zoneIndex = null;

    /** A real IANA identifier, or null (empty, unknown, garbage). Case-insensitive; the answer is the canonical spelling. */
    public static function validZone(?string $zone): ?string
    {
        $zone = trim((string) $zone);
        if ($zone === '') {
            return null;
        }
        self::$zoneIndex ??= array_combine(array_map('strtolower', DateTimeZone::listIdentifiers()), DateTimeZone::listIdentifiers());

        return self::$zoneIndex[strtolower($zone)] ?? null;
    }

    /** «الأحد 29 مارس 2026» without the day name: «29 مارس 2026». Latin digits. */
    public static function dateLabel(CarbonInterface $local): string
    {
        return $local->format('j').' '.self::MONTH_NAMES[(int) $local->format('n')].' '.$local->format('Y');
    }

    public static function dayName(CarbonInterface $local): string
    {
        return self::DAY_NAMES[(int) $local->format('w')];
    }

    /** @return array<string, mixed> */
    private static function describe(ProgramOccurrence $occurrence, string $zone, string $label, bool $isFallback): array
    {
        $start = CarbonImmutable::instance($occurrence->starts_at)->setTimezone($zone);
        $end   = CarbonImmutable::instance($occurrence->ends_at)->setTimezone($zone);

        return [
            'timezone'                   => $zone,
            'timezone_label'             => $label,
            'is_fallback'                => $isFallback,
            'start'                      => $start,
            'end'                        => $end,
            'day_name_ar'                => self::dayName($start),
            'date_label'                 => self::dateLabel($start),
            'start_label'                => $start->format('H:i'),
            'end_label'                  => $end->format('H:i'),
            'ends_next_day'              => $end->format('Y-m-d') !== $start->format('Y-m-d'),
            'start_date_differs_from_nl' => false,
        ];
    }
}
