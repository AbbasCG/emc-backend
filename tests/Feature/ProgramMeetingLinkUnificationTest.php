<?php

namespace Tests\Feature;

use App\Enums\RegistrationStatus;
use App\Jobs\SendLoggedEmailJob;
use App\Models\Attendance;
use App\Models\Certificate;
use App\Models\ClassGroup;
use App\Models\ClassGroupStudent;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\LmsSession;
use App\Models\ProgramAttendance;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\StudentProgress;
use App\Models\User;
use App\Models\Workshop;
use App\Services\ProgramOccurrenceService;
use App\Support\ProgramAccess;
use App\Support\ProgramLinks;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ONE joining rule for workshops AND courses: every participant-facing surface carries the EMC join page (ProgramLinks) and never the
 * external meeting link; the external link leaves the server only in the 200 answer of the authorised join POST. Staff (programs managers,
 * the executive admin, the instructor assigned to THAT course) keep seeing it.
 */
class ProgramMeetingLinkUnificationTest extends TestCase
{
    use RefreshDatabase;

    private const LMS_LINK     = 'https://meet.example.test/lms-room-secret-111';
    private const SESSION_LINK = 'https://meet.example.test/session-room-secret-222';
    private const COURSE_LINK  = 'https://meet.example.test/course-room-secret-333';
    private const GROUP_LINK   = 'https://meet.example.test/group-room-secret-444';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        config(['program_journey.frontend_url' => 'https://app.emc.test']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function course(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'course', 'capacity' => 20, 'registration_open' => true, 'meeting_link' => self::COURSE_LINK,
        ], $over)));
    }

    private function workshop(array $over = []): Course
    {
        return $this->course(array_merge(['program_type' => 'one_session', 'session_format' => 'workshop_single_session'], $over));
    }

    private function user(string $role = 'student', array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    private function enroll(User $user, Course $course, string $status = 'registered'): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => $status,
        ]));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructorOf(?Course $course = null): array
    {
        $user    = $this->user('instructor');
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        if ($course !== null) {
            Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());
        }

        return [$user, $profile];
    }

    private function occurrence(Course $course, string $starts, string $ends, array $over = []): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create(array_merge([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(),
            'sequence' => (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1,
            'starts_at' => $starts, 'ends_at' => $ends, 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ], $over));
    }

    private function lmsSession(array $over = []): LmsSession
    {
        return LmsSession::create(array_merge([
            'title' => 'جلسة مباشرة', 'session_date' => now()->addDay()->toDateString(), 'start_time' => '10:00', 'end_time' => '11:00',
            'status' => 'scheduled', 'meeting_url' => self::LMS_LINK,
        ], $over));
    }

    private function courseSession(Course $course, array $over = []): CourseSession
    {
        return CourseSession::create(array_merge([
            'course_id' => $course->id, 'title' => 'اللقاء الأول', 'start_at' => now()->addDay(), 'end_at' => now()->addDay()->addHour(),
            'meeting_link' => self::SESSION_LINK, 'status' => 'scheduled', 'is_visible' => true,
        ], $over));
    }

    /** The program's own meeting links (live session, curriculum session, course) never leak; a class group's link is not one of them. */
    private function assertNoProgramMeetingLink(string $body, string $where): void
    {
        foreach ([self::LMS_LINK, self::SESSION_LINK, self::COURSE_LINK] as $link) {
            $this->assertStringNotContainsString(str_replace('/', '\\/', $link), $body, "{$where}: a program meeting link leaked");
            $this->assertStringNotContainsString($link, $body, "{$where}: a program meeting link leaked");
        }
    }

    private function assertNoExternalLink(string $body, string $where): void
    {
        $this->assertStringNotContainsString('meet.example.test', $body, "{$where}: an external meeting link leaked");
        $this->assertStringNotContainsString('-secret-', $body, "{$where}: an external meeting link leaked");
    }

    // ── learner surfaces: a COURSE ───────────────────────────────────────────

    public function test_every_learner_surface_of_a_course_carries_the_emc_page_and_never_the_external_link(): void
    {
        $course = $this->course();
        [, $profile] = $this->instructorOf($course);
        $student = $this->user();
        $this->enroll($student, $course);

        $lms = $this->lmsSession(['course_id' => $course->id, 'instructor_id' => $profile->id]);
        $session = $this->courseSession($course);
        $lmsOcc = $this->occurrence($course, now()->addDay()->toDateTimeString(), now()->addDay()->addHour()->toDateTimeString(), ['lms_session_id' => $lms->id]);
        $sessionOcc = $this->occurrence($course, now()->addDays(2)->toDateTimeString(), now()->addDays(2)->addHour()->toDateTimeString(), ['course_session_id' => $session->id]);
        $group = ClassGroup::query()->create(['course_id' => $course->id, 'name' => 'مجموعة أ', 'meeting_link' => self::GROUP_LINK, 'status' => 'active', 'capacity' => 10]);
        ClassGroupStudent::query()->create(['class_group_id' => $group->id, 'user_id' => $student->id, 'status' => 'assigned', 'assigned_at' => now()]);

        Sanctum::actingAs($student);
        $program = ProgramLinks::programUrl($course);

        // the lists
        foreach (['/api/student/sessions', '/api/student/upcoming-sessions'] as $url) {
            $response = $this->getJson($url)->assertOk();
            $this->assertNoExternalLink($response->getContent(), $url);
            $rows = collect($response->json('data'))->keyBy(fn ($r) => $r['source_type'].'-'.$r['id']);
            $this->assertNull($rows["lms_session-{$lms->id}"]['meeting_link']);
            $this->assertNull($rows["lms_session-{$lms->id}"]['meeting_url']);
            $this->assertSame("{$program}/sessions/{$lmsOcc->code}", $rows["lms_session-{$lms->id}"]['join_url']);
            $this->assertNull($rows["course_session-{$session->id}"]['meeting_link']);
            $this->assertSame("{$program}/sessions/{$sessionOcc->code}", $rows["course_session-{$session->id}"]['join_url']);
        }

        // the live-session detail and the bounded calendar
        $show = $this->getJson("/api/student/sessions/{$lms->id}")->assertOk();
        $this->assertNoExternalLink($show->getContent(), 'sessions/{id}');
        $show->assertJsonPath('data.meeting_link', null)->assertJsonPath('data.meeting_url', null)->assertJsonPath('data.meeting.url', null)
            ->assertJsonPath('data.meeting.join_allowed', false)->assertJsonPath('data.join_url', "{$program}/sessions/{$lmsOcc->code}")
            ->assertJsonPath('data.permissions.view_meeting_link', false);

        $from = now()->toDateString();
        $to   = now()->addDays(10)->toDateString();
        $calendar = $this->getJson("/api/student/sessions/calendar?from={$from}&to={$to}")->assertOk();
        $this->assertNoExternalLink($calendar->getContent(), 'sessions/calendar');
        $calendar->assertJsonPath('data.0.join_url', "{$program}/sessions/{$lmsOcc->code}");

        // dashboard, enrolled courses and registrations: no program meeting link; the class group keeps ITS link because a class group has
        // no join path of its own (POST .../join resolves program meetings only), so hiding it would leave the learner no way in
        foreach (['/api/student/dashboard', '/api/student/courses', '/api/student/registrations'] as $url) {
            $this->assertNoProgramMeetingLink($this->getJson($url)->assertOk()->getContent(), $url);
        }
        $this->assertSame(self::GROUP_LINK, $this->getJson('/api/student/dashboard')->json('data.active_courses.0.class_assignment.meeting_link'));
        $this->assertSame($program, $this->getJson('/api/student/courses')->json('data.0.join_url'));

        // the learning page: curriculum sessions, course-level sessions and the class group
        $learn = $this->getJson("/api/student/courses/{$course->id}/learn")->assertOk();
        $this->assertNoProgramMeetingLink($learn->getContent(), 'learn');
        $learn->assertJsonPath('data.class_group.meeting_link', self::GROUP_LINK);
        $this->assertSame("{$program}/sessions/{$sessionOcc->code}", $learn->json('data.sessions.0.join_url'));
        $this->assertNull($learn->json('data.sessions.0.meeting_link'));

        // and the open-link endpoint refuses to hand it out
        $this->postJson("/api/student/sessions/{$session->id}/open-link")->assertStatus(409)->assertJsonPath('code', 'USE_PROGRAM_JOIN');
    }

    // ── learner surfaces: a WORKSHOP, including a live session that only has workshop_id ─────────────

    public function test_a_workshop_live_session_that_only_has_a_workshop_row_is_concealed_too(): void
    {
        $course = $this->workshop();
        $workshop = Workshop::factory()->create(['course_id' => $course->id, 'meeting_link' => self::COURSE_LINK]);
        $student = $this->user();
        $this->enroll($student, $course);
        // no course_id on the session: the course is only reachable through the workshop row. The workshop's single program meeting (the
        // course-level occurrence the journey creates, no lms_session_id) is its join path, as it is for a legacy live session WITH course_id
        $lms = $this->lmsSession(['workshop_id' => $workshop->id, 'course_id' => null]);
        $withCourse = $this->lmsSession(['course_id' => $course->id, 'title' => 'جلسة الورشة']);
        $this->occurrence($course, now()->addDay()->toDateTimeString(), now()->addDay()->addHour()->toDateTimeString());

        Sanctum::actingAs($student);
        $program = ProgramLinks::programUrl($course);

        $list = $this->getJson('/api/student/sessions')->assertOk();
        $this->assertNoExternalLink($list->getContent(), 'sessions');
        $row = collect($list->json('data'))->firstWhere('id', $lms->id);
        $this->assertNull($row['meeting_link']);
        $this->assertStringStartsWith($program, (string) $row['join_url']);

        $this->assertNull(collect($list->json('data'))->firstWhere('id', $withCourse->id)['meeting_link']);

        $show = $this->getJson("/api/student/sessions/{$lms->id}")->assertOk();
        $this->assertNoExternalLink($show->getContent(), 'sessions/{id}');
        $this->assertStringStartsWith($program, (string) $show->json('data.join_url'));
        $this->assertNoExternalLink($this->getJson("/api/student/sessions/{$withCourse->id}")->assertOk()->getContent(), 'sessions/{id} with course_id');

        $this->assertNoExternalLink($this->getJson('/api/student/dashboard')->assertOk()->getContent(), 'dashboard');
        $this->assertNoExternalLink($this->getJson('/api/calendar/events?start_date='.now()->toDateString().'&end_date='.now()->addDays(10)->toDateString())->assertOk()->getContent(), 'calendar');
    }

    public function test_concealment_does_not_depend_on_which_course_columns_were_loaded(): void
    {
        $course = $this->course(['program_type' => null, 'session_format' => null]);
        $student = $this->user();
        $this->enroll($student, $course);

        $slim = Course::query()->select('id', 'title', 'slug')->findOrFail($course->id);   // no program_type / session_format / instructor_id
        $this->assertTrue(ProgramAccess::concealsMeetingLink($student, $slim));
        $this->assertTrue(ProgramAccess::concealsMeetingLink($student, $course));
        $this->assertTrue(ProgramAccess::concealsMeetingLinkOfCourseId($student, $course->id));
        $this->assertTrue(ProgramAccess::concealsMeetingLink(null, $slim), 'a guest never gets it either');
    }

    // ── staff keep seeing it ─────────────────────────────────────────────────

    public function test_staff_and_the_assigned_instructor_keep_the_link_and_every_other_account_loses_it(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructorOf($course);
        [$otherTeacher] = $this->instructorOf();
        $slim = Course::query()->select('id', 'title', 'slug')->findOrFail($course->id);

        foreach (['admin', 'super_admin', 'tech_admin', 'programs_manager', 'executive_admin'] as $role) {
            $this->assertTrue(ProgramAccess::seesRawMeetingLink($this->user($role), $course), $role);
            $this->assertFalse(ProgramAccess::concealsMeetingLink($this->user($role), $slim), $role);
        }
        $this->assertTrue(ProgramAccess::seesRawMeetingLink($teacher, $slim), 'the instructor assigned to THAT course (id only loaded)');
        $this->assertFalse(ProgramAccess::seesRawMeetingLink($otherTeacher, $course), 'an instructor of another course is a nobody here');
        $this->assertFalse(ProgramAccess::seesRawMeetingLink($this->user('student'), $course));
        $this->assertFalse(ProgramAccess::seesRawMeetingLink($this->user('hr_manager'), $course));

        $lms = $this->lmsSession(['course_id' => $course->id, 'instructor_id' => null]);
        $this->occurrence($course, now()->addDay()->toDateTimeString(), now()->addDay()->addHour()->toDateTimeString(), ['lms_session_id' => $lms->id]);
        $session = $this->courseSession($course);
        $this->occurrence($course, now()->addDays(2)->toDateTimeString(), now()->addDays(2)->addHour()->toDateTimeString(), ['course_session_id' => $session->id]);
        $range = '?start_date='.now()->toDateString().'&end_date='.now()->addDays(10)->toDateString();

        // (the calendar's non-admin branch never listed other programs' links for a programs manager: unchanged)
        foreach ([$teacher, $this->user('admin')] as $staff) {
            Sanctum::actingAs($staff);
            $events = collect($this->getJson("/api/calendar/events{$range}")->assertOk()->json('data'))->keyBy('id');
            $this->assertSame(self::LMS_LINK, $events["lms_session_{$lms->id}"]['meeting_link'], $staff->role);
            $this->assertSame(self::SESSION_LINK, $events["course_session_{$session->id}"]['meeting_link'], $staff->role);
            $this->assertNull($events["lms_session_{$lms->id}"]['join_url']);
        }

        // an instructor of ANOTHER program, who enrolled here as a learner, is a participant: no link
        $this->enroll($otherTeacher, $course);
        Sanctum::actingAs($otherTeacher);
        $this->assertNoExternalLink($this->getJson("/api/calendar/events{$range}")->assertOk()->getContent(), 'enrolled foreign instructor');
        $this->assertNoExternalLink($this->getJson('/api/student/sessions')->assertOk()->getContent(), 'enrolled foreign instructor');
    }

    // ── calendar JSON + export.ics ───────────────────────────────────────────

    public function test_a_learner_calendar_and_its_ics_export_carry_the_emc_page_only(): void
    {
        $course = $this->course(['start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addDays(3)->toDateString(), 'start_time' => '10:00', 'end_time' => '12:00']);
        $workshopCourse = $this->workshop(['start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(), 'start_time' => '10:00', 'end_time' => '12:00']);
        $workshop = Workshop::factory()->create(['course_id' => $workshopCourse->id, 'meeting_link' => self::COURSE_LINK, 'start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addDay()->toDateString()]);
        $student = $this->user();
        $this->enroll($student, $course);
        $this->enroll($student, $workshopCourse);
        $lms = $this->lmsSession(['course_id' => $course->id, 'location' => self::LMS_LINK]);
        $session = $this->courseSession($course);
        $occ = $this->occurrence($course, now()->addDay()->toDateTimeString(), now()->addDay()->addHour()->toDateTimeString(), ['lms_session_id' => $lms->id]);
        $sessionOcc = $this->occurrence($course, now()->addDays(2)->toDateTimeString(), now()->addDays(2)->addHour()->toDateTimeString(), ['course_session_id' => $session->id]);
        $this->occurrence($workshopCourse, now()->addDay()->toDateTimeString(), now()->addDay()->addHours(2)->toDateTimeString());   // the workshop's one meeting

        Sanctum::actingAs($student);
        $range = '?start_date='.now()->toDateString().'&end_date='.now()->addDays(10)->toDateString();
        $json = $this->getJson("/api/calendar/events{$range}")->assertOk();
        $this->assertNoExternalLink($json->getContent(), 'calendar json');
        $events = collect($json->json('data'))->keyBy('id');

        $event = $events["lms_session_{$lms->id}"];
        $this->assertNull($event['meeting_link']);
        $this->assertFalse($event['can_join']);
        $this->assertSame(ProgramLinks::programUrl($course).'/sessions/'.$occ->code, $event['join_url']);
        $this->assertNull($event['location'], 'a free-text location that is the external link is withheld');
        $this->assertNull($events["course_session_{$session->id}"]['meeting_link']);
        $this->assertSame(ProgramLinks::programUrl($course).'/sessions/'.$sessionOcc->code, $events["course_session_{$session->id}"]['join_url']);
        $this->assertNull($events["workshop_{$workshop->id}"]['meeting_link']);
        $this->assertSame(ProgramLinks::programUrl($workshopCourse), $events["workshop_{$workshop->id}"]['join_url']);
        $this->assertNull($events["program-{$course->id}"]['meeting_link']);

        $ics = $this->get("/api/calendar/export.ics{$range}")->assertOk()->getContent();
        $this->assertNoExternalLink($ics, 'export.ics');
        $this->assertStringContainsString('URL:'.ProgramLinks::programUrl($course).'/sessions/'.$occ->code, $ics);
        $this->assertStringContainsString('LOCATION:'.ProgramLinks::programUrl($course).'/sessions/'.$occ->code, str_replace(['\\,', '\\;'], [',', ';'], $ics));
    }

    // ── reminder mail ────────────────────────────────────────────────────────

    public function test_the_session_reminder_carries_the_emc_page_and_goes_only_to_active_enrollments(): void
    {
        Queue::fake([SendLoggedEmailJob::class]);
        $course = $this->course();
        $active = $this->user('student', ['email' => 'active@example.test']);
        $pending = $this->user('student', ['email' => 'pending@example.test']);
        $cancelled = $this->user('student', ['email' => 'cancelled@example.test']);
        $guestAccount = $this->user('student', ['email' => 'guest@example.test']);
        $this->enroll($active, $course, 'registered');
        $this->enroll($pending, $course, 'pending_payment');
        $this->enroll($cancelled, $course, 'cancelled');
        Registration::withoutEvents(fn () => Registration::query()->create(['course_id' => $course->id, 'full_name' => 'ضيف', 'email' => 'Guest@Example.test', 'phone' => '1', 'status' => 'payment_confirmed']));

        $session = $this->courseSession($course, ['start_at' => now()->addHours(24), 'end_at' => now()->addHours(25)]);
        $occ = $this->occurrence($course, now()->addHours(24)->toDateTimeString(), now()->addHours(25)->toDateTimeString(), ['course_session_id' => $session->id]);

        $this->artisan('emc:send-session-reminders')->assertSuccessful();

        $sent = [];
        Queue::assertPushed(SendLoggedEmailJob::class, function (SendLoggedEmailJob $job) use (&$sent) {
            $sent[$job->toEmail] = $job->mailable->render();

            return true;
        });
        $this->assertEqualsCanonicalizing(['active@example.test', 'guest@example.test'], array_keys($sent), 'only an enrollment that grants access gets a reminder');
        foreach ($sent as $email => $html) {
            $this->assertStringNotContainsString('meet.example.test', $html, $email);
            $this->assertStringContainsString(ProgramLinks::programUrl($course).'/sessions/'.$occ->code, $html, $email);
        }
        $this->assertNotNull($guestAccount->id);
    }

    public function test_the_live_session_reminder_of_a_workshop_carries_the_program_page(): void
    {
        Queue::fake([SendLoggedEmailJob::class]);
        $course = $this->workshop();
        $workshop = Workshop::factory()->create(['course_id' => $course->id]);
        $student = $this->user('student', ['email' => 'w@example.test']);
        $this->enroll($student, $course, 'registered');
        $start = now()->addHour();
        $this->lmsSession(['workshop_id' => $workshop->id, 'course_id' => null, 'session_date' => $start->toDateString(), 'start_time' => $start->format('H:i'), 'end_time' => $start->copy()->addHour()->format('H:i')]);
        $this->occurrence($course, $start->toDateTimeString(), $start->copy()->addHour()->toDateTimeString());   // the workshop's one meeting

        $this->artisan('emc:send-session-reminders')->assertSuccessful();

        Queue::assertPushed(SendLoggedEmailJob::class, function (SendLoggedEmailJob $job) use ($course) {
            $html = $job->mailable->render();
            $this->assertStringNotContainsString('meet.example.test', $html);
            $this->assertStringContainsString(ProgramLinks::programUrl($course), $html);

            return true;
        });
    }

    // ── what has NO EMC join path keeps its link (and is therefore not counted as an EMC join attempt) ──────────

    public function test_an_lms_session_without_a_program_meeting_and_a_class_group_keep_their_link_and_record_no_join_attempt(): void
    {
        $course = $this->course();
        [, $profile] = $this->instructorOf($course);
        $student = $this->user();
        $this->enroll($student, $course);

        // case 1: a live LMS session with no program occurrence (POST .../join cannot resolve it)
        $lms = $this->lmsSession(['course_id' => $course->id, 'instructor_id' => $profile->id]);
        // case 2: a class group the learner is assigned to (a class group never has an occurrence)
        $group = ClassGroup::query()->create(['course_id' => $course->id, 'name' => 'مجموعة ب', 'meeting_link' => self::GROUP_LINK, 'status' => 'active', 'capacity' => 10]);
        ClassGroupStudent::query()->create(['class_group_id' => $group->id, 'user_id' => $student->id, 'status' => 'assigned', 'assigned_at' => now()]);

        Sanctum::actingAs($student);

        foreach (['/api/student/sessions', '/api/student/upcoming-sessions'] as $url) {
            $row = collect($this->getJson($url)->assertOk()->json('data'))->first(fn ($r) => $r['source_type'] === 'lms_session' && $r['id'] === $lms->id);
            $this->assertSame(self::LMS_LINK, $row['meeting_link'], $url);
            $this->assertNull($row['join_url'], "{$url}: no EMC page to send the learner to");
        }
        $this->getJson("/api/student/sessions/{$lms->id}")->assertOk()->assertJsonPath('data.meeting_link', self::LMS_LINK);
        $range = '?start_date='.now()->toDateString().'&end_date='.now()->addDays(10)->toDateString();
        $event = collect($this->getJson("/api/calendar/events{$range}")->assertOk()->json('data'))->firstWhere('id', "lms_session_{$lms->id}");
        $this->assertSame(self::LMS_LINK, $event['meeting_link']);

        $this->getJson("/api/student/courses/{$course->id}/learn")->assertOk()->assertJsonPath('data.class_group.meeting_link', self::GROUP_LINK);
        $this->assertSame(self::GROUP_LINK, $this->getJson('/api/student/dashboard')->json('data.active_courses.0.class_assignment.meeting_link'));

        // a student removed from the class group no longer gets its link
        ClassGroupStudent::query()->where('user_id', $student->id)->update(['status' => 'removed']);
        $this->assertStringNotContainsString('group-room-secret', $this->getJson("/api/student/courses/{$course->id}/learn")->assertOk()->getContent());
        ClassGroupStudent::query()->where('user_id', $student->id)->update(['status' => 'assigned']);

        // opening those links directly goes around EMC: nothing is (or can be) recorded as an EMC join attempt
        $this->assertSame(0, ProgramJoinAttempt::query()->count());

        // the moment the live session gets a program meeting it moves to the EMC path: concealed, and its join IS counted
        CarbonImmutable::setTestNow(CarbonImmutable::parse(now()->addDay()->toDateString().' 08:55:00', 'UTC'));
        $occ = $this->occurrence($course, now()->toDateString().' 09:00:00', now()->toDateString().' 10:00:00', ['lms_session_id' => $lms->id]);
        $this->assertNoExternalLink($this->getJson('/api/student/sessions')->assertOk()->getContent(), 'sessions after the meeting exists');
        $this->postJson("/api/programs/{$course->slug}/sessions/{$occ->code}/join")->assertOk();
        $this->postJson("/api/programs/{$course->slug}/sessions/{$occ->code}/join")->assertOk();
        $this->assertSame(1, ProgramJoinAttempt::query()->where(['occurrence_id' => $occ->id, 'user_id' => $student->id])->count());
        $this->assertSame(2, (int) ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->value('attempts_count'));
    }

    // ── the authorised join path ─────────────────────────────────────────────

    public function test_many_joins_are_one_counted_attempt_and_change_nothing_else(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-10 12:00:00', 'UTC'));
        $course = $this->course();
        $occ = $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00');
        $student = $this->user();
        $reg = $this->enroll($student, $course);
        Sanctum::actingAs($student);

        $before = [
            'registrations' => Registration::query()->orderBy('id')->get()->toArray(),
            'progress' => StudentProgress::query()->count(),
            'certificates' => Certificate::query()->count(),
            'program_attendances' => ProgramAttendance::query()->count(),
            'attendances' => Attendance::query()->count(),
        ];

        foreach (range(1, 5) as $_) {
            $this->postJson("/api/programs/{$course->slug}/sessions/{$occ->code}/join")->assertOk()->assertJsonPath('url', self::COURSE_LINK);
        }

        $rows = ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->get();
        $this->assertCount(1, $rows, 'one row per (meeting, participant)');
        $this->assertSame(5, $rows->first()->attempts_count);
        $this->assertSame($before, [
            'registrations' => Registration::query()->orderBy('id')->get()->toArray(),
            'progress' => StudentProgress::query()->count(),
            'certificates' => Certificate::query()->count(),
            'program_attendances' => ProgramAttendance::query()->count(),
            'attendances' => Attendance::query()->count(),
        ], 'joining touches no registration, progress, certificate or attendance');
        $this->assertSame($reg->status, $reg->fresh()->status);
    }

    public function test_every_refused_join_has_its_code_and_never_contains_the_link(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-10 12:00:00', 'UTC'));
        $course = $this->course(['type' => 'paid', 'is_paid' => true, 'price' => 90, 'finance_approval_status' => 'approved']);
        [$teacher] = $this->instructorOf($course);
        $open = $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00');
        $later = $this->occurrence($course, '2026-09-10 15:00:00', '2026-09-10 16:00:00');
        $past = $this->occurrence($course, '2026-09-10 08:00:00', '2026-09-10 09:00:00');
        $cancelled = $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00', ['status' => 'cancelled']);

        $paid = $this->user();
        $this->enroll($paid, $course, 'payment_confirmed');
        $unpaid = $this->user();
        $this->enroll($unpaid, $course, 'pending_payment');
        // an account created AFTER e-mail verification launched (this test's clock is before the real 2026-10-13 launch, so the launch
        // day is moved before it): no legacy grace (ProgramEmailCheck)
        config(['program_journey.email_verification_required_since' => '2026-09-01']);
        $unverified = $this->user('student', ['email_verified_at' => null]);
        $this->enroll($unverified, $course, 'registered');
        $stranger = $this->user();

        $cases = [
            ['teacher'    => $teacher,    'meeting' => $open,      'status' => 403, 'code' => 'NOT_ENROLLED'],
            ['stranger'   => $stranger,   'meeting' => $open,      'status' => 403, 'code' => 'NOT_ENROLLED'],
            ['unpaid'     => $unpaid,     'meeting' => $open,      'status' => 403, 'code' => 'NOT_ENROLLED'],
            ['unverified' => $unverified, 'meeting' => $open,      'status' => 403, 'code' => 'EMAIL_NOT_VERIFIED'],
            ['early'      => $paid,       'meeting' => $later,     'status' => 409, 'code' => 'NOT_YET_OPEN'],
            ['ended'      => $paid,       'meeting' => $past,      'status' => 409, 'code' => 'ENDED'],
            ['cancelled'  => $paid,       'meeting' => $cancelled, 'status' => 409, 'code' => 'CANCELLED'],
        ];
        foreach ($cases as $case) {
            $name = array_key_first($case);
            Sanctum::actingAs($case[$name]);
            $response = $this->postJson("/api/programs/{$course->slug}/sessions/{$case['meeting']->code}/join")
                ->assertStatus($case['status'])->assertJsonPath('code', $case['code']);
            $this->assertNoExternalLink($response->getContent(), $name);
            $this->assertArrayNotHasKey('url', $response->json());
        }
        $this->assertSame(0, ProgramJoinAttempt::query()->count());

        // the entitled participant is let in, in the window
        Sanctum::actingAs($paid);
        $this->postJson("/api/programs/{$course->slug}/sessions/{$open->code}/join")->assertOk()->assertJsonPath('url', self::COURSE_LINK);
        $this->assertSame(1, ProgramJoinAttempt::query()->count());
    }

    public function test_a_paid_course_has_no_active_enrollment_before_payment(): void
    {
        foreach ([RegistrationStatus::PENDING_PAYMENT->value, 'Pending Payment', RegistrationStatus::CANCELLED->value, RegistrationStatus::NO_SHOW->value] as $status) {
            $this->assertNotContains($status, RegistrationStatus::activeEnrollment(), $status);
        }
        $this->assertContains(RegistrationStatus::REGISTERED->value, RegistrationStatus::activeEnrollment());
    }
}
