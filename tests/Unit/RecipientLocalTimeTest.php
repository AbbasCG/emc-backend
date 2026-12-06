<?php

namespace Tests\Unit;

use App\Models\ProgramOccurrence;
use App\Models\User;
use App\Support\RecipientLocalTime;
use Tests\TestCase;

/**
 * A program meeting as one recipient sees it: their own timezone, or the Netherlands time said out loud.
 */
class RecipientLocalTimeTest extends TestCase
{
    /** An occurrence given as UTC instants (nothing is saved). */
    private function occ(string $startsUtc, string $endsUtc): ProgramOccurrence
    {
        return new ProgramOccurrence(['starts_at' => $startsUtc, 'ends_at' => $endsUtc]);
    }

    private function userIn(?string $zone): User
    {
        $user = new User();
        $user->timezone = $zone;

        return $user;
    }

    public function test_a_recipient_in_riyadh_sees_the_meeting_on_their_own_clock(): void
    {
        // 20:00-22:00 in Amsterdam on 2026-07-24 (CEST, UTC+2) = 18:00-20:00 UTC = 21:00-23:00 in Riyadh (UTC+3)
        $r = RecipientLocalTime::for($this->occ('2026-07-24 18:00:00', '2026-07-24 20:00:00'), $this->userIn('Asia/Riyadh'));

        $this->assertSame('Asia/Riyadh', $r['timezone']);
        $this->assertSame('توقيت الرياض', $r['timezone_label']);
        $this->assertFalse($r['is_fallback']);
        $this->assertSame('21:00', $r['start_label']);
        $this->assertSame('23:00', $r['end_label']);
        $this->assertSame('الجمعة', $r['day_name_ar']);
        $this->assertSame('24 يوليو 2026', $r['date_label']);
        $this->assertFalse($r['ends_next_day']);
        $this->assertFalse($r['start_date_differs_from_nl']);

        $this->assertSame('Europe/Amsterdam', $r['nl']['timezone']);
        $this->assertSame('توقيت هولندا', $r['nl']['timezone_label']);
        $this->assertSame('20:00', $r['nl']['start_label']);
        $this->assertSame('22:00', $r['nl']['end_label']);
    }

    public function test_the_offset_follows_the_date_not_a_fixed_number(): void
    {
        // the same Amsterdam 20:00: 19:00 UTC in December (CET), so 22:00 in Riyadh instead of 21:00
        $r = RecipientLocalTime::for($this->occ('2026-12-17 19:00:00', '2026-12-17 21:00:00'), $this->userIn('Asia/Riyadh'));

        $this->assertSame('22:00', $r['start_label']);
        $this->assertSame('20:00', $r['nl']['start_label']);
    }

    public function test_a_late_evening_workshop_changes_the_calendar_day_for_a_recipient_ahead_of_the_netherlands(): void
    {
        // 23:00-23:59 in Amsterdam on Friday 2026-07-24 (21:00-21:59 UTC)
        $occ = $this->occ('2026-07-24 21:00:00', '2026-07-24 21:59:00');

        $riyadh = RecipientLocalTime::for($occ, $this->userIn('Asia/Riyadh'));      // UTC+3: 00:00-00:59 on Saturday
        $this->assertSame('00:00', $riyadh['start_label']);
        $this->assertSame('السبت', $riyadh['day_name_ar']);
        $this->assertSame('25 يوليو 2026', $riyadh['date_label']);
        $this->assertTrue($riyadh['start_date_differs_from_nl']);
        $this->assertFalse($riyadh['ends_next_day'], 'it starts and ends on the recipient\'s Saturday');
        $this->assertSame('الجمعة', $riyadh['nl']['day_name_ar']);
        $this->assertSame('24 يوليو 2026', $riyadh['nl']['date_label']);

        $auckland = RecipientLocalTime::for($occ, $this->userIn('Pacific/Auckland')); // NZST UTC+12 in July: 09:00 on Saturday
        $this->assertSame('09:00', $auckland['start_label']);
        $this->assertSame('السبت', $auckland['day_name_ar']);
        $this->assertTrue($auckland['start_date_differs_from_nl']);
        $this->assertSame('توقيت أوكلاند', $auckland['timezone_label']);
        $this->assertSame('Asia/Tokyo', RecipientLocalTime::for($occ, $this->userIn('Asia/Tokyo'))['timezone_label'], 'a zone without an Arabic name shows its id');

        $la = RecipientLocalTime::for($occ, $this->userIn('America/Los_Angeles'));   // PDT UTC-7: 14:00 on Friday
        $this->assertSame('14:00', $la['start_label']);
        $this->assertSame('الجمعة', $la['day_name_ar']);
        $this->assertFalse($la['start_date_differs_from_nl'], 'the same calendar day as Amsterdam');
    }

    public function test_a_meeting_that_crosses_the_recipients_midnight_ends_next_day(): void
    {
        // 22:30-23:30 in Amsterdam (20:30-21:30 UTC) = 23:30-00:30 in Riyadh
        $r = RecipientLocalTime::for($this->occ('2026-07-24 20:30:00', '2026-07-24 21:30:00'), $this->userIn('Asia/Riyadh'));

        $this->assertSame('23:30', $r['start_label']);
        $this->assertSame('00:30', $r['end_label']);
        $this->assertTrue($r['ends_next_day']);
        $this->assertFalse($r['start_date_differs_from_nl'], 'it starts on the same day as in the Netherlands');
        $this->assertSame('24 يوليو 2026', $r['date_label']);
    }

    public function test_a_recipient_with_no_timezone_gets_the_netherlands_time_and_is_told_so(): void
    {
        foreach ([null, $this->userIn(null), $this->userIn(''), $this->userIn('Not/AZone')] as $recipient) {
            $r = RecipientLocalTime::for($this->occ('2026-07-24 18:00:00', '2026-07-24 20:00:00'), $recipient);

            $this->assertTrue($r['is_fallback']);
            $this->assertSame('Europe/Amsterdam', $r['timezone']);
            $this->assertStringContainsString('بتوقيت هولندا', $r['timezone_label']);
            $this->assertSame('20:00', $r['start_label']);
            $this->assertFalse($r['start_date_differs_from_nl']);
        }
    }

    public function test_a_recipient_who_chose_amsterdam_is_not_a_fallback(): void
    {
        $r = RecipientLocalTime::for($this->occ('2026-07-24 18:00:00', '2026-07-24 20:00:00'), $this->userIn('Europe/Amsterdam'));

        $this->assertFalse($r['is_fallback']);
        $this->assertSame('توقيت هولندا', $r['timezone_label']);
        $this->assertSame('20:00', $r['start_label']);
    }

    public function test_zone_names_are_validated_and_canonicalised(): void
    {
        $this->assertSame('Asia/Riyadh', RecipientLocalTime::validZone(' asia/riyadh '));
        $this->assertNull(RecipientLocalTime::validZone('Mars/Olympus'));
        $this->assertNull(RecipientLocalTime::validZone(null));
        $this->assertSame('توقيت القاهرة', RecipientLocalTime::label('Africa/Cairo'));
        $this->assertSame('Asia/Tokyo', RecipientLocalTime::label('Asia/Tokyo'));
    }
}
