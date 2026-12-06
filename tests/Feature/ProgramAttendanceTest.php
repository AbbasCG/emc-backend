<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceLock;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\LmsSession;
use App\Models\Permission;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Models\UserPermissionAssignment;
use App\Models\Workshop;
use App\Services\ProgramAttendanceService;
use App\Services\ProgramOccurrenceService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Confirmed attendance of a program meeting: the roster with its three distinct groups, confirming, approving, and WHO may do it
 * (a one-session workshop: programs managers only, even its own instructor is refused on every route, the legacy ones included;
 * a course: its assigned instructor + managers).
 */
class ProgramAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function workshop(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
        ], $over)));
    }

    private function course(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge(['status' => 'published', 'program_type' => 'course'], $over)));
    }

    private function occurrence(Course $course, array $over = []): ProgramOccurrence
    {
        $seq = (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1;

        return ProgramOccurrence::query()->create(array_merge([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(), 'sequence' => $seq,
            'starts_at' => now()->subHour()->format('Y-m-d H:i:s'), 'ends_at' => now()->addHour()->format('Y-m-d H:i:s'),
            'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ], $over));
    }

    private function user(string $role = 'student'): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()]);
    }

    private function enroll(User $user, Course $course, string $status = 'registered'): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => $status,
        ]));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(?Course $teaches = null): array
    {
        $user = $this->user('instructor');
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        if ($teaches) {
            Course::withoutEvents(fn () => $teaches->forceFill(['instructor_id' => $profile->id])->save());
        }

        return [$user, $profile];
    }

    private function url(string $surface, Course $course, ProgramOccurrence $occurrence, string $tail = 'attendance'): string
    {
        return "/api/{$surface}/programs/{$course->id}/occurrences/{$occurrence->id}/{$tail}";
    }

    private function joined(ProgramOccurrence $occ, User $user, int $count = 1): void
    {
        ProgramJoinAttempt::query()->create(['occurrence_id' => $occ->id, 'user_id' => $user->id, 'first_attempt_at' => now()->subMinutes(30), 'last_attempt_at' => now()->subMinutes(5), 'attempts_count' => $count]);
    }

    private function saveRows(string $surface, Course $course, ProgramOccurrence $occ, array $rows): \Illuminate\Testing\TestResponse
    {
        return $this->putJson($this->url($surface, $course, $occ), ['rows' => $rows]);
    }

    // ── workshop: the programs team only ─────────────────────────────────────

    public function test_a_manager_sees_three_distinct_groups_for_a_workshop(): void
    {
        $course = $this->workshop();
        $occ = $this->occurrence($course);
        [$joinedOnly, $directOnly, $both, $pending, $cancelled] = [$this->user(), $this->user(), $this->user(), $this->user(), $this->user()];
        $this->enroll($joinedOnly, $course);
        $this->enroll($directOnly, $course, 'payment_confirmed');
        $this->enroll($both, $course);
        $this->enroll($pending, $course, 'pending_payment');
        $this->enroll($cancelled, $course, 'cancelled');
        Registration::withoutEvents(fn () => Registration::query()->create(['course_id' => $course->id, 'full_name' => 'ضيف بلا حساب', 'email' => 'guest@example.test', 'phone' => '1', 'status' => 'registered']));

        $this->joined($occ, $joinedOnly, 3);
        $this->joined($occ, $both);
        $manager = $this->user('programs_manager');
        ProgramAttendance::query()->create(['occurrence_id' => $occ->id, 'user_id' => $directOnly->id, 'status' => 'present', 'source' => 'direct', 'confirmed_by' => $manager->id, 'confirmed_at' => now()]);
        ProgramAttendance::query()->create(['occurrence_id' => $occ->id, 'user_id' => $both->id, 'status' => 'late', 'source' => 'sheet', 'confirmed_by' => $manager->id, 'confirmed_at' => now()]);

        Sanctum::actingAs($manager);
        $body = $this->getJson($this->url('admin', $course, $occ))->assertOk()->json();

        $this->assertSame($occ->id, $body['occurrence']['id']);
        $this->assertSame('draft', $body['sheet']['status']);
        $ids = fn (string $g) => collect($body['groups'][$g])->pluck('user_id')->filter()->sort()->values()->all();
        $this->assertSame(collect([$joinedOnly->id, $directOnly->id, $both->id])->sort()->values()->all(), $ids('registered'));
        $this->assertSame(collect([$joinedOnly->id, $both->id])->sort()->values()->all(), $ids('tried_join'));
        $this->assertSame(collect([$directOnly->id, $both->id])->sort()->values()->all(), $ids('confirmed'));
        // round 4 adds keys to the summary (present / absent / unmarked / not_joined): the three original counts are unchanged
        $this->assertSame(['registered' => 4, 'tried_join' => 2, 'confirmed' => 2], array_intersect_key($body['summary'], array_flip(['registered', 'tried_join', 'confirmed'])));   // 4 = the guest too
        $this->assertSame(2, $body['summary']['present']);
        $this->assertSame(1, $body['summary']['not_joined'], 'the registered account that did not attend (the guest has no account)');
        $this->assertSame('auto', $body['mode']);
        $this->assertSame('workshop', $body['kind']);
        $this->assertFalse($body['can_edit']);
        $this->assertSame('live', $body['meeting_state']);

        $rows = collect($body['rows'])->keyBy('key');
        $guest = $rows->first(fn ($r) => $r['user_id'] === null);
        $this->assertTrue($guest['read_only']);
        $this->assertSame('ضيف بلا حساب', $guest['name']);
        $this->assertNull($guest['join_attempt']);
        $this->assertNull($guest['attendance']);
        $this->assertNull($rows->get('u'.$pending->id), 'a payment still pending is not registered');
        $this->assertNull($rows->get('u'.$cancelled->id));

        // «tried to join» is not attendance
        $this->assertSame(3, $rows->get('u'.$joinedOnly->id)['join_attempt']['count']);
        $this->assertNull($rows->get('u'.$joinedOnly->id)['attendance']);
        $this->assertSame('late', $rows->get('u'.$both->id)['attendance']['status']);
        $this->assertSame($manager->id, $rows->get('u'.$both->id)['attendance']['confirmed_by']['id']);
        $this->assertSame('direct', $rows->get('u'.$directOnly->id)['attendance']['source']);
    }

    public function test_a_manager_reads_a_workshop_sheet_but_never_writes_or_approves_it(): void
    {
        // round 4 (decision 1): a workshop's attendance is recorded by the accepted join; the sheet is read-only for everybody
        $course = $this->workshop();
        $occ = $this->occurrence($course);
        [$a, $b] = [$this->user(), $this->user()];
        foreach ([$a, $b] as $u) {
            $this->enroll($u, $course);
        }
        foreach ([$this->user('programs_manager'), $this->user('admin')] as $manager) {
            Sanctum::actingAs($manager);
            $this->getJson($this->url('admin', $course, $occ))->assertOk()
                ->assertJsonPath('mode', 'auto')->assertJsonPath('can_edit', false)->assertJsonPath('can_save', false)
                ->assertJsonPath('sheet.confirmed', false)->assertJsonPath('sheet.awaiting_save', false);
            $this->saveRows('admin', $course, $occ, [['user_id' => $a->id, 'status' => 'present'], ['user_id' => $b->id, 'status' => 'absent']])
                ->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
            $this->postJson($this->url('admin', $course, $occ, 'attendance/approve'))->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
        }
        $this->assertSame(0, ProgramAttendance::query()->count());
        $this->assertSame(0, ProgramAttendanceSheet::query()->where('status', ProgramAttendanceSheet::APPROVED)->count());
    }

    public function test_the_workshop_s_own_instructor_is_refused_on_every_attendance_route(): void
    {
        $course = $this->workshop();
        $occ = $this->occurrence($course);
        $student = $this->user();
        $this->enroll($student, $course);
        [$teacher] = $this->instructor($course);
        Sanctum::actingAs($teacher);

        $this->getJson($this->url('instructor', $course, $occ))->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->saveRows('instructor', $course, $occ, [['user_id' => $student->id, 'status' => 'present']])->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');

        // the admin surface is the managers' only
        $this->getJson($this->url('admin', $course, $occ))->assertForbidden();
        $this->saveRows('admin', $course, $occ, [['user_id' => $student->id, 'status' => 'present']])->assertForbidden();
        $this->postJson($this->url('admin', $course, $occ, 'attendance/approve'))->assertForbidden();

        $this->assertSame(0, ProgramAttendance::query()->count());
        $this->assertSame(0, ProgramAttendanceSheet::query()->count());
        $this->assertSame(0, Attendance::query()->count());

        // an unrelated instructor and a student get nothing either
        [$stranger] = $this->instructor();
        Sanctum::actingAs($stranger);
        $this->getJson($this->url('instructor', $course, $occ))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        Sanctum::actingAs($student);
        $this->getJson($this->url('instructor', $course, $occ))->assertForbidden();
        $this->getJson($this->url('admin', $course, $occ))->assertForbidden();
    }

    public function test_the_legacy_instructor_attendance_routes_refuse_a_workshop_s_instructor_but_not_the_admin(): void
    {
        $course = $this->workshop();
        $student = $this->user();
        $this->enroll($student, $course);
        [$teacher, $profile] = $this->instructor($course);

        $session = LmsSession::query()->create([
            'course_id' => $course->id, 'instructor_id' => $profile->id, 'title' => 'جلسة الورشة', 'session_date' => now()->toDateString(),
            'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled',
        ]);
        // a session that only reaches the workshop course through the legacy Workshop row
        $legacyWorkshop = Workshop::factory()->create(['course_id' => $course->id, 'instructor_id' => $profile->id]);
        $viaWorkshop = LmsSession::query()->create([
            'workshop_id' => $legacyWorkshop->id, 'instructor_id' => $profile->id, 'title' => 'جلسة عبر الورشة', 'session_date' => now()->toDateString(),
            'start_time' => '12:00', 'end_time' => '13:00', 'status' => 'scheduled',
        ]);
        Attendance::query()->create(['session_id' => $session->id, 'user_id' => $student->id, 'status' => 'present']);

        // a regular course of the same instructor stays fully usable
        $regular = $this->course();
        Course::withoutEvents(fn () => $regular->forceFill(['instructor_id' => $profile->id])->save());
        $regularStudent = $this->user();
        $this->enroll($regularStudent, $regular);
        $regularSession = LmsSession::query()->create([
            'course_id' => $regular->id, 'instructor_id' => $profile->id, 'title' => 'جلسة الدورة', 'session_date' => now()->toDateString(),
            'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled',
        ]);
        Attendance::query()->create(['session_id' => $regularSession->id, 'user_id' => $regularStudent->id, 'status' => 'present']);

        Sanctum::actingAs($teacher);
        foreach ([$session, $viaWorkshop] as $s) {
            $this->getJson("/api/instructor/attendance/{$s->id}")->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
            $this->putJson("/api/instructor/attendance/{$s->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'present']]])
                ->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        }
        $this->assertSame(1, Attendance::query()->where('session_id', $session->id)->count(), 'nothing was written');
        $this->assertDatabaseMissing('attendances', ['session_id' => $viaWorkshop->id]);

        // listing: only the regular course shows
        $titles = collect($this->getJson('/api/instructor/attendance')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['جلسة الدورة'], $titles);
        $this->assertSame(1, $this->getJson('/api/instructor/attendance/reports?from=2000-01-01&to=2100-01-01')->assertOk()->json('summary.total'));
        $this->assertSame(1, $this->getJson('/api/instructor/attendance/dashboard')->assertOk()->json('data.today_sessions'));
        $this->getJson("/api/instructor/attendance/{$regularSession->id}")->assertOk();

        // the programs team still reads and writes it through the legacy route
        Sanctum::actingAs($this->user('admin'));
        $this->getJson("/api/instructor/attendance/{$session->id}")->assertOk();
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'late']]])->assertOk();
        $this->assertSame('late', Attendance::query()->where('session_id', $session->id)->value('status'));
    }

    public function test_a_user_holding_the_delegated_programs_permission_manages_a_workshop(): void
    {
        $course = $this->workshop();
        $occ = $this->occurrence($course);
        $student = $this->user();
        $this->enroll($student, $course);

        $delegate = $this->user('volunteer');
        Sanctum::actingAs($delegate);
        $this->getJson($this->url('admin', $course, $occ))->assertForbidden();

        UserPermissionAssignment::query()->create(['user_id' => $delegate->id, 'permission_id' => Permission::query()->where('name', 'manage_programs')->value('id'), 'state' => 'allow', 'scope_type' => 'global', 'source_type' => 'direct_admin']);
        $delegate = User::query()->findOrFail($delegate->id);
        Sanctum::actingAs($delegate);

        $this->getJson($this->url('admin', $course, $occ))->assertOk()->assertJsonPath('mode', 'auto');
        // round 4: reading only, like every manager (the join records a workshop's attendance)
        $this->saveRows('admin', $course, $occ, [['user_id' => $student->id, 'status' => 'present']])->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
        $this->postJson($this->url('admin', $course, $occ, 'attendance/approve'))->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
    }

    // ── course: the assigned instructor + managers ───────────────────────────

    public function test_the_assigned_instructor_reads_confirms_and_approves_a_course_meeting_then_it_is_locked_for_him(): void
    {
        $course = $this->course();
        $occ = $this->occurrence($course);
        [$a, $b] = [$this->user(), $this->user()];
        $this->enroll($a, $course);
        $this->enroll($b, $course);
        $this->joined($occ, $a);
        [$teacher] = $this->instructor($course);
        Sanctum::actingAs($teacher);

        $this->getJson($this->url('instructor', $course, $occ))->assertOk()->assertJsonPath('summary.registered', 2)->assertJsonPath('summary.tried_join', 1)->assertJsonPath('summary.confirmed', 0);
        $this->saveRows('instructor', $course, $occ, [['user_id' => $a->id, 'status' => 'present'], ['user_id' => $b->id, 'status' => 'absent']])
            ->assertOk()->assertJsonPath('summary.confirmed', 1);
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertOk()->assertJsonPath('sheet.status', 'approved')->assertJsonPath('sheet.approved_by.id', $teacher->id);

        // locked for him ...
        $this->saveRows('instructor', $course, $occ, [['user_id' => $b->id, 'status' => 'present']])->assertStatus(423)->assertJsonPath('code', 'ATTENDANCE_SHEET_APPROVED');
        $this->assertSame('absent', ProgramAttendance::query()->where('user_id', $b->id)->value('status'));
        // ... but he can still read it
        $this->getJson($this->url('instructor', $course, $occ))->assertOk()->assertJsonPath('sheet.status', 'approved');

        // the manager reviews and edits
        Sanctum::actingAs($this->user('programs_manager'));
        $this->getJson($this->url('admin', $course, $occ))->assertOk()->assertJsonPath('sheet.status', 'approved');
        $this->saveRows('admin', $course, $occ, [['user_id' => $b->id, 'status' => 'present']])->assertOk()->assertJsonPath('summary.confirmed', 2);
    }

    public function test_a_manager_approves_a_course_meeting_the_instructor_never_confirmed(): void
    {
        $course = $this->course();
        $occ = $this->occurrence($course);
        $this->instructor($course);
        Sanctum::actingAs($this->user('programs_manager'));

        $this->postJson($this->url('admin', $course, $occ, 'attendance/approve'))->assertOk()->assertJsonPath('sheet.status', 'approved');
    }

    public function test_another_instructor_and_a_plain_user_are_refused_on_a_course(): void
    {
        $course = $this->course();
        $occ = $this->occurrence($course);
        $student = $this->user();
        $this->enroll($student, $course);
        $this->instructor($course);
        [$other, $otherProfile] = $this->instructor($this->course());   // teaches a DIFFERENT course
        Sanctum::actingAs($other);

        $this->getJson($this->url('instructor', $course, $occ))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->saveRows('instructor', $course, $occ, [['user_id' => $student->id, 'status' => 'present']])->assertForbidden();
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertForbidden();
        $this->getJson($this->url('admin', $course, $occ))->assertForbidden();

        Sanctum::actingAs($student);
        $this->getJson($this->url('instructor', $course, $occ))->assertForbidden();
        $this->assertSame(0, ProgramAttendance::query()->count());
        $this->assertNotNull($otherProfile);

        $this->app['auth']->forgetGuards();
        $this->getJson($this->url('instructor', $course, $occ))->assertUnauthorized();
    }

    public function test_a_legacy_session_instructor_may_take_the_attendance_of_the_meeting_that_came_from_his_session(): void
    {
        $course = $this->course();
        [$teacher, $profile] = $this->instructor();   // NOT the course's instructor ...
        $lms = LmsSession::query()->create(['course_id' => $course->id, 'instructor_id' => $profile->id, 'title' => 'جلسة', 'session_date' => now()->toDateString(), 'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled']);
        $occ = $this->occurrence($course, ['lms_session_id' => $lms->id]);
        $other = $this->occurrence($course);
        Sanctum::actingAs($teacher);

        $this->getJson($this->url('instructor', $course, $occ))->assertOk();       // ... but the instructor of that live session
        $this->getJson($this->url('instructor', $course, $other))->assertForbidden();
    }

    // ── recording rules ──────────────────────────────────────────────────────

    public function test_only_registered_participants_can_be_recorded_and_a_cancelled_meeting_takes_nothing(): void
    {
        $course = $this->course();   // round 4: a workshop sheet takes no manual rows at all, so the rules are exercised on a course
        $occ = $this->occurrence($course);
        [$registered, $pending, $stranger] = [$this->user(), $this->user(), $this->user()];
        $this->enroll($registered, $course);
        $this->enroll($pending, $course, 'pending_payment');
        Sanctum::actingAs($this->user('programs_manager'));

        $this->saveRows('admin', $course, $occ, [['user_id' => $registered->id, 'status' => 'present'], ['user_id' => $pending->id, 'status' => 'present'], ['user_id' => $stranger->id, 'status' => 'present']])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_REGISTERED')->assertJsonPath('invalid_user_ids', [$pending->id, $stranger->id]);
        $this->assertSame(0, ProgramAttendance::query()->count(), 'all or nothing');

        // direct recording of a registered participant who is in the meeting
        $this->saveRows('admin', $course, $occ, [['user_id' => $registered->id, 'status' => 'present', 'source' => 'direct']])->assertOk()
            ->assertJsonPath('groups.confirmed.0.user_id', $registered->id)->assertJsonPath('groups.confirmed.0.attendance.source', 'direct');

        $this->saveRows('admin', $course, $occ, [['user_id' => $registered->id, 'status' => 'nonsense']])->assertStatus(422)->assertJsonPath('code', 'INVALID_STATUS');
        $this->saveRows('admin', $course, $occ, [['user_id' => $registered->id, 'status' => 'present', 'source' => 'telepathy']])->assertStatus(422);
        $this->putJson($this->url('admin', $course, $occ), ['rows' => []])->assertStatus(422);

        $occ->forceFill(['status' => 'cancelled'])->save();
        $this->saveRows('admin', $course, $occ, [['user_id' => $registered->id, 'status' => 'absent']])->assertStatus(422)->assertJsonPath('code', 'OCCURRENCE_CANCELLED');
        $this->postJson($this->url('admin', $course, $occ, 'attendance/approve'))->assertStatus(422)->assertJsonPath('code', 'OCCURRENCE_CANCELLED');
        $this->assertSame('present', ProgramAttendance::query()->where('user_id', $registered->id)->value('status'));
    }

    public function test_a_meeting_of_another_program_is_never_reachable_through_this_one(): void
    {
        $mine = $this->course();
        $foreignCourse = $this->course();
        $foreign = $this->occurrence($foreignCourse);
        $student = $this->user();
        $this->enroll($student, $foreignCourse);
        [$teacher] = $this->instructor($mine);

        Sanctum::actingAs($teacher);
        // the policy answers first: a caller who may not touch that meeting gets the same 403 whatever course the URL names
        $this->getJson($this->url('instructor', $mine, $foreign))->assertForbidden();
        $this->saveRows('instructor', $mine, $foreign, [['user_id' => $student->id, 'status' => 'present']])->assertForbidden();
        $this->postJson($this->url('instructor', $mine, $foreign, 'attendance/approve'))->assertForbidden();
        // and the other program in the URL is simply not his
        $this->getJson($this->url('instructor', $foreignCourse, $foreign))->assertForbidden();

        Sanctum::actingAs($this->user('programs_manager'));
        $this->getJson($this->url('admin', $mine, $foreign))->assertNotFound();
        $this->saveRows('admin', $mine, $foreign, [['user_id' => $student->id, 'status' => 'present']])->assertNotFound();
        $this->assertSame(0, ProgramAttendance::query()->count());
    }

    // ── legacy mirror + fallback ─────────────────────────────────────────────

    public function test_confirmed_rows_are_mirrored_one_way_to_the_legacy_attendances_table(): void
    {
        $course = $this->course();
        // round 4: saves BEFORE the start are drafts (correctable); the confirmed save / approval comes after the start
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'اللقاء الأول', 'status' => 'scheduled', 'start_at' => now()->addHour(), 'end_at' => now()->addHours(2)]);
        $occ = $this->occurrence($course, ['course_session_id' => $session->id, 'starts_at' => now()->addHour()->format('Y-m-d H:i:s'), 'ends_at' => now()->addHours(2)->format('Y-m-d H:i:s')]);
        $noSession = $this->occurrence($course, ['starts_at' => now()->addHour()->format('Y-m-d H:i:s'), 'ends_at' => now()->addHours(2)->format('Y-m-d H:i:s')]);
        [$a, $b] = [$this->user(), $this->user()];
        $this->enroll($a, $course);
        $this->enroll($b, $course);
        [$teacher] = $this->instructor($course);
        Sanctum::actingAs($teacher);

        $this->saveRows('instructor', $course, $occ, [['user_id' => $a->id, 'status' => 'present', 'notes' => 'ممتاز'], ['user_id' => $b->id, 'status' => 'absent']])->assertOk();
        $this->assertSame(2, Attendance::query()->where('course_session_id', $session->id)->count());
        $legacyA = Attendance::query()->where('course_session_id', $session->id)->where('user_id', $a->id)->firstOrFail();
        $this->assertSame('present', $legacyA->status);
        $this->assertSame('ممتاز', $legacyA->notes);
        $this->assertNotNull($legacyA->checked_in_at);
        $this->assertNull($legacyA->session_id);
        $this->assertNull(Attendance::query()->where('user_id', $b->id)->value('checked_in_at'));

        // an update changes the same legacy row
        $this->saveRows('instructor', $course, $occ, [['user_id' => $a->id, 'status' => 'absent']])->assertOk()->assertJsonPath('sheet.status', 'draft');
        $this->assertSame(2, Attendance::query()->where('course_session_id', $session->id)->count());
        $this->assertSame('absent', Attendance::query()->where('course_session_id', $session->id)->where('user_id', $a->id)->value('status'));

        // a meeting without a curriculum session writes no legacy row; the statistics the legacy table feeds see the confirmed ones
        $this->saveRows('instructor', $course, $noSession, [['user_id' => $a->id, 'status' => 'present']])->assertOk();
        $this->assertSame(2, Attendance::query()->count());

        // approving (after the start) also locks the legacy screen of that session
        $this->travel(90)->minutes();
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertOk();
        $this->assertTrue(AttendanceLock::query()->where('course_session_id', $session->id)->exists());
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['user_id' => $a->id, 'status' => 'absent']]])->assertStatus(423);

        // the mirror is one way: the legacy row never creates program rows
        $this->assertSame(3, ProgramAttendance::query()->count());   // a + b on the first meeting, a on the second
    }

    public function test_a_meeting_without_program_rows_reads_the_legacy_attendance(): void
    {
        $course = $this->course();
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'قديم', 'status' => 'scheduled', 'start_at' => now(), 'end_at' => now()->addHour()]);
        $occ = $this->occurrence($course, ['course_session_id' => $session->id]);
        [$a, $b] = [$this->user(), $this->user()];
        $this->enroll($a, $course);
        $this->enroll($b, $course);
        Attendance::query()->create(['course_session_id' => $session->id, 'user_id' => $a->id, 'status' => 'present', 'checked_in_at' => now()]);
        Attendance::query()->create(['course_session_id' => $session->id, 'user_id' => $b->id, 'status' => 'absent']);

        Sanctum::actingAs($this->user('programs_manager'));
        $body = $this->getJson($this->url('admin', $course, $occ))->assertOk()->json();
        $this->assertSame(1, $body['summary']['confirmed']);
        $this->assertSame($a->id, $body['groups']['confirmed'][0]['user_id']);
        $this->assertSame('legacy', $body['groups']['confirmed'][0]['attendance']['source']);
        $this->assertNull($body['groups']['confirmed'][0]['attendance']['confirmed_by']);

        // the first program row replaces the fallback for that meeting
        // (round 4: a save after the start is the complete, confirmed save, so it marks a too)
        $this->saveRows('admin', $course, $occ, [['user_id' => $a->id, 'status' => 'absent'], ['user_id' => $b->id, 'status' => 'present']])->assertOk()->assertJsonPath('summary.confirmed', 1);
        $this->assertSame($b->id, $this->getJson($this->url('admin', $course, $occ))->json('groups.confirmed.0.user_id'));
    }

    // ── statistics ───────────────────────────────────────────────────────────

    public function test_course_statistics_count_each_meeting_and_the_unique_participants(): void
    {
        $course = $this->course();
        $first = $this->occurrence($course, ['starts_at' => '2026-09-01 10:00:00', 'ends_at' => '2026-09-01 11:00:00']);
        $second = $this->occurrence($course, ['starts_at' => '2026-09-08 10:00:00', 'ends_at' => '2026-09-08 11:00:00']);
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'ثالث', 'status' => 'scheduled', 'start_at' => now(), 'end_at' => now()->addHour()]);
        $third = $this->occurrence($course, ['starts_at' => '2026-09-15 10:00:00', 'ends_at' => '2026-09-15 11:00:00', 'course_session_id' => $session->id]);
        [$u1, $u2, $u3, $u4] = [$this->user(), $this->user(), $this->user(), $this->user()];
        foreach ([$u1, $u2, $u3, $u4] as $u) {
            $this->enroll($u, $course);
        }
        $this->joined($first, $u1);
        $this->joined($first, $u4);
        $manager = $this->user('programs_manager');
        $service = app(ProgramAttendanceService::class);

        $service->record($first, $manager, [['user_id' => $u1->id, 'status' => 'present'], ['user_id' => $u2->id, 'status' => 'present'], ['user_id' => $u3->id, 'status' => 'absent']], true);
        $service->record($second, $manager, [['user_id' => $u1->id, 'status' => 'late'], ['user_id' => $u3->id, 'status' => 'late'], ['user_id' => $u2->id, 'status' => 'excused']], true);
        // the third meeting has only a legacy row (u4)
        Attendance::query()->create(['course_session_id' => $session->id, 'user_id' => $u4->id, 'status' => 'present']);
        $service->approve($first, $manager);

        $stats = $service->statsForCourse($course);

        $this->assertSame(4, $stats['registered']);
        $this->assertSame(4, $stats['unique_attended'], 'u1, u2, u3 (late) and u4 (legacy), each counted once');
        $this->assertSame(['registered' => 4, 'tried_join' => 2, 'confirmed' => 2, 'sheet_status' => 'approved'], $stats['occurrences'][$first->id]);
        $this->assertSame(['registered' => 4, 'tried_join' => 0, 'confirmed' => 2, 'sheet_status' => 'draft'], $stats['occurrences'][$second->id]);
        $this->assertSame(['registered' => 4, 'tried_join' => 0, 'confirmed' => 1, 'sheet_status' => 'draft'], $stats['occurrences'][$third->id]);
    }
}
