<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\LearningPath;
use App\Models\LmsSession;
use App\Models\Registration;
use App\Models\User;
use App\Support\ProgramAccess;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The external meeting link of a program leaves the server only through the authorised join answer. That holds for the free text too:
 * a URL pasted in `location` (or a conferencing URL pasted in `description`) is the same secret, and the instructor's learning-path
 * sessions list must not hand the link of a course he does not teach to a colleague.
 */
class ProgramMeetingLinkTextLeakTest extends TestCase
{
    use RefreshDatabase;

    private const ZOOM_LOCATION  = 'Zoom https://zoom.us/j/1234567890';
    private const MEET_LOCATION  = 'meet.google.com/abc-defg-hij';
    private const ROOM_LOCATION  = 'القاعة 5، المبنى الرئيسي';
    private const ZOOM_DESC      = 'ننضم عبر https://us02web.zoom.us/j/555?pwd=secretpwd ثم نبدأ الدرس';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    private function user(string $role = 'student'): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()]);
    }

    private function course(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'course', 'capacity' => 20, 'registration_open' => true,
        ], $over)));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructorOf(Course $course): array
    {
        $user    = $this->user('instructor');
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());

        return [$user, $profile];
    }

    private function enroll(User $user, Course $course): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    private function assertNoLinkText(string $body, string $where): void
    {
        foreach (['zoom.us', 'meet.google.com', 'secretpwd', 'abc-defg'] as $needle) {
            $this->assertStringNotContainsString($needle, $body, "{$where}: a meeting link leaked through free text ({$needle})");
        }
    }

    // ── 1. the learning-path sessions list ──────────────────────────────────

    public function test_a_learning_path_sessions_list_gives_each_instructor_only_the_links_of_what_he_teaches(): void
    {
        $courseA = $this->course(['title' => 'دورة أ']);
        $courseB = $this->course(['title' => 'دورة ب']);
        [$userA, $profileA] = $this->instructorOf($courseA);
        [$userB, $profileB] = $this->instructorOf($courseB);

        $path = LearningPath::create([
            'title' => 'مسار', 'slug' => 'p-'.uniqid(), 'status' => 'published', 'enrollment_open' => true, 'price' => 0, 'currency' => 'EUR', 'duration' => 1,
            'duration_unit' => 'weeks', 'language' => 'ar', 'level' => 'beginner', 'short_description' => 'x', 'full_description' => 'x',
        ]);
        $path->items()->create(['course_id' => $courseA->id, 'sort_order' => 1]);
        $path->items()->create(['course_id' => $courseB->id, 'sort_order' => 2]);

        foreach ([[$courseA, $profileA, 'a'], [$courseB, $profileB, 'b']] as [$course, $profile, $tag]) {
            LmsSession::create([
                'course_id' => $course->id, 'instructor_id' => $profile->id, 'title' => "live-{$tag}", 'session_date' => now()->addDay()->toDateString(),
                'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled', 'meeting_url' => "https://meet.example.test/lms-{$tag}-secret",
                'location' => self::ZOOM_LOCATION, 'description' => self::ZOOM_DESC,
            ]);
            CourseSession::create([
                'course_id' => $course->id, 'title' => "cs-{$tag}", 'start_at' => now()->addDays(2), 'end_at' => now()->addDays(2)->addHour(),
                'meeting_link' => "https://meet.example.test/cs-{$tag}-secret", 'status' => 'scheduled', 'is_visible' => true,
                'location' => self::MEET_LOCATION, 'description' => self::ZOOM_DESC,
            ]);
        }

        $rows = function (User $viewer) use ($path) {
            Sanctum::actingAs($viewer);

            return collect($this->getJson("/api/instructor/learning-paths/{$path->id}/sessions")->assertOk()->json('data'))->keyBy('title');
        };

        // A reads his own course's links and nothing of B's, not even through the free text
        $asA = $rows($userA);
        $this->assertSame('https://meet.example.test/lms-a-secret', $asA['live-a']['meeting_url']);
        $this->assertSame('https://meet.example.test/cs-a-secret', $asA['cs-a']['meeting_url']);
        $this->assertSame(self::ZOOM_LOCATION, $asA['live-a']['location']);
        $this->assertNull($asA['live-b']['meeting_url']);
        $this->assertNull($asA['cs-b']['meeting_url']);
        $this->assertNull($asA['live-b']['location']);
        $this->assertNull($asA['cs-b']['location']);
        $this->assertStringNotContainsString('zoom.us', (string) $asA['live-b']['description']);
        $this->assertStringContainsString('ثم نبدأ الدرس', (string) $asA['live-b']['description']);
        $this->assertStringNotContainsString('-b-secret', json_encode($asA->all()));

        // B is the mirror image
        $asB = $rows($userB);
        $this->assertSame('https://meet.example.test/lms-b-secret', $asB['live-b']['meeting_url']);
        $this->assertNull($asB['live-a']['meeting_url']);
        $this->assertNull($asB['cs-a']['meeting_url']);
        $this->assertStringNotContainsString('-a-secret', json_encode($asB->all()));

        // an admin sees everything
        $asAdmin = $rows($this->user('admin'));
        $this->assertSame('https://meet.example.test/lms-a-secret', $asAdmin['live-a']['meeting_url']);
        $this->assertSame('https://meet.example.test/cs-b-secret', $asAdmin['cs-b']['meeting_url']);
        $this->assertSame(self::MEET_LOCATION, $asAdmin['cs-a']['location']);
        $this->assertSame(self::ZOOM_DESC, $asAdmin['cs-b']['description']);
    }

    // ── 2. free text on the public catalog and learner surfaces ─────────────

    public function test_a_guest_never_gets_a_link_pasted_in_the_location_or_description_of_a_course(): void
    {
        $zoom = $this->course(['location' => self::ZOOM_LOCATION, 'description' => self::ZOOM_DESC, 'meeting_link' => 'https://zoom.us/j/1234567890']);
        $meet = $this->course(['location' => self::MEET_LOCATION, 'description' => 'عادي']);
        $room = $this->course(['location' => self::ROOM_LOCATION]);

        $list = $this->getJson('/api/courses')->assertOk();
        $this->assertNoLinkText($list->getContent(), 'GET /api/courses');
        $byId = collect($list->json('data'))->keyBy('id');
        $this->assertNull($byId[$zoom->id]['location']);
        $this->assertNull($byId[$meet->id]['location']);
        $this->assertSame(self::ROOM_LOCATION, $byId[$room->id]['location'], 'a plain place is still shown');
        $this->assertSame('ننضم عبر ثم نبدأ الدرس', $byId[$zoom->id]['description']);
        $this->assertSame('عادي', $byId[$meet->id]['description']);

        $show = $this->getJson("/api/courses/{$zoom->slug}")->assertOk();
        $this->assertNoLinkText($show->getContent(), 'GET /api/courses/{slug}');
        $this->assertNull($show->json('data.location'));

        // the public catalog payload (also served to a signed-in viewer): never the link, never a link pasted in the text
        $catalog = $this->getJson('/api/programs')->assertOk();
        $this->assertNoLinkText($catalog->getContent(), 'GET /api/programs');
        $this->assertNotEmpty($catalog->json('data.courses'));
        Sanctum::actingAs($this->user('admin'));
        $this->assertNoLinkText($this->getJson('/api/programs')->assertOk()->getContent(), 'GET /api/programs as a manager');
    }

    public function test_an_enrolled_student_never_gets_a_link_pasted_in_the_free_text_of_a_session_and_staff_still_does(): void
    {
        $course = $this->course(['location' => self::ZOOM_LOCATION, 'description' => self::ZOOM_DESC]);
        [$instructor, $profile] = $this->instructorOf($course);
        $student = $this->user();
        $this->enroll($student, $course);

        $lms = LmsSession::create([
            'course_id' => $course->id, 'instructor_id' => $profile->id, 'title' => 'live', 'session_date' => now()->addDay()->toDateString(),
            'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled', 'meeting_url' => 'https://meet.example.test/lms-secret',
            'location' => self::ZOOM_LOCATION, 'description' => self::ZOOM_DESC,
        ]);
        // a live session is concealed where a program meeting exists to join through (a session without one keeps its previous behaviour)
        \App\Models\ProgramOccurrence::query()->create(['course_id' => $course->id, 'code' => app(\App\Services\ProgramOccurrenceService::class)->newCode(), 'sequence' => 1, 'lms_session_id' => $lms->id,
            'starts_at' => now()->addDay()->format('Y-m-d H:i:s'), 'ends_at' => now()->addDay()->addHour()->format('Y-m-d H:i:s'), 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0]);
        $session = CourseSession::create([
            'course_id' => $course->id, 'title' => 'cs', 'start_at' => now()->addDays(2), 'end_at' => now()->addDays(2)->addHour(),
            'meeting_link' => 'https://meet.example.test/cs-secret', 'status' => 'scheduled', 'is_visible' => true,
            'location' => self::MEET_LOCATION, 'description' => self::ZOOM_DESC,
        ]);
        // the same for a curriculum session: concealed once it has its program meeting (one the journey could not link keeps its text)
        \App\Models\ProgramOccurrence::query()->create(['course_id' => $course->id, 'code' => app(\App\Services\ProgramOccurrenceService::class)->newCode(), 'sequence' => 2, 'course_session_id' => $session->id,
            'starts_at' => now()->addDays(2)->format('Y-m-d H:i:s'), 'ends_at' => now()->addDays(2)->addHour()->format('Y-m-d H:i:s'), 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0]);

        Sanctum::actingAs($student);
        $range = '?start_date='.now()->toDateString().'&end_date='.now()->addDays(10)->toDateString();
        foreach ([
            '/api/student/sessions', '/api/student/upcoming-sessions', "/api/student/sessions/{$lms->id}", '/api/student/dashboard',
            '/api/student/registrations', "/api/student/courses/{$course->id}/learn", "/api/calendar/events{$range}", '/api/student/courses',
        ] as $url) {
            $this->assertNoLinkText($this->getJson($url)->assertOk()->getContent(), $url);
        }
        $events = collect($this->getJson("/api/calendar/events{$range}")->json('data'))->keyBy('id');
        $this->assertNull($events["lms_session_{$lms->id}"]['location']);
        $this->assertNull($events["course_session_{$session->id}"]['location']);
        $this->assertStringContainsString('ثم نبدأ الدرس', (string) $events["lms_session_{$lms->id}"]['description']);
        $rows = collect($this->getJson('/api/student/sessions')->json('data'))->keyBy(fn ($r) => $r['source_type'].'-'.$r['id']);
        $this->assertNull($rows["lms_session-{$lms->id}"]['location']);
        $this->assertNull($rows["course_session-{$session->id}"]['location']);
        $this->assertSame('ننضم عبر ثم نبدأ الدرس', $rows["course_session-{$session->id}"]['description']);

        // staff keep the text untouched: the admin calendar and the course's own instructor
        Sanctum::actingAs($this->user('admin'));
        $adminEvents = collect($this->getJson("/api/calendar/events{$range}")->json('data'))->keyBy('id');
        $this->assertSame(self::ZOOM_LOCATION, $adminEvents["lms_session_{$lms->id}"]['location']);
        $this->assertSame(self::MEET_LOCATION, $adminEvents["course_session_{$session->id}"]['location']);
        $this->assertSame(self::ZOOM_DESC, $adminEvents["lms_session_{$lms->id}"]['description']);

        Sanctum::actingAs($instructor);
        $own = collect($this->getJson("/api/calendar/events{$range}")->json('data'))->keyBy('id');
        $this->assertSame(self::ZOOM_LOCATION, $own["lms_session_{$lms->id}"]['location']);
    }

    public function test_the_text_rule_itself(): void
    {
        foreach ([
            'https://example.com/room', 'http://x.y', 'www.example.com/room', 'Zoom: https://zoom.us/j/1', 'zoom.us/j/123', 'meet.google.com/xyz',
            'اجتماع teams.microsoft.com/l/meetup-join/1', 'https://acme.webex.com/meet/x', 'whereby.com/room', 'join.skype.com/abc', 'bluejeans.com/123',
            'gotomeeting.com/join/1', 'teams.live.com/meet/1',
        ] as $location) {
            $this->assertNull(ProgramAccess::concealText($location, 'location'), $location);
        }
        foreach (['القاعة 5', 'Hall 3, Building A', 'Cairo, Egypt', 'awww.notaurl', 'room@zoom.us.example-office', null, ''] as $location) {
            $this->assertSame($location, ProgramAccess::concealText($location, 'location'), (string) $location);
        }

        // a description only loses the conferencing URLs
        $this->assertSame('رابط الاجتماع: ثم نبدأ', ProgramAccess::concealText('رابط الاجتماع: https://zoom.us/j/1?pwd=x ثم نبدأ', 'description'));
        $this->assertSame('انظر https://example.com/slides', ProgramAccess::concealText('انظر https://example.com/slides', 'description'));
        $this->assertNull(ProgramAccess::concealText('meet.google.com/abc-defg-hij', 'description'));
        $this->assertSame('write to a@zoom.us', ProgramAccess::concealText('write to a@zoom.us', 'description'));

        // visibleText: staff and the program's own instructor untouched, a guest and a foreign instructor concealed
        $course = $this->course();
        [$owner] = $this->instructorOf($course);
        $foreign = $this->user('instructor');
        Instructor::query()->create(['user_id' => $foreign->id, 'name' => $foreign->name, 'title' => 'مدرب']);
        $admin = $this->user('admin');
        $this->assertSame(self::ZOOM_LOCATION, ProgramAccess::visibleText($admin, $course, self::ZOOM_LOCATION));
        $this->assertSame(self::ZOOM_LOCATION, ProgramAccess::visibleText($owner, $course->fresh(), self::ZOOM_LOCATION));
        $this->assertNull(ProgramAccess::visibleText($foreign, $course->id, self::ZOOM_LOCATION));
        $this->assertNull(ProgramAccess::visibleText(null, $course, self::ZOOM_LOCATION));
        $this->assertSame(self::ZOOM_LOCATION, ProgramAccess::visibleText(null, null, self::ZOOM_LOCATION), 'not a program meeting: untouched');
    }

    // ── 4. ICS ──────────────────────────────────────────────────────────────

    public function test_a_line_break_in_a_meeting_link_cannot_start_a_new_ics_property(): void
    {
        $admin = $this->user('admin');
        CalendarEvent::create([
            'user_id' => $admin->id, 'title' => 'اجتماع', 'kind' => 'meeting', 'start_at' => now()->addDay(), 'end_at' => now()->addDay()->addHour(),
            'visibility' => 'all', 'meeting_url' => "https://a.example.test/x\r\nATTENDEE:mailto:evil@example.test\r\nX-INJECTED:1",
        ]);

        Sanctum::actingAs($admin);
        $range = '?start_date='.now()->toDateString().'&end_date='.now()->addDays(10)->toDateString();
        $ics   = $this->get("/api/calendar/export.ics{$range}")->assertOk()->getContent();

        $lines = preg_split('/\r\n/', $ics);
        $this->assertNotEmpty(array_filter($lines, fn ($l) => str_starts_with($l, 'URL:https://a.example.test/x')));
        foreach ($lines as $line) {
            $this->assertFalse(str_starts_with($line, 'ATTENDEE:'), 'an injected ICS property: '.$line);
            $this->assertFalse(str_starts_with($line, 'X-INJECTED'), 'an injected ICS property: '.$line);
        }

        // a value that is not an http(s) address at all is not written as URL
        CalendarEvent::query()->update(['meeting_url' => 'javascript:alert(1)']);
        $ics = $this->get("/api/calendar/export.ics{$range}")->assertOk()->getContent();
        $this->assertStringNotContainsString('javascript:', $ics);
    }

    public function test_a_pasted_conferencing_link_never_reaches_a_mail_venue_and_the_filter_fails_closed(): void
    {
        $hybrid = Course::withoutEvents(fn () => Course::factory()->create(['status' => 'published', 'location_type' => 'hybrid', 'location' => 'Amsterdam / zoom.us/j/123456789?pwd=abc']));
        $this->assertNull(\App\Services\ProgramMailBuilder::venue($hybrid), 'the mail, .ics LOCATION and Google link share this venue');

        $room = Course::withoutEvents(fn () => Course::factory()->create(['status' => 'published', 'location_type' => 'offline', 'location' => self::ROOM_LOCATION]));
        $this->assertSame(self::ROOM_LOCATION, \App\Services\ProgramMailBuilder::venue($room));

        $bad = 'zoom '.chr(0xC3).chr(0x28).' room';
        // invalid UTF-8 makes the /u regexes fail: the text must be withheld, never handed back
        $this->assertNull(ProgramAccess::concealText($bad, 'location'));
        $this->assertNull(ProgramAccess::concealText($bad, 'description'));
    }

    public function test_the_audit_trail_masks_the_value_of_a_meeting_link_but_still_records_that_it_changed(): void
    {
        $sanitize = new \ReflectionMethod(\App\Services\AuditLogService::class, 'sanitize');
        $sanitize->setAccessible(true);
        $out = $sanitize->invoke(null, ['title' => 'x', 'meeting_link' => 'https://meet.example.test/room-first-secret', 'meeting_url' => 'https://z.example.test/j/1', 'password' => 'p']);

        $this->assertSame('[redacted]', $out['meeting_link']);
        $this->assertSame('[redacted]', $out['meeting_url']);
        $this->assertSame('x', $out['title']);
        $this->assertArrayNotHasKey('password', $out);
    }
}
