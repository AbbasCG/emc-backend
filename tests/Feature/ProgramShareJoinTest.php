<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\ProgramAttendance;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Models\Workshop;
use App\Services\ProgramOccurrenceService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Share + «انضمام» of the program journey: the public share payload and its `action` state machine, the server-side join checks, and the
 * guarantee that the external meeting link leaves the server only from a successful join (and that joining never touches attendance).
 */
class ProgramShareJoinTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/room/secret-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    /** A one-session workshop (decided by CourseDisplay::isOneSession, not by program_type === 'workshop'). */
    private function workshop(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'meeting_link' => self::LINK, 'capacity' => 20, 'registration_open' => true,
        ], $over)));
    }

    private function course(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'course', 'capacity' => 20, 'registration_open' => true,
        ], $over)));
    }

    private function occurrence(Course $course, string $starts = '2026-09-10 12:30:00', string $ends = '2026-09-10 14:00:00', array $over = []): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create(array_merge([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(),
            'sequence' => (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1,
            'starts_at' => $starts, 'ends_at' => $ends, 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ], $over));
    }

    private function user(array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    private function enroll(User $user, Course $course, string $status = 'registered'): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email,
            'phone' => '0500000000', 'status' => $status,
        ]));
    }

    private function instructorOf(Course $course): User
    {
        $user = User::factory()->create(['role' => 'instructor', 'is_active' => true, 'email_verified_at' => now()->subDay()]);
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());

        return $user;
    }

    private function share(Course $course, ?string $code = null): \Illuminate\Testing\TestResponse
    {
        return $this->getJson("/api/programs/{$course->slug}".($code ? "/sessions/{$code}" : '').'/share');
    }

    private function assertNoLink(string $json, bool $keysToo = true): void
    {
        $this->assertStringNotContainsString('meet.example.test', $json);
        $this->assertStringNotContainsString('secret-123', $json);
        if ($keysToo) {
            $this->assertStringNotContainsString('meeting_link', $json);
            $this->assertStringNotContainsString('meeting_url', $json);
        }
    }

    // ── share payload ────────────────────────────────────────────────────────

    public function test_a_visitor_gets_the_exact_share_payload_and_the_link_is_nowhere_in_it(): void
    {
        $course = $this->workshop(['title' => 'ورشة المشاركة', 'price' => 0]);
        $occ = $this->occurrence($course);

        $response = $this->share($course)->assertOk();
        $response->assertHeader('Cache-Control');
        $response->assertJsonStructure([
            'program' => ['id', 'slug', 'kind', 'title', 'cover_url', 'excerpt', 'instructor_name', 'is_free', 'price', 'currency'],
            'occurrences' => [['id', 'code', 'sequence', 'title', 'starts_at_utc', 'ends_at_utc', 'schedule_timezone', 'starts_at_nl', 'ends_at_nl', 'status', 'revision']],
            'focus_code',
            'viewer' => ['authenticated', 'timezone', 'registration_status', 'needs_timezone'],
            'action' => ['type', 'label_ar', 'reason_ar', 'href', 'opens_at'],
            'registration' => ['is_open', 'seats_left'],
            'links' => ['share_url', 'session_url'],
        ]);
        $response->assertJsonPath('program.kind', 'workshop')
            ->assertJsonPath('program.slug', $course->slug)
            ->assertJsonPath('program.is_free', true)
            ->assertJsonPath('focus_code', $occ->code)
            ->assertJsonPath('viewer.authenticated', false)
            ->assertJsonPath('viewer.needs_timezone', false)
            ->assertJsonPath('action.type', 'login')
            ->assertJsonPath('registration.is_open', true)
            ->assertJsonPath('registration.seats_left', 20)
            ->assertJsonPath('links.share_url', rtrim(config('program_journey.frontend_url'), '/').'/programs/'.$course->slug)
            ->assertJsonPath('links.session_url', rtrim(config('program_journey.frontend_url'), '/').'/programs/'.$course->slug.'/sessions/'.$occ->code);

        $this->assertNoLink($response->getContent());
    }

    public function test_a_one_session_workshop_is_resolved_by_its_course_slug_whatever_its_program_type_spelling(): void
    {
        // «workshop_one_session» / a one-session session_format are one-session too: never compared as program_type === 'workshop'
        $a = $this->workshop(['program_type' => 'workshop_one_session', 'session_format' => null]);
        $b = $this->workshop(['program_type' => 'workshop', 'session_format' => 'ورشة / لقاء واحد']);
        $c = $this->workshop(['program_type' => 'workshop', 'session_format' => 'online']);   // a multi-meeting «workshop»: a course here
        foreach ([$a, $b, $c] as $course) {
            $this->occurrence($course);
        }

        $this->share($a)->assertOk()->assertJsonPath('program.kind', 'workshop');
        $this->share($b)->assertOk()->assertJsonPath('program.kind', 'workshop');
        $this->share($c)->assertOk()->assertJsonPath('program.kind', 'course')->assertJsonPath('focus_code', null);
    }

    public function test_a_course_session_url_focuses_that_meeting_and_a_foreign_code_is_a_404(): void
    {
        $course = $this->course();
        $first = $this->occurrence($course, '2026-09-11 10:00:00', '2026-09-11 11:00:00');
        $second = $this->occurrence($course, '2026-09-18 10:00:00', '2026-09-18 11:00:00');
        $other = $this->course();
        $foreign = $this->occurrence($other);

        $this->share($course)->assertOk()->assertJsonPath('program.kind', 'course')->assertJsonPath('focus_code', null)->assertJsonCount(2, 'occurrences')->assertJsonPath('links.session_url', null);
        $this->share($course, $second->code)->assertOk()->assertJsonPath('focus_code', $second->code)
            ->assertJsonPath('links.session_url', rtrim(config('program_journey.frontend_url'), '/').'/programs/'.$course->slug.'/sessions/'.$second->code);
        $this->share($course, $foreign->code)->assertNotFound();
        $this->share($course, 'nope')->assertNotFound();
        $this->assertNotNull($first);
    }

    public function test_unpublished_or_finance_unapproved_programs_are_a_404_for_visitors_and_a_preview_for_programs_staff(): void
    {
        $draft = $this->workshop(['status' => 'draft']);
        $unapproved = $this->workshop(['type' => 'paid', 'is_paid' => true, 'price' => 50, 'finance_approval_status' => 'pending']);
        foreach ([$draft, $unapproved] as $course) {
            $this->occurrence($course);
            $this->share($course)->assertNotFound();
        }

        $student = $this->user();
        Sanctum::actingAs($student);
        $this->share($draft)->assertNotFound();

        $manager = $this->user(['role' => 'programs_manager']);
        Sanctum::actingAs($manager);
        $this->share($draft)->assertOk()->assertJsonPath('action.type', 'unavailable');
        $this->share($unapproved)->assertOk()->assertJsonPath('action.type', 'unavailable');
        $this->postJson("/api/programs/{$draft->slug}/join")->assertNotFound();   // a preview never joins
    }

    public function test_a_program_without_a_schedule_is_unavailable(): void
    {
        $course = $this->workshop();

        $this->share($course)->assertOk()->assertJsonPath('action.type', 'unavailable')->assertJsonPath('occurrences', []);
    }

    // ── the action state machine ─────────────────────────────────────────────

    public function test_an_unverified_account_is_asked_to_verify_its_email(): void
    {
        $course = $this->workshop();
        $this->occurrence($course);
        // an account created AFTER e-mail verification launched (this test's clock is before the real 2026-10-13 launch, so the launch
        // day is moved before it): no legacy grace (ProgramEmailCheck)
        config(['program_journey.email_verification_required_since' => '2026-09-01']);
        Sanctum::actingAs($this->user(['email_verified_at' => null]));

        $this->share($course)->assertOk()->assertJsonPath('action.type', 'verify_email')->assertJsonPath('viewer.authenticated', true);
    }

    public function test_a_verified_account_that_is_not_enrolled_is_offered_registration_or_told_it_is_closed(): void
    {
        $course = $this->workshop(['capacity' => 2]);
        $this->occurrence($course);
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->share($course)->assertOk()->assertJsonPath('action.type', 'register')->assertJsonPath('registration.is_open', true)->assertJsonPath('registration.seats_left', 2)->assertJsonPath('viewer.registration_status', null);

        // one seat taken, one left
        $this->enroll($this->user(), $course);
        $this->share($course)->assertJsonPath('registration.seats_left', 1)->assertJsonPath('action.type', 'register');

        // full
        $this->enroll($this->user(), $course);
        $this->share($course)->assertJsonPath('action.type', 'closed')->assertJsonPath('registration.is_open', false)->assertJsonPath('registration.seats_left', 0);

        // the switch is off
        $closed = $this->workshop(['registration_open' => false]);
        $this->occurrence($closed);
        $this->share($closed)->assertJsonPath('action.type', 'closed')->assertJsonPath('registration.is_open', false);
    }

    public function test_paid_pending_is_asked_to_pay_and_paid_active_is_let_in(): void
    {
        $course = $this->workshop(['type' => 'paid', 'is_paid' => true, 'price' => 80, 'currency' => 'EUR', 'finance_approval_status' => 'approved']);
        $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00');   // starts in 5 minutes: inside the window

        $pending = $this->user();
        $this->enroll($pending, $course, 'pending_payment');
        Sanctum::actingAs($pending);
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'pay')->assertJsonPath('viewer.registration_status', 'pending_payment')
            ->assertJsonPath('program.is_free', false)->assertJsonPath('program.price', 80)->assertJsonPath('program.currency', 'EUR');
        $this->postJson("/api/programs/{$course->slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');

        $paid = $this->user();
        $this->enroll($paid, $course, 'payment_confirmed');
        Sanctum::actingAs($paid);
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'join');
        $this->postJson("/api/programs/{$course->slug}/join")->assertOk()->assertJsonPath('url', self::LINK);
    }

    public function test_a_payment_under_review_waits_and_is_never_asked_to_pay_twice(): void
    {
        $course = $this->workshop(['type' => 'paid', 'is_paid' => true, 'price' => 80, 'finance_approval_status' => 'approved']);
        $this->occurrence($course);
        $user = $this->user();
        $registration = $this->enroll($user, $course, 'pending_payment');
        $payment = \App\Models\Payment::factory()->create(['registration_id' => $registration->id]);
        \App\Models\PaymentReconciliation::query()->create([
            'payment_id' => $payment->id, 'registration_id' => $registration->id, 'user_id' => $user->id, 'course_id' => $course->id,
            'reason' => \App\Models\PaymentReconciliation::REASON_INSTRUCTOR_CONFLICT, 'status' => \App\Models\PaymentReconciliation::STATUS_OPEN,
        ]);
        Sanctum::actingAs($user);

        $this->share($course)->assertOk()->assertJsonPath('action.type', 'wait');
    }

    public function test_the_wait_then_join_window_follows_the_configured_minutes(): void
    {
        $course = $this->workshop();
        $occ = $this->occurrence($course, '2026-09-10 12:30:00', '2026-09-10 14:00:00');   // now = 12:00 UTC: opens 12:20
        $user = $this->user();
        $this->enroll($user, $course);
        Sanctum::actingAs($user);

        $this->share($course)->assertOk()->assertJsonPath('action.type', 'wait')->assertJsonPath('action.opens_at', '2026-09-10T12:20:00Z');

        CarbonImmutable::setTestNow('2026-09-10 12:19:59');
        $this->share($course)->assertJsonPath('action.type', 'wait');
        $this->postJson("/api/programs/{$course->slug}/join")->assertStatus(409)->assertJsonPath('code', 'NOT_YET_OPEN')->assertJsonPath('opens_at', '2026-09-10T12:20:00Z');

        CarbonImmutable::setTestNow('2026-09-10 12:20:00');
        $this->share($course)->assertJsonPath('action.type', 'join');

        config(['program_journey.join_opens_minutes_before' => 30]);
        CarbonImmutable::setTestNow('2026-09-10 12:00:00');
        $this->share($course)->assertJsonPath('action.type', 'join');

        CarbonImmutable::setTestNow('2026-09-10 14:00:01');
        $this->share($course)->assertJsonPath('action.type', 'ended')->assertJsonPath('action.opens_at', null);
        $this->postJson("/api/programs/{$course->slug}/join")->assertStatus(409)->assertJsonPath('code', 'ENDED');
        $this->assertSame(0, ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->count());
    }

    public function test_an_enrolled_participant_waits_when_no_link_was_added_and_cannot_join(): void
    {
        $course = $this->workshop(['meeting_link' => null]);
        $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00');
        $user = $this->user();
        $this->enroll($user, $course);
        Sanctum::actingAs($user);

        $this->share($course)->assertOk()->assertJsonPath('action.type', 'wait')->assertJsonPath('action.opens_at', null);
        $this->postJson("/api/programs/{$course->slug}/join")->assertStatus(409)->assertJsonPath('code', 'NO_LINK');

        // a link that is not http(s) is no link
        Course::withoutEvents(fn () => $course->forceFill(['meeting_link' => 'javascript:alert(1)'])->save());
        $this->postJson("/api/programs/{$course->slug}/join")->assertStatus(409)->assertJsonPath('code', 'NO_LINK');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
    }

    public function test_cancelled_and_ended_meetings_are_terminal(): void
    {
        $course = $this->course();
        $cancelled = $this->occurrence($course, '2026-09-10 12:30:00', '2026-09-10 14:00:00', ['status' => 'cancelled']);
        $live = $this->occurrence($course, '2026-09-17 10:00:00', '2026-09-17 11:00:00');
        $past = $this->occurrence($course, '2026-09-01 10:00:00', '2026-09-01 11:00:00');
        $user = $this->user();
        $this->enroll($user, $course);
        Sanctum::actingAs($user);

        $this->share($course, $cancelled->code)->assertOk()->assertJsonPath('action.type', 'cancelled');
        $this->share($course, $past->code)->assertOk()->assertJsonPath('action.type', 'ended');
        $this->share($course, $live->code)->assertOk()->assertJsonPath('action.type', 'wait');
        // the program-level page is about the next live meeting, not the cancelled or the past one
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'wait')->assertJsonPath('action.opens_at', '2026-09-17T09:50:00Z');

        $this->postJson("/api/programs/{$course->slug}/sessions/{$cancelled->code}/join")->assertStatus(409)->assertJsonPath('code', 'CANCELLED');
        $this->postJson("/api/programs/{$course->slug}/sessions/{$past->code}/join")->assertStatus(409)->assertJsonPath('code', 'ENDED');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());

        // every meeting cancelled / every meeting over
        $onlyCancelled = $this->workshop();
        $this->occurrence($onlyCancelled, '2026-09-12 10:00:00', '2026-09-12 11:00:00', ['status' => 'cancelled']);
        $this->share($onlyCancelled)->assertJsonPath('action.type', 'cancelled');
        $allOver = $this->course();
        $this->occurrence($allOver, '2026-09-01 10:00:00', '2026-09-01 11:00:00');
        $this->share($allOver)->assertJsonPath('action.type', 'ended');
    }

    public function test_the_viewer_without_a_saved_timezone_needs_one(): void
    {
        $course = $this->workshop();
        $this->occurrence($course);

        $user = $this->user(['timezone' => null]);
        Sanctum::actingAs($user);
        $this->share($course)->assertJsonPath('viewer.needs_timezone', true)->assertJsonPath('viewer.timezone', null);

        $withZone = $this->user(['timezone' => 'Asia/Riyadh']);
        Sanctum::actingAs($withZone);
        $this->share($course)->assertJsonPath('viewer.needs_timezone', false)->assertJsonPath('viewer.timezone', 'Asia/Riyadh');
    }

    // ── learner guard ────────────────────────────────────────────────────────

    public function test_the_instructor_of_that_course_cannot_take_part_but_another_instructor_can(): void
    {
        $course = $this->workshop();
        $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00');
        $teacher = $this->instructorOf($course);
        $this->enroll($teacher, $course);   // even a stale active enrollment gives him nothing
        Sanctum::actingAs($teacher);

        $this->share($course)->assertOk()->assertJsonPath('action.type', 'unavailable');
        $this->postJson("/api/programs/{$course->slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());

        $otherCourse = $this->course();
        $colleague = $this->instructorOf($otherCourse);
        $this->enroll($colleague, $course);
        Sanctum::actingAs($colleague);
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'join');
        $this->postJson("/api/programs/{$course->slug}/join")->assertOk()->assertJsonPath('url', self::LINK);
    }

    // ── join ─────────────────────────────────────────────────────────────────

    public function test_join_returns_the_link_records_one_attempt_per_participant_and_a_workshop_join_is_its_attendance_once(): void
    {
        $course = $this->workshop();
        $occ = $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00');
        $a = $this->user();
        $b = $this->user();
        $this->enroll($a, $course);
        $this->enroll($b, $course);

        Sanctum::actingAs($a);
        $this->postJson("/api/programs/{$course->slug}/join")->assertOk()->assertJsonPath('success', true)->assertJsonPath('url', self::LINK);
        $first = ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->where('user_id', $a->id)->firstOrFail();
        $this->assertSame(1, $first->attempts_count);
        $this->assertSame($first->first_attempt_at->toIso8601String(), $first->last_attempt_at->toIso8601String());

        CarbonImmutable::setTestNow('2026-09-10 12:07:30');
        $this->postJson("/api/programs/{$course->slug}/sessions/{$occ->code}/join")->assertOk()->assertJsonPath('url', self::LINK);
        $this->postJson("/api/programs/{$course->slug}/join")->assertOk();

        $rows = ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->where('user_id', $a->id)->get();
        $this->assertCount(1, $rows, 'however many clicks, ONE attempt per participant per meeting');
        $this->assertSame(3, $rows->first()->attempts_count);
        $this->assertSame('2026-09-10 12:00:00', $rows->first()->first_attempt_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-10 12:07:30', $rows->first()->last_attempt_at->format('Y-m-d H:i:s'));

        Sanctum::actingAs($b);
        $this->postJson("/api/programs/{$course->slug}/join")->assertOk();
        $this->assertSame(2, ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->count());

        // round 4 (decision 1): a WORKSHOP's accepted join is its attendance: present, source emc, at the FIRST accepted join, once
        $this->assertSame(2, ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('status', 'present')->where('source', 'emc')->whereNull('confirmed_by')->count());
        $this->assertSame('2026-09-10 12:00:00', ProgramAttendance::query()->where('user_id', $a->id)->firstOrFail()->confirmed_at->format('Y-m-d H:i:s'), 'later joins change nothing');
        $this->assertSame(0, Attendance::query()->count());
    }

    public function test_join_checks_run_in_order_and_refuse_everyone_who_is_not_entitled(): void
    {
        $course = $this->workshop();
        $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 14:00:00');

        $this->postJson("/api/programs/{$course->slug}/join")->assertUnauthorized();

        // an account created AFTER e-mail verification launched (this test's clock is before the real 2026-10-13 launch, so the launch
        // day is moved before it): no legacy grace (ProgramEmailCheck)
        config(['program_journey.email_verification_required_since' => '2026-09-01']);
        $unverified = $this->user(['email_verified_at' => null]);
        $this->enroll($unverified, $course);
        Sanctum::actingAs($unverified);
        $this->postJson("/api/programs/{$course->slug}/join")->assertForbidden()->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');

        Sanctum::actingAs($this->user());
        $this->postJson("/api/programs/{$course->slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');

        $cancelledReg = $this->user();
        $this->enroll($cancelledReg, $course, 'cancelled');
        Sanctum::actingAs($cancelledReg);
        $this->postJson("/api/programs/{$course->slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');

        $this->assertSame(0, ProgramJoinAttempt::query()->count());
    }

    public function test_a_course_join_needs_the_meeting_and_uses_the_meeting_s_own_link(): void
    {
        $course = $this->course(['meeting_link' => 'https://meet.example.test/course-room-secret-123']);
        $withOwnLink = $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 13:00:00');
        $plain = $this->occurrence($course, '2026-09-10 12:06:00', '2026-09-10 13:00:00');
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'اللقاء الأول', 'meeting_link' => 'https://meet.example.test/session-room-secret-123', 'status' => 'scheduled']);
        $withOwnLink->forceFill(['course_session_id' => $session->id])->save();
        $user = $this->user();
        $this->enroll($user, $course);
        Sanctum::actingAs($user);

        $this->postJson("/api/programs/{$course->slug}/join")->assertStatus(422)->assertJsonPath('code', 'SESSION_REQUIRED');
        $this->postJson("/api/programs/{$course->slug}/sessions/{$withOwnLink->code}/join")->assertOk()->assertJsonPath('url', 'https://meet.example.test/session-room-secret-123');
        $this->postJson("/api/programs/{$course->slug}/sessions/{$plain->code}/join")->assertOk()->assertJsonPath('url', 'https://meet.example.test/course-room-secret-123');
        $this->assertSame(2, ProgramJoinAttempt::query()->where('user_id', $user->id)->count());
    }

    public function test_a_hidden_meeting_and_another_class_s_meeting_stay_closed_to_an_enrolled_participant(): void
    {
        $course = $this->course(['meeting_link' => 'https://meet.example.test/course-room-secret-123']);
        $user = $this->user();
        $this->enroll($user, $course);

        $hidden = $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 13:00:00');
        $hidden->forceFill(['course_session_id' => CourseSession::query()->create(['course_id' => $course->id, 'title' => 'مخفي', 'status' => 'scheduled', 'is_visible' => false])->id])->save();

        $groupOwner = $this->user();
        $group = \App\Models\ClassGroup::create(['course_id' => $course->id, 'level_code' => 'B1', 'name' => 'B1', 'capacity' => 10, 'status' => 'active']);
        \App\Models\ClassGroupStudent::query()->create(['class_group_id' => $group->id, 'user_id' => $groupOwner->id, 'status' => 'assigned']);
        $classed = $this->occurrence($course, '2026-09-10 12:06:00', '2026-09-10 13:00:00');
        $classed->forceFill(['course_session_id' => CourseSession::query()->create(['course_id' => $course->id, 'title' => 'صف', 'status' => 'scheduled', 'class_group_id' => $group->id])->id])->save();

        Sanctum::actingAs($user);
        $this->postJson("/api/programs/{$course->slug}/sessions/{$hidden->code}/join")->assertNotFound()->assertJsonPath('code', 'NOT_AVAILABLE');
        $this->postJson("/api/programs/{$course->slug}/sessions/{$classed->code}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());

        Sanctum::actingAs($groupOwner);
        $this->enroll($groupOwner, $course);
        $this->postJson("/api/programs/{$course->slug}/sessions/{$classed->code}/join")->assertOk();
    }

    public function test_a_meeting_of_another_program_is_not_joinable_through_this_one(): void
    {
        $mine = $this->course();
        $this->occurrence($mine);
        $other = $this->course(['meeting_link' => self::LINK]);
        $foreign = $this->occurrence($other, '2026-09-10 12:05:00', '2026-09-10 14:00:00');
        $user = $this->user();
        $this->enroll($user, $mine);
        $this->enroll($user, $other);
        Sanctum::actingAs($user);

        $this->postJson("/api/programs/{$mine->slug}/sessions/{$foreign->code}/join")->assertNotFound();
        $this->postJson("/api/programs/{$mine->slug}/sessions/{$foreign->code}/join")->assertJsonMissing(['url' => self::LINK]);
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
    }

    // ── no raw link in any public payload ────────────────────────────────────

    public function test_no_public_payload_of_a_workshop_with_a_link_contains_the_link(): void
    {
        $course = $this->workshop(['program_type' => 'workshop', 'session_format' => 'workshop_single_session', 'location_type' => 'online']);
        $this->occurrence($course);
        Workshop::query()->create([
            'course_id' => $course->id, 'title' => 'ورشة قديمة', 'slug' => 'legacy-'.$course->slug, 'description' => 'x', 'status' => 'published',
            'start_date' => '2026-09-20', 'start_time' => '10:00:00', 'end_date' => '2026-09-20', 'end_time' => '12:00:00',
            'location_type' => 'online', 'meeting_link' => self::LINK, 'registration_open' => true, 'sort_order' => 0,
        ]);

        foreach (['/api/workshops', "/api/workshops/{$course->slug}", '/api/programs', '/api/programs?type=workshop', "/api/programs/{$course->slug}/share"] as $url) {
            $response = $this->getJson($url);
            $this->assertSame(200, $response->status(), "{$url} answered {$response->status()}");
            $this->assertNoLink($response->getContent());
        }

        // the generic course resource still carries a (null for a visitor) `meeting_link` key: its VALUE must never be the link
        $this->assertNoLink($this->getJson("/api/courses/{$course->slug}")->assertOk()->getContent(), keysToo: false);

        // and signed in as a plain visitor of the account kind
        Sanctum::actingAs($this->user());
        foreach (['/api/workshops', "/api/workshops/{$course->slug}", '/api/programs?type=workshop', "/api/programs/{$course->slug}/share"] as $url) {
            $this->assertNoLink($this->getJson($url)->getContent());
        }
    }

    // ── publication statuses and ended programs ──────────────────────────────

    public static function publishedStatuses(): array
    {
        return ['published' => ['published'], 'active (legacy route)' => ['active']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publishedStatuses')]
    public function test_a_program_published_under_either_status_has_a_share_page(string $status): void
    {
        $course = $this->workshop(['status' => $status]);
        $this->occurrence($course);

        $this->share($course)->assertOk()->assertJsonPath('action.type', 'login');

        $user = $this->user();
        $this->enroll($user, $course);
        Sanctum::actingAs($user);
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'wait');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publishedStatuses')]
    public function test_an_ended_program_keeps_its_page_for_visitors_and_participants_while_joining_stays_closed(string $status): void
    {
        $course = $this->workshop(['status' => $status]);
        $past   = $this->occurrence($course, '2026-09-01 10:00:00', '2026-09-01 11:00:00');

        // a visitor: the page answers 200 (never 404) with the program and its (past) meeting, the action says it ended
        $this->share($course)->assertOk()->assertJsonPath('program.slug', $course->slug)->assertJsonPath('action.type', 'ended')
            ->assertJsonPath('occurrences.0.code', $past->code);
        $this->share($course, $past->code)->assertOk()->assertJsonPath('action.type', 'ended');

        // a participant
        $user = $this->user();
        $this->enroll($user, $course);
        Sanctum::actingAs($user);
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'ended')->assertJsonPath('viewer.registration_status', 'registered');
        $this->share($course, $past->code)->assertOk()->assertJsonPath('action.type', 'ended');

        // joining is closed after the last meeting ended, and nothing is recorded
        $this->postJson("/api/programs/{$course->slug}/join")->assertStatus(409)->assertJsonPath('code', 'ENDED');
        $this->postJson("/api/programs/{$course->slug}/sessions/{$past->code}/join")->assertStatus(409)->assertJsonPath('code', 'ENDED');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
    }

    public function test_an_unpublished_or_cancelled_status_is_still_not_public(): void
    {
        foreach (['draft', 'archived', 'cancelled'] as $status) {
            $course = $this->workshop(['status' => $status]);
            $this->occurrence($course, '2026-09-01 10:00:00', '2026-09-01 11:00:00');
            $this->share($course)->assertNotFound();
        }
    }
}
