<?php

namespace Tests\Unit;

use App\Exceptions\ScheduleTimeException;
use App\Support\AmsterdamWallClock;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class AmsterdamWallClockTest extends TestCase
{
    public function test_winter_time_is_one_hour_ahead_of_utc(): void
    {
        $utc = AmsterdamWallClock::toUtc('2026-01-15', '20:00');

        $this->assertSame('2026-01-15 19:00:00', $utc->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $utc->getTimezone()->getName());
    }

    public function test_summer_time_is_two_hours_ahead_of_utc(): void
    {
        $utc = AmsterdamWallClock::toUtc('2026-07-24', '20:00');

        $this->assertSame('2026-07-24 18:00:00', $utc->format('Y-m-d H:i:s'));
    }

    public function test_the_same_wall_clock_gives_different_offsets_on_different_dates(): void
    {
        $winter = AmsterdamWallClock::toUtc('2026-02-10', '09:30');
        $summer = AmsterdamWallClock::toUtc('2026-08-10', '09:30');

        $this->assertSame('08:30', $winter->format('H:i'));
        $this->assertSame('07:30', $summer->format('H:i'));
    }

    public function test_a_time_that_is_skipped_when_clocks_go_forward_is_refused(): void
    {
        try {
            AmsterdamWallClock::toUtc('2026-03-29', '02:30');
            $this->fail('02:30 on 2026-03-29 does not exist in Europe/Amsterdam');
        } catch (ScheduleTimeException $e) {
            $this->assertSame(ScheduleTimeException::NONEXISTENT, $e->kind);
            $this->assertSame('هذا الوقت غير موجود بتوقيت هولندا يوم التحوّل إلى التوقيت الصيفي، اختر وقتًا آخر', $e->getMessage());
        }
    }

    public function test_a_time_that_repeats_when_clocks_go_back_is_refused(): void
    {
        try {
            AmsterdamWallClock::toUtc('2026-10-25', '02:30');
            $this->fail('02:30 on 2026-10-25 happens twice in Europe/Amsterdam');
        } catch (ScheduleTimeException $e) {
            $this->assertSame(ScheduleTimeException::AMBIGUOUS, $e->kind);
            $this->assertSame('هذا الوقت يتكرر مرتين بتوقيت هولندا يوم التحوّل إلى التوقيت الشتوي، اختر وقتًا آخر', $e->getMessage());
        }
    }

    public function test_the_edges_of_the_transition_days_are_fine(): void
    {
        // spring forward: 01:59 is still winter time (UTC+1), 03:00 is already summer time (UTC+2)
        $this->assertSame('2026-03-29 00:59:00', AmsterdamWallClock::toUtc('2026-03-29', '01:59')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-29 01:00:00', AmsterdamWallClock::toUtc('2026-03-29', '03:00')->format('Y-m-d H:i:s'));
        // fall back: 01:59 is still summer time (UTC+2), 03:00 is already winter time (UTC+1)
        $this->assertSame('2026-10-24 23:59:00', AmsterdamWallClock::toUtc('2026-10-25', '01:59')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-25 02:00:00', AmsterdamWallClock::toUtc('2026-10-25', '03:00')->format('Y-m-d H:i:s'));
        // the first and the last minute of the gap / the repeated hour are refused, the minute after is not
        $this->assertNotNull(AmsterdamWallClock::problem('2026-03-29', '02:00'));
        $this->assertNotNull(AmsterdamWallClock::problem('2026-03-29', '02:59'));
        $this->assertNotNull(AmsterdamWallClock::problem('2026-10-25', '02:00'));
        $this->assertNotNull(AmsterdamWallClock::problem('2026-10-25', '02:59'));
    }

    public function test_an_ordinary_day_has_no_problem_and_a_seconds_value_is_accepted(): void
    {
        $this->assertNull(AmsterdamWallClock::problem('2026-05-05', '02:30'));
        $this->assertSame('2026-05-05 00:30:15', AmsterdamWallClock::toUtc('2026-05-05', '02:30:15')->format('Y-m-d H:i:s'));
    }

    public function test_a_carbon_date_and_a_single_date_time_value_work_too(): void
    {
        $this->assertSame('2026-07-24 18:00:00', AmsterdamWallClock::toUtc(CarbonImmutable::parse('2026-07-24'), '20:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-24 18:00:00', AmsterdamWallClock::toUtc('2026-07-24 20:00:00')->format('Y-m-d H:i:s'));
    }

    public function test_to_local_goes_back_to_the_wall_clock(): void
    {
        $local = AmsterdamWallClock::toLocal(CarbonImmutable::parse('2026-07-24 18:00:00', 'UTC'));

        $this->assertSame('2026-07-24 20:00:00', $local->format('Y-m-d H:i:s'));
        $this->assertSame('+02:00', $local->format('P'));
    }

    public function test_parse_input_reads_bare_values_as_wall_clock_and_offset_values_as_instants(): void
    {
        $this->assertSame('2026-07-24 18:00:00', AmsterdamWallClock::parseInput('2026-07-24T20:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-24 20:00:00', AmsterdamWallClock::parseInput('2026-07-24T20:00:00Z')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-24 18:00:00', AmsterdamWallClock::parseInput('2026-07-24T20:00:00+02:00')->format('Y-m-d H:i:s'));

        $this->expectException(ScheduleTimeException::class);
        AmsterdamWallClock::parseInput('2026-03-29T02:30');
    }
}
