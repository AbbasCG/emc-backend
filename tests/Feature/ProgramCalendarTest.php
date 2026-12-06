<?php

namespace Tests\Feature;

use App\Jobs\SendLoggedEmailJob;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Models\User;
use App\Services\CalendarService;
use App\Services\ProgramOccurrenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The calendar side of the program journey: the .ics file (stable UID, rising SEQUENCE, cancelled meetings, no meeting link, valid
 * escaping and folding), the Google link, and the SIGNED public routes the mail buttons point at.
 */
class ProgramCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendLoggedEmailJob::class]);
        config(['program_journey.frontend_url' => 'https://app.emc.test']);
    }

    private function instructor(): Instructor
    {
        $user = User::factory()->create(['role' => 'instructor', 'is_active' => true, 'name' => 'منى الخالدي', 'timezone' => 'Asia/Riyadh']);

        return Instructor::query()->create(['user_id' => $user->id, 'name' => 'منى الخالدي', 'title' => 't', 'bio' => 'b']);
    }

    private function workshop(array $over = []): Course
    {
        return Course::factory()->create(array_merge([
            'status' => 'draft', 'title' => 'ورشة التقويم', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'start_date' => '2027-03-10', 'end_date' => '2027-03-10', 'start_time' => '18:00', 'end_time' => '20:00',
            'location_type' => 'online', 'meeting_link' => 'https://meet.example.test/secret-room',
        ], $over));
    }

    private function occurrence(Course $c): ProgramOccurrence
    {
        return ProgramOccurrence::query()->where('course_id', $c->id)->orderBy('sequence')->firstOrFail();
    }

    /** The unfolded content lines of an ICS body. @return list<string> */
    private function lines(string $ics): array
    {
        return explode("\r\n", rtrim(preg_replace("/\r\n[ \t]/", '', $ics), "\r\n"));
    }

    // ── the file ─────────────────────────────────────────────────────────────

    public function test_the_uid_is_stable_across_updates_and_the_sequence_rises_with_every_change(): void
    {
        $c = $this->workshop(['instructor_id' => $this->instructor()->id]);
        $cal = app(CalendarService::class);
        $o = $this->occurrence($c);

        $first = $this->lines($cal->programIcs($c, [$o]));
        $this->assertContains('UID:emc-program-'.$o->id.'@emc.sa', $first);
        $this->assertContains('SEQUENCE:0', $first);
        $this->assertContains('METHOD:PUBLISH', $first);
        $this->assertContains('DTSTART:20270310T170000Z', $first, 'UTC: 18:00 CET');
        $this->assertContains('DTEND:20270310T190000Z', $first);
        $this->assertContains('STATUS:CONFIRMED', $first);

        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);
        $second = $this->lines($cal->programIcs($c->fresh(), [$this->occurrence($c)]));
        $this->assertContains('UID:emc-program-'.$o->id.'@emc.sa', $second, 'the identity never changes, so the calendar replaces the entry');
        $this->assertContains('SEQUENCE:1', $second);
        $this->assertContains('DTSTART:20270310T180000Z', $second);

        $c->update(['start_time' => '20:00', 'end_time' => '22:00']);
        $this->assertContains('SEQUENCE:2', $this->lines($cal->programIcs($c->fresh(), [$this->occurrence($c)])));
    }

    public function test_the_file_carries_the_emc_page_never_the_meeting_link_and_a_venue_only_for_in_person(): void
    {
        $c = $this->workshop(['instructor_id' => $this->instructor()->id]);
        $cal = app(CalendarService::class);
        $ics = $cal->programIcs($c, [$this->occurrence($c)], 'منى الخالدي');

        $this->assertContains('URL:https://app.emc.test/programs/'.$c->slug, $this->lines($ics));
        $this->assertStringNotContainsString('secret-room', implode("
", $this->lines($ics)));
        $this->assertStringNotContainsString('meet.example.test', implode("
", $this->lines($ics)));
        $this->assertStringNotContainsString('LOCATION:', $ics, 'an online program has no venue');
        $this->assertStringContainsString('المدرّب: منى الخالدي', implode("
", $this->lines($ics)));
        $this->assertContains('SUMMARY:ورشة التقويم', $this->lines($ics));

        $c->update(['location_type' => 'offline', 'location' => 'قاعة, أمستردام; المبنى 2']);
        $inPerson = $this->lines($cal->programIcs($c->fresh(), [$this->occurrence($c)]));
        $this->assertContains('LOCATION:قاعة\\, أمستردام\\; المبنى 2', $inPerson, 'commas and semicolons are escaped');
    }

    public function test_a_cancelled_meeting_is_status_cancelled_with_a_higher_sequence(): void
    {
        $c = Course::factory()->create(['status' => 'draft', 'title' => 'دورة', 'program_type' => 'course', 'meeting_link' => 'https://meet.example.test/secret-room']);
        $svc = app(ProgramOccurrenceService::class);
        $session = CourseSession::query()->create(['course_id' => $c->id, 'title' => 'اللقاء الأول', 'start_at' => '2027-03-10 17:00:00', 'end_at' => '2027-03-10 19:00:00', 'status' => 'scheduled']);
        $svc->syncFromCourseSession($session, false);
        $o = ProgramOccurrence::query()->where('course_id', $c->id)->firstOrFail();

        $session->update(['status' => 'cancelled']);
        $svc->syncFromCourseSession($session->fresh(), false);

        $lines = $this->lines(app(CalendarService::class)->programIcs($c, [$o->fresh()]));
        $this->assertContains('STATUS:CANCELLED', $lines);
        $this->assertContains('UID:emc-program-'.$o->id.'@emc.sa', $lines);
        $this->assertContains('SEQUENCE:1', $lines);
        $this->assertContains('SUMMARY:ملغى: دورة — اللقاء الأول', $lines);
    }

    public function test_every_line_is_folded_to_75_octets_and_unfolds_back_without_losing_a_character(): void
    {
        $title = 'ورشة '.str_repeat('عنوان طويل جدًا بالعربية, ', 8)."سطر\nجديد; وفاصلة";
        $c = $this->workshop(['title' => $title]);
        $ics = app(CalendarService::class)->programIcs($c, [$this->occurrence($c)]);

        foreach (explode("\r\n", $ics) as $raw) {
            $this->assertLessThanOrEqual(75, strlen($raw), 'a raw line may not exceed 75 octets');
            $this->assertTrue(mb_check_encoding($raw, 'UTF-8'), 'a fold never splits a character');
        }
        $unfolded = implode("\n", $this->lines($ics));
        $this->assertStringContainsString('SUMMARY:ورشة عنوان طويل جدًا بالعربية\\, ', $unfolded);
        $this->assertStringContainsString('سطر\\nجديد\\; وفاصلة', $unfolded, 'line breaks and semicolons are escaped');
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
    }

    public function test_the_google_link_has_the_utc_range_the_title_and_no_meeting_link(): void
    {
        $c = $this->workshop(['instructor_id' => $this->instructor()->id]);
        $link = app(CalendarService::class)->programGoogleLink($c, $this->occurrence($c), 'منى الخالدي');

        $this->assertStringStartsWith('https://calendar.google.com/calendar/render?', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
        $this->assertSame('TEMPLATE', $q['action']);
        $this->assertSame('20270310T170000Z/20270310T190000Z', $q['dates']);
        $this->assertSame('ورشة التقويم', $q['text']);
        $this->assertStringContainsString('https://app.emc.test/programs/'.$c->slug, $q['details']);
        $this->assertArrayNotHasKey('location', $q);
        $this->assertStringNotContainsString('secret-room', rawurldecode($link));
    }

    // ── signed routes ────────────────────────────────────────────────────────

    private function published(): Course
    {
        $c = $this->workshop(['instructor_id' => $this->instructor()->id]);
        $c->update(['status' => 'published']);

        return $c->fresh();
    }

    public function test_the_signed_occurrence_link_downloads_the_calendar_file(): void
    {
        $c = $this->published();
        $o = $this->occurrence($c);
        $url = URL::signedRoute('programs.occurrence.ics', ['course' => $c->id, 'occurrence' => $o->id]);

        $r = $this->get($url)->assertOk();
        $this->assertStringContainsString('text/calendar', (string) $r->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $r->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.ics', (string) $r->headers->get('Content-Disposition'));
        $body = $r->getContent();
        $this->assertStringContainsString('UID:emc-program-'.$o->id.'@emc.sa', $body);
        $this->assertStringNotContainsString('secret-room', $body);
        $this->assertStringNotContainsString('meet.example.test', $body);
    }

    public function test_a_tampered_or_unsigned_link_is_refused(): void
    {
        $c = $this->published();
        $o = $this->occurrence($c);
        $url = URL::signedRoute('programs.occurrence.ics', ['course' => $c->id, 'occurrence' => $o->id]);

        $this->get($url)->assertOk();
        $this->get(preg_replace('/signature=[a-f0-9]+/', 'signature='.str_repeat('0', 64), $url))->assertForbidden();
        $this->get(str_replace('/occurrences/'.$o->id.'.ics', '/occurrences/'.($o->id + 1).'.ics', $url))->assertForbidden();
        $this->get(str_replace('/programs/'.$c->id.'/', '/programs/'.($c->id + 1).'/', $url))->assertForbidden();
        $this->get('/api/calendar/programs/'.$c->id.'/occurrences/'.$o->id.'.ics')->assertForbidden();
        $this->get('/api/calendar/programs/'.$c->id.'.ics')->assertForbidden();
    }

    public function test_the_course_calendar_is_served_only_for_a_confirmed_schedule(): void
    {
        $c = $this->workshop(['instructor_id' => $this->instructor()->id, 'status' => 'published']);   // created already confirmed
        $url = URL::signedRoute('programs.course.ics', ['course' => $c->id]);
        $this->get($url)->assertOk()->assertSee('BEGIN:VEVENT', false);

        // not confirmed any more (back to a draft): the signed link is valid but there is nothing public to give
        $c->update(['status' => 'draft']);
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'));
        $this->get($url)->assertNotFound();

        // and a published program whose schedule was never confirmed (no instructor) is a 404 too
        $noInstructor = $this->workshop(['status' => 'published', 'title' => 'بلا مدرب']);
        $this->get(URL::signedRoute('programs.course.ics', ['course' => $noInstructor->id]))->assertNotFound();
        $this->get(URL::signedRoute('programs.occurrence.ics', ['course' => $noInstructor->id, 'occurrence' => $this->occurrence($noInstructor)->id]))->assertOk();
    }

    public function test_an_occurrence_of_another_program_or_an_unpublished_or_unapproved_one_is_not_found(): void
    {
        $a = $this->published();
        $b = $this->workshop(['title' => 'ورشة أخرى']);
        $foreign = $this->occurrence($b);

        $this->get(URL::signedRoute('programs.occurrence.ics', ['course' => $a->id, 'occurrence' => $foreign->id]))->assertNotFound();
        $this->get(URL::signedRoute('programs.occurrence.ics', ['course' => $b->id, 'occurrence' => $foreign->id]))->assertNotFound();   // draft

        $paid = $this->workshop(['title' => 'مدفوعة', 'status' => 'published', 'type' => 'paid', 'is_paid' => true, 'price' => 50, 'finance_approval_status' => 'pending']);
        $this->get(URL::signedRoute('programs.occurrence.ics', ['course' => $paid->id, 'occurrence' => $this->occurrence($paid)->id]))->assertNotFound();
    }

    public function test_a_program_published_under_the_legacy_active_status_has_its_calendar_links(): void
    {
        $c = $this->workshop(['instructor_id' => $this->instructor()->id, 'status' => 'active']);
        $o = $this->occurrence($c);

        $this->get(URL::signedRoute('programs.occurrence.ics', ['course' => $c->id, 'occurrence' => $o->id]))->assertOk()->assertSee('BEGIN:VEVENT', false);

        // an archived / cancelled one is still not public
        foreach (['archived', 'cancelled'] as $status) {
            $c->update(['status' => $status]);
            $this->get(URL::signedRoute('programs.occurrence.ics', ['course' => $c->id, 'occurrence' => $o->id]))->assertNotFound();
        }
    }

    // ── preview command ──────────────────────────────────────────────────────

    public function test_the_preview_command_renders_each_message_and_sends_nothing(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'emc-pm-previews-'.Str::random(6);
        @mkdir($dir, 0775, true);

        foreach ([['confirmed', 'workshop'], ['updated', 'workshop'], ['registration', 'workshop'], ['confirmed', 'course'], ['updated', 'course'], ['registration', 'course']] as [$type, $kind]) {
            $this->artisan('programs:preview-mail', ['type' => $type, '--kind' => $kind, '--tz' => 'Asia/Riyadh', '--out' => $dir.'/'.$type.'-'.$kind])->assertSuccessful();
            $html = (string) file_get_contents($dir.'/'.$type.'-'.$kind.'.html');
            $text = (string) file_get_contents($dir.'/'.$type.'-'.$kind.'.txt');
            $this->assertStringContainsString('dir="rtl"', $html);
            $this->assertStringContainsString('توقيت الرياض', $html);
            $this->assertStringContainsString('عرض التفاصيل', $text);
            $this->assertStringNotContainsString('<script', $html);
        }
        $this->assertStringContainsString('أُلغي هذا اللقاء', (string) file_get_contents($dir.'/updated-course.html'));
        $this->assertStringContainsString('لقاء جديد', (string) file_get_contents($dir.'/updated-course.html'));
        $this->assertStringContainsString('المدرّب: د. منى الخالدي', (string) file_get_contents($dir.'/registration-workshop.txt'));

        // a recipient with no timezone reads the Netherlands time and is told so
        $this->artisan('programs:preview-mail', ['type' => 'confirmed', '--tz' => 'none', '--no-cover' => true, '--out' => $dir.'/none'])->assertSuccessful();
        $this->assertStringContainsString('لم تحدّد منطقتك الزمنية', (string) file_get_contents($dir.'/none.html'));
        $this->assertStringNotContainsString('توقيت الرياض', (string) file_get_contents($dir.'/none.html'));

        $this->artisan('programs:preview-mail', ['type' => 'banana', '--out' => $dir.'/x'])->assertFailed();
        $this->artisan('programs:preview-mail', ['type' => 'confirmed', '--tz' => 'Mars/Olympus', '--out' => $dir.'/y'])->assertFailed();
        $this->assertFileDoesNotExist($dir.'/x.html');
        $this->assertSame(0, Queue::pushed(SendLoggedEmailJob::class)->count());
        $this->assertSame(0, \App\Models\ProgramNotification::query()->count());

        foreach (glob($dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
