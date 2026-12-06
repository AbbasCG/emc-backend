<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceLock;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\LmsSession;
use App\Models\Permission;
use App\Models\PlatformNotification;
use App\Models\UserPermissionAssignment;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Services\ProgramEvaluationService;
use App\Services\ProgramOccurrenceService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * WHO may take the attendance of a program, on every surface (journey routes, legacy instructor screen, exports, admin list), plus the
 * explicit signal the instructor payloads give the screens and the notices that now leave only when a sheet is approved.
 *
 *   workshop  programs management only: its own instructor is refused with WORKSHOP_ATTENDANCE_RESTRICTED on read, save, approve, export
 *   course    the instructor assigned to THAT course (own rows only); management reviews and corrects it; anybody else is refused
 */
class ProgramAttendanceActorsTest extends TestCase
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

    private function user(string $role = 'student', array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    private function enroll(User $user, Course $course): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(array $teaches = [], string $role = 'instructor'): array
    {
        $user = $this->user($role);
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        foreach ($teaches as $course) {
            Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());
        }

        return [$user, $profile];
    }

    private function live(Course $course, Instructor $profile, string $title, ?string $date = null): LmsSession
    {
        return LmsSession::query()->create([
            'course_id' => $course->id, 'instructor_id' => $profile->id, 'title' => $title, 'session_date' => $date ?? now()->toDateString(),
            'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled',
        ]);
    }

    private function url(string $surface, Course $course, ProgramOccurrence $occurrence, string $tail = 'attendance'): string
    {
        return "/api/{$surface}/programs/{$course->id}/occurrences/{$occurrence->id}/{$tail}";
    }

    private function notices(User $user, string $type): int
    {
        return PlatformNotification::query()->where('user_id', $user->id)->where('type', $type)->count();
    }

    // ── workshop: programs management only, on EVERY surface ─────────────────

    public function test_a_workshop_s_attendance_is_refused_to_everybody_but_management_on_read_save_approve_and_export(): void
    {
        $workshop = $this->workshop();
        $occ = $this->occurrence($workshop);
        $student = $this->user('student', ['name' => 'مشارك الورشة', 'email' => 'ws-person@example.test']);
        $this->enroll($student, $workshop);
        [$teacher, $profile] = $this->instructor([$workshop]);
        [$stranger] = $this->instructor();
        $session = $this->live($workshop, $profile, 'جلسة الورشة');
        Attendance::query()->create(['session_id' => $session->id, 'user_id' => $student->id, 'status' => 'present']);

        $row = [['user_id' => $student->id, 'status' => 'present']];

        // its own instructor: the stable restricted code everywhere
        Sanctum::actingAs($teacher);
        $this->getJson($this->url('instructor', $workshop, $occ))->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->putJson($this->url('instructor', $workshop, $occ), ['rows' => $row])->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->postJson($this->url('instructor', $workshop, $occ, 'attendance/approve'))->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->getJson("/api/instructor/attendance/{$session->id}")->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => $row])->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->getJson("/api/instructor/programs/{$workshop->id}/occurrences")->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');

        // export: the workshop rows never leave through any rendering of the one canonical query
        $csv = $this->get('/api/instructor/attendance/export?from=2000-01-01&to=2100-01-01')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('ws-person@example.test', $csv);
        $this->assertSame(0, $this->getJson('/api/instructor/attendance/reports?from=2000-01-01&to=2100-01-01')->assertOk()->json('summary.total'));
        $this->get('/api/instructor/attendance/export-excel?from=2000-01-01&to=2100-01-01')->assertOk();
        $this->assertSame(0, $this->getJson('/api/instructor/attendance/reports?from=2000-01-01&to=2100-01-01&course_id='.$workshop->id)->assertOk()->json('summary.total'), 'asking for the workshop by id widens nothing');

        // any other instructor: refused (a stranger gets FORBIDDEN on the journey routes), exports empty
        Sanctum::actingAs($stranger);
        $this->getJson($this->url('instructor', $workshop, $occ))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->putJson($this->url('instructor', $workshop, $occ), ['rows' => $row])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->postJson($this->url('instructor', $workshop, $occ, 'attendance/approve'))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->getJson("/api/instructor/attendance/{$session->id}")->assertForbidden();
        $this->assertSame(0, $this->getJson('/api/instructor/attendance/reports?from=2000-01-01&to=2100-01-01')->assertOk()->json('summary.total'));

        // a student and a guest
        Sanctum::actingAs($student);
        $this->getJson($this->url('instructor', $workshop, $occ))->assertForbidden();
        $this->getJson($this->url('admin', $workshop, $occ))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson($this->url('instructor', $workshop, $occ))->assertUnauthorized();
        $this->getJson($this->url('admin', $workshop, $occ))->assertUnauthorized();
        $this->getJson('/api/admin/lms/attendance')->assertUnauthorized();

        // nothing was written by any of the refused calls
        $this->assertSame(0, ProgramAttendance::query()->count());
        $this->assertSame(0, ProgramAttendanceSheet::query()->count());
        $this->assertSame(1, Attendance::query()->count());

        // management READS it; round 4: nobody saves or approves a workshop sheet (the accepted join records its attendance)
        foreach (['programs_manager', 'admin', 'department_manager'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson($this->url('admin', $workshop, $occ))->assertOk()->assertJsonPath('mode', 'auto')->assertJsonPath('can_edit', false);
        }
        Sanctum::actingAs($this->user('programs_manager'));
        $this->putJson($this->url('admin', $workshop, $occ), ['rows' => $row])->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
        $this->postJson($this->url('admin', $workshop, $occ, 'attendance/approve'))->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
        $this->assertSame(0, ProgramAttendance::query()->count());
    }

    public function test_the_admin_attendance_list_is_the_managers_only_and_shows_a_workshop_sheet_to_them(): void
    {
        $workshop = $this->workshop();
        $student = $this->user('student', ['name' => 'مشارك', 'email' => 'listed@example.test']);
        $this->enroll($student, $workshop);
        [$teacher, $profile] = $this->instructor([$workshop]);
        $session = $this->live($workshop, $profile, 'جلسة الورشة');
        Attendance::query()->create(['session_id' => $session->id, 'user_id' => $student->id, 'status' => 'present']);

        // the workshop's own instructor, another instructor and a student never reach it
        foreach ([$teacher, $this->instructor()[0], $student, $this->user('volunteer')] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->getJson('/api/admin/lms/attendance')->assertForbidden();
            $this->getJson('/api/admin/lms/attendance?course_id='.$workshop->id)->assertForbidden();
        }

        // programs management sees the workshop's rows
        foreach (['programs_manager', 'admin', 'tech_admin', 'super_admin'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->assertCount(1, $this->getJson('/api/admin/lms/attendance?course_id='.$workshop->id)->assertOk()->json('data'), $role);
        }
    }

    // ── course: the assigned instructor of THAT course ───────────────────────

    public function test_a_course_s_attendance_belongs_to_its_instructor_and_the_exports_carry_his_rows_only(): void
    {
        $course = $this->course();
        $occ = $this->occurrence($course);
        $student = $this->user('student', ['name' => 'طالب', 'email' => 'course-person@example.test']);
        $this->enroll($student, $course);
        [$teacher, $profile] = $this->instructor([$course]);
        [$stranger, $strangerProfile] = $this->instructor();

        $otherCourse = $this->course();
        $other = $this->user('student', ['name' => 'طالب آخر', 'email' => 'other-course-person@example.test']);
        $this->enroll($other, $otherCourse);
        $this->instructor([$otherCourse]);

        $session = $this->live($course, $profile, 'جلسة الدورة');
        $otherSession = $this->live($otherCourse, Instructor::query()->where('id', $otherCourse->fresh()->instructor_id)->firstOrFail(), 'جلسة دورة أخرى');
        Attendance::query()->create(['session_id' => $session->id, 'user_id' => $student->id, 'status' => 'present']);
        Attendance::query()->create(['session_id' => $otherSession->id, 'user_id' => $other->id, 'status' => 'present']);

        $row = [['user_id' => $student->id, 'status' => 'present']];

        // the course's instructor: read, save, approve, and exports of HIS rows only
        Sanctum::actingAs($teacher);
        $this->getJson($this->url('instructor', $course, $occ))->assertOk();
        $this->putJson($this->url('instructor', $course, $occ), ['rows' => $row])->assertOk()->assertJsonPath('summary.confirmed', 1);
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertOk()->assertJsonPath('sheet.status', 'approved');
        $this->getJson("/api/instructor/attendance/{$session->id}")->assertOk();
        $this->getJson("/api/instructor/attendance/{$otherSession->id}")->assertForbidden();
        $csv = $this->get('/api/instructor/attendance/export?from=2000-01-01&to=2100-01-01')->assertOk()->streamedContent();
        $this->assertStringContainsString('course-person@example.test', $csv);
        $this->assertStringNotContainsString('other-course-person@example.test', $csv);
        $this->assertSame(1, $this->getJson('/api/instructor/attendance/reports?from=2000-01-01&to=2100-01-01')->assertOk()->json('summary.total'));
        $this->assertSame(0, $this->getJson('/api/instructor/attendance/reports?from=2000-01-01&to=2100-01-01&course_id='.$otherCourse->id)->assertOk()->json('summary.total'), 'another course by id widens nothing');

        // any other instructor: refused with FORBIDDEN, nothing in the exports
        Sanctum::actingAs($stranger);
        $this->getJson($this->url('instructor', $course, $occ))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->putJson($this->url('instructor', $course, $occ), ['rows' => $row])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->getJson("/api/instructor/attendance/{$session->id}")->assertForbidden();
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => $row])->assertForbidden();
        $this->assertSame(0, $this->getJson('/api/instructor/attendance/reports?from=2000-01-01&to=2100-01-01')->assertOk()->json('summary.total'));
        $csv = $this->get('/api/instructor/attendance/export?from=2000-01-01&to=2100-01-01')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('course-person@example.test', $csv);
        $this->assertNotNull($strangerProfile);

        // students and guests
        Sanctum::actingAs($student);
        $this->getJson($this->url('instructor', $course, $occ))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson($this->url('instructor', $course, $occ))->assertUnauthorized();

        // management reviews the sheet through the admin side and corrects it even after approval
        Sanctum::actingAs($this->user('programs_manager'));
        $this->getJson($this->url('admin', $course, $occ))->assertOk();
        $this->putJson($this->url('admin', $course, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'absent']]])->assertOk();   // round 4: present | absent only
        $this->assertCount(2, $this->getJson('/api/admin/lms/attendance')->assertOk()->json('data'));
    }

    public function test_the_programs_team_corrects_a_locked_course_session_through_the_legacy_admin_route(): void
    {
        $course = $this->course();
        [$teacher, $profile] = $this->instructor([$course]);
        $student = $this->user();
        $this->enroll($student, $course);
        $session = $this->live($course, $profile, 'جلسة الدورة');

        Sanctum::actingAs($teacher);
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'present']]])->assertOk();
        // locked for him after the first save
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'absent']]])->assertStatus(423);

        // an admin, and an instructor-role user who holds the delegated programs permission (no profile of his own), are not outsiders of the
        // course and are not bound by its lock
        Sanctum::actingAs($this->user('admin'));
        $this->putJson("/api/admin/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'excused']]])->assertOk();
        $delegate = $this->user('instructor');
        UserPermissionAssignment::query()->create(['user_id' => $delegate->id, 'permission_id' => Permission::query()->where('name', 'manage_programs')->value('id'), 'state' => 'allow', 'scope_type' => 'global', 'source_type' => 'direct_admin']);
        Sanctum::actingAs(User::query()->findOrFail($delegate->id));
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'absent']]])->assertOk();
        $this->assertSame('absent', Attendance::query()->where('session_id', $session->id)->value('status'));

        // a plain instructor of another course still is an outsider
        Sanctum::actingAs($this->instructor()[0]);
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'late']]])->assertForbidden();
    }

    // ── the picker and the policy agree ──────────────────────────────────────

    public function test_the_picker_lists_exactly_the_meetings_the_policy_lets_a_live_session_instructor_open(): void
    {
        $course = $this->course();
        [, $courseProfile] = $this->instructor([$course]);
        [$liveTeacher, $liveProfile] = $this->instructor();   // NOT the course's instructor ...
        $lms = $this->live($course, $liveProfile, 'جلسة مباشرة');
        $mine = $this->occurrence($course, ['lms_session_id' => $lms->id]);
        $theirs = $this->occurrence($course);
        $student = $this->user();
        $this->enroll($student, $course);

        Sanctum::actingAs($liveTeacher);
        $this->getJson($this->url('instructor', $course, $mine))->assertOk();
        $this->getJson($this->url('instructor', $course, $theirs))->assertForbidden();

        // ... the picker therefore shows his meeting and only that one
        $picker = $this->getJson("/api/instructor/programs/{$course->id}/occurrences")->assertOk()
            ->assertJsonPath('limited_to_own_meetings', true)->assertJsonPath('attendance_restricted', false);
        $this->assertSame([$mine->id], collect($picker->json('occurrences'))->pluck('id')->all());

        // the assigned instructor of the course still sees every meeting
        Sanctum::actingAs(User::query()->findOrFail($courseProfile->user_id));
        $all = $this->getJson("/api/instructor/programs/{$course->id}/occurrences")->assertOk()->assertJsonPath('limited_to_own_meetings', false);
        $this->assertEqualsCanonicalizing([$mine->id, $theirs->id], collect($all->json('occurrences'))->pluck('id')->all());

        // a stranger is refused
        Sanctum::actingAs($this->instructor()[0]);
        $this->getJson("/api/instructor/programs/{$course->id}/occurrences")->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_a_live_session_instructor_of_a_workshop_is_refused_by_the_picker_and_the_policy_alike(): void
    {
        $workshop = $this->workshop();
        $this->instructor([$workshop]);
        [$liveTeacher, $liveProfile] = $this->instructor();
        $lms = $this->live($workshop, $liveProfile, 'جلسة الورشة');
        $occ = $this->occurrence($workshop, ['lms_session_id' => $lms->id]);

        Sanctum::actingAs($liveTeacher);
        $this->getJson($this->url('instructor', $workshop, $occ))->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->getJson("/api/instructor/programs/{$workshop->id}/occurrences")->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
    }

    // ── the explicit signal of the instructor payloads ───────────────────────

    public function test_the_instructor_payloads_say_the_program_kind_and_whether_attendance_is_allowed(): void
    {
        $workshop = $this->workshop();
        $course = $this->course();
        [$teacher, $profile] = $this->instructor([$workshop, $course]);

        $wsLive = $this->live($workshop, $profile, 'جلسة الورشة', now()->addDay()->toDateString());
        $csLive = $this->live($course, $profile, 'جلسة الدورة', now()->addDay()->toDateString());
        $csSession = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'محتوى الدورة', 'status' => 'scheduled', 'start_at' => now()->addDays(2), 'end_at' => now()->addDays(2)->addHour()]);
        $wsSession = CourseSession::query()->create(['course_id' => $workshop->id, 'title' => 'محتوى الورشة', 'status' => 'scheduled', 'start_at' => now()->addDays(2), 'end_at' => now()->addDays(2)->addHour()]);
        // a live session that only reaches the workshop through a legacy workshop row
        $legacyWorkshop = \App\Models\Workshop::factory()->create(['course_id' => $workshop->id, 'instructor_id' => $profile->id]);
        $viaRow = LmsSession::query()->create(['workshop_id' => $legacyWorkshop->id, 'instructor_id' => $profile->id, 'title' => 'عبر الصف', 'session_date' => now()->addDay()->toDateString(), 'start_time' => '12:00', 'end_time' => '13:00', 'status' => 'scheduled']);

        Sanctum::actingAs($teacher);

        $courses = collect($this->getJson('/api/instructor/courses')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('workshop', $courses[$workshop->id]['program_kind']);
        $this->assertFalse($courses[$workshop->id]['attendance_allowed']);
        $this->assertSame('course', $courses[$course->id]['program_kind']);
        $this->assertTrue($courses[$course->id]['attendance_allowed']);

        $sessions = collect($this->getJson('/api/instructor/sessions')->assertOk()->json('data'))->keyBy(fn ($s) => $s['source_type'].':'.$s['id']);
        $this->assertSame(['workshop', false], [$sessions["lms_session:{$wsLive->id}"]['program_kind'], $sessions["lms_session:{$wsLive->id}"]['attendance_allowed']]);
        $this->assertSame(['workshop', false], [$sessions["lms_session:{$viaRow->id}"]['program_kind'], $sessions["lms_session:{$viaRow->id}"]['attendance_allowed']]);
        $this->assertSame(['workshop', false], [$sessions["course_session:{$wsSession->id}"]['program_kind'], $sessions["course_session:{$wsSession->id}"]['attendance_allowed']]);
        $this->assertSame(['course', true], [$sessions["lms_session:{$csLive->id}"]['program_kind'], $sessions["lms_session:{$csLive->id}"]['attendance_allowed']]);
        $this->assertSame(['course', true], [$sessions["course_session:{$csSession->id}"]['program_kind'], $sessions["course_session:{$csSession->id}"]['attendance_allowed']]);

        $upcoming = collect($this->getJson('/api/instructor/dashboard')->assertOk()->json('data.upcoming_sessions'))->keyBy('id');
        $this->assertSame(['workshop', false], [$upcoming[$wsLive->id]['program_kind'], $upcoming[$wsLive->id]['attendance_allowed']]);
        $this->assertSame(['workshop', false], [$upcoming[$viaRow->id]['program_kind'], $upcoming[$viaRow->id]['attendance_allowed']]);
        $this->assertSame(['course', true], [$upcoming[$csLive->id]['program_kind'], $upcoming[$csLive->id]['attendance_allowed']]);

        // programs management may take the workshop's attendance: the same payload says so for an admin who also teaches
        [$admin] = $this->instructor([], 'admin');
        $adminProfile = Instructor::query()->where('user_id', $admin->id)->firstOrFail();
        Course::withoutEvents(fn () => $workshop->forceFill(['instructor_id' => $adminProfile->id])->save());
        Sanctum::actingAs($admin);
        $row = collect($this->getJson('/api/instructor/courses')->assertOk()->json('data'))->firstWhere('id', $workshop->id);
        $this->assertSame('workshop', $row['program_kind']);
        $this->assertTrue($row['attendance_allowed']);
    }

    public function test_the_sessions_list_answers_for_an_instructor_who_has_no_live_session_at_all(): void
    {
        // regression found in the live pass: an EMPTY Eloquent collection stayed Eloquent after map() and merge() called getKey() on ints (HTTP 500)
        $workshop = $this->workshop();
        [$teacher] = $this->instructor([$workshop]);
        CourseSession::query()->create(['course_id' => $workshop->id, 'title' => 'محتوى الورشة', 'status' => 'scheduled', 'start_at' => now()->addDays(2), 'end_at' => now()->addDays(2)->addHour()]);

        Sanctum::actingAs($teacher);
        $rows = $this->getJson('/api/instructor/sessions')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame(['workshop', false], [$rows[0]['program_kind'], $rows[0]['attendance_allowed']]);

        // and one with no session of any kind
        [$idle] = $this->instructor([]);
        Sanctum::actingAs($idle);
        $this->getJson('/api/instructor/sessions')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_the_session_payload_tells_the_sidebar_whether_the_instructor_teaches_any_course(): void
    {
        $workshop = $this->workshop();
        $course = $this->course();
        [$onlyWorkshops] = $this->instructor([$workshop]);
        [$mixed] = $this->instructor([$this->workshop(), $course]);
        [$none] = $this->instructor([]);

        foreach ([[$onlyWorkshops, false], [$mixed, true], [$none, true]] as [$user, $expected]) {
            Sanctum::actingAs($user);
            $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.has_attendance_courses', $expected);
        }
    }

    public function test_the_pending_attendance_count_ignores_every_restricted_workshop_session(): void
    {
        $workshop = $this->workshop();
        $course = $this->course();
        [$teacher, $profile] = $this->instructor([$course]);
        $this->instructor([$workshop]);   // the workshop's instructor is somebody else; this teacher only owns one of its live sessions

        $past = now()->subDays(2)->toDateString();
        $this->live($workshop, $profile, 'جلسة ورشة غيري', $past);
        $this->live($course, $profile, 'جلسة دورتي', $past);

        Sanctum::actingAs($teacher);
        $data = $this->getJson('/api/instructor/dashboard')->assertOk()->json('data');
        $this->assertSame(1, $data['pending_attendance_count']);
        $this->assertSame(1, $data['attendance_pending_count']);
    }

    // ── notices: once, when the sheet is approved ────────────────────────────

    public function test_a_journey_meeting_sends_its_attendance_notice_once_on_approval_and_never_on_a_save_or_a_correction(): void
    {
        $course = $this->course();
        [$teacher, $profile] = $this->instructor([$course]);
        $student = $this->user();
        $this->enroll($student, $course);
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'اللقاء الأول', 'status' => 'scheduled', 'start_at' => now()->subHour(), 'end_at' => now()->addHour()]);
        $occ = $this->occurrence($course, ['course_session_id' => $session->id, 'title' => 'اللقاء الأول']);

        // (round 4: a journey save AFTER the start is itself the confirmation, see ProgramAttendanceRound4Test; this meeting started an
        // hour ago, so the pre-approval draft save of the old version of this test no longer exists)
        $this->assertSame(0, $this->notices($student, 'attendance_marked'));

        // the instructor's save on the legacy screen is the final one: it approves the sheet and the student is told ONCE
        Sanctum::actingAs($teacher);
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['student_id' => $student->id, 'status' => 'present']]])->assertOk();
        $this->assertSame(ProgramAttendanceSheet::APPROVED, ProgramAttendanceSheet::query()->where('occurrence_id', $occ->id)->value('status'));
        $this->assertSame(1, $this->notices($student, 'attendance_marked'));
        $this->assertStringContainsString('حاضر', (string) PlatformNotification::query()->where('user_id', $student->id)->where('type', 'attendance_marked')->value('message'));
        $this->assertSame(0, $this->notices($teacher, 'class_attendance_completed'), 'the approver does not need to be told he approved');

        // approving again, saving again, and a manager correcting after approval never repeat it
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertOk();
        Sanctum::actingAs($this->user('programs_manager'));
        $this->postJson($this->url('admin', $course, $occ, 'attendance/approve'))->assertOk();
        $this->putJson($this->url('admin', $course, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'absent']]])->assertOk();
        Sanctum::actingAs($this->user('admin'));
        // (r4 review: the old screen on a journey course meeting accepts present / absent only)
        $this->putJson("/api/admin/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'excused']]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATUS');
        $this->putJson("/api/admin/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'present']]])->assertOk();
        $this->assertSame(1, $this->notices($student, 'attendance_marked'));
        $this->assertSame('present', Attendance::query()->where('course_session_id', $session->id)->value('status'));
    }

    public function test_a_legacy_save_before_the_meeting_starts_only_stores_data_and_the_first_save_after_the_start_approves_and_announces_once(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructor([$course]);
        $student = $this->user();
        $this->enroll($student, $course);
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'لقاء قادم', 'status' => 'scheduled', 'start_at' => now()->addDay(), 'end_at' => now()->addDay()->addHour()]);
        $occ = $this->occurrence($course, ['course_session_id' => $session->id, 'starts_at' => now()->addDay()->format('Y-m-d H:i:s'), 'ends_at' => now()->addDay()->addHour()->format('Y-m-d H:i:s')]);

        // an early save keeps the data only: no lock, no approval, no notice, and the screen is told it is NOT locked
        Sanctum::actingAs($teacher);
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['student_id' => $student->id, 'status' => 'present']]])
            ->assertOk()->assertJsonPath('data.is_locked', false)->assertJsonPath('data.locked_at', null);
        $this->assertSame(ProgramAttendanceSheet::DRAFT, ProgramAttendanceSheet::query()->where('occurrence_id', $occ->id)->value('status'));
        $this->assertSame(0, AttendanceLock::query()->where('course_session_id', $session->id)->count());
        $this->assertSame(0, $this->notices($student, 'attendance_marked'));

        // so the instructor may correct it again before the start, still as data only
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['student_id' => $student->id, 'status' => 'absent']]])
            ->assertOk()->assertJsonPath('data.is_locked', false);
        $this->assertSame('absent', Attendance::query()->where('course_session_id', $session->id)->value('status'));
        $this->assertSame(ProgramAttendanceSheet::DRAFT, ProgramAttendanceSheet::query()->where('occurrence_id', $occ->id)->value('status'));
        $this->assertSame(0, $this->notices($student, 'attendance_marked'));

        // a manager's early save through the legacy admin route is data only too
        Sanctum::actingAs($this->user('admin'));
        $this->putJson("/api/admin/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'present']]])->assertOk();
        $this->assertSame(0, AttendanceLock::query()->where('course_session_id', $session->id)->count());
        $this->assertSame(ProgramAttendanceSheet::DRAFT, ProgramAttendanceSheet::query()->where('occurrence_id', $occ->id)->value('status'));
        $this->assertSame(0, $this->notices($student, 'attendance_marked'));

        // once the meeting has started, the instructor's save is the final one: it locks, approves and tells the student ONCE
        $this->travelTo(now()->addDay()->addMinutes(5));
        Sanctum::actingAs($teacher);
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['student_id' => $student->id, 'status' => 'present']]])
            ->assertOk()->assertJsonPath('data.is_locked', true);
        $this->assertSame(ProgramAttendanceSheet::APPROVED, ProgramAttendanceSheet::query()->where('occurrence_id', $occ->id)->value('status'));
        $this->assertSame(1, AttendanceLock::query()->where('course_session_id', $session->id)->count());
        $this->assertSame(1, $this->notices($student, 'attendance_marked'));

        // the locked sheet refuses the instructor, and a manager correction never repeats the notice
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['student_id' => $student->id, 'status' => 'absent']]])->assertStatus(423);
        Sanctum::actingAs($this->user('admin'));
        $this->putJson("/api/admin/attendance/{$session->id}", ['attendances' => [['user_id' => $student->id, 'status' => 'absent']]])->assertOk();
        $this->assertSame(1, $this->notices($student, 'attendance_marked'));
    }

    // ── the evaluation: 30 minutes after the end AND only once the sheet is approved by the party that owns it ──

    public function test_a_workshop_is_evaluated_30_minutes_after_its_end_without_any_sheet_approval(): void
    {
        // round 4 (decisions 1 + 3): the accepted join records the workshop's attendance, and the evaluation needs no approval
        $workshop = $this->workshop(['meeting_link' => 'https://meet.example.test/ws']);
        [$teacher] = $this->instructor([$workshop]);
        $student = $this->user();
        $this->enroll($student, $workshop);
        $occ = $this->occurrence($workshop, ['starts_at' => now()->addHour()->format('Y-m-d H:i:s'), 'ends_at' => now()->addHours(3)->format('Y-m-d H:i:s')]);
        $end = $occ->ends_at->clone();

        $this->travelTo($occ->starts_at->clone()->addMinutes(5));
        app(\App\Services\ProgramJoinService::class)->join($student, $workshop, $occ);
        $this->assertSame('emc', ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('user_id', $student->id)->value('source'));

        // nobody approves it: the instructor is restricted, management gets the automatic refusal
        Sanctum::actingAs($teacher);
        $this->postJson($this->url('instructor', $workshop, $occ, 'attendance/approve'))->assertForbidden();
        Sanctum::actingAs($this->user('programs_manager'));
        $this->postJson($this->url('admin', $workshop, $occ, 'attendance/approve'))->assertStatus(409);

        $this->travelTo($end->clone()->addMinutes(29));
        app(ProgramEvaluationService::class)->run();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'not before 30 minutes after the end');

        $this->travelTo($end->clone()->addMinutes(31));
        app(ProgramEvaluationService::class)->run();
        app(ProgramEvaluationService::class)->run();
        $this->assertSame(1, ProgramEvaluationInvitation::query()->where(['course_id' => $workshop->id, 'user_id' => $student->id])->count());
        $this->assertSame(0, ProgramAttendanceSheet::query()->where('status', ProgramAttendanceSheet::APPROVED)->count());
    }

    public function test_a_course_is_evaluated_only_after_its_assigned_instructor_approves_and_never_before_30_minutes_after_its_end(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructor([$course]);
        [$stranger] = $this->instructor([$this->course()]);
        $student = $this->user();
        $this->enroll($student, $course);
        $occ = $this->occurrence($course, ['starts_at' => now()->addHour()->format('Y-m-d H:i:s'), 'ends_at' => now()->addHours(3)->format('Y-m-d H:i:s')]);
        $end = $occ->ends_at->clone();

        // round 4: a save BEFORE the start stays a draft (after the start it would be the confirmation itself)
        Sanctum::actingAs($teacher);
        $this->putJson($this->url('instructor', $course, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'present']]])->assertOk()->assertJsonPath('sheet.status', 'draft');
        $this->travelTo($end->clone()->addMinutes(5));

        // another course's instructor cannot approve it
        Sanctum::actingAs($stranger);
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertForbidden();
        $this->assertSame(ProgramAttendanceSheet::DRAFT, ProgramAttendanceSheet::query()->where('occurrence_id', $occ->id)->value('status'));

        // 31 minutes after the end the sheet is still a draft: no evaluation
        $this->travelTo($end->clone()->addMinutes(31));
        app(ProgramEvaluationService::class)->run();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'a draft sheet holds the evaluation back');

        // the assigned instructor approves 10 minutes after the end: still too early for the evaluation
        Sanctum::actingAs($teacher);
        $this->travelTo($end->clone()->addMinutes(10));
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertOk();
        $this->travelTo($end->clone()->addMinutes(29));
        app(ProgramEvaluationService::class)->run();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'not before 30 minutes after the end');

        $this->travelTo($end->clone()->addMinutes(30));
        app(ProgramEvaluationService::class)->run();
        $this->assertSame(1, ProgramEvaluationInvitation::query()->where(['course_id' => $course->id, 'user_id' => $student->id])->count());
    }

    public function test_an_instructor_cannot_move_a_held_meeting_forward_to_reopen_its_early_save_window(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructor([$course]);
        $student = $this->user();
        $this->enroll($student, $course);
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'لقاء', 'status' => 'scheduled', 'start_at' => now()->subHour(), 'end_at' => now()->addHour()]);
        $occ = ProgramOccurrence::query()->where('course_session_id', $session->id)->first()
            ?? $this->occurrence($course, ['course_session_id' => $session->id]);
        $tomorrow = now()->addDay()->format('Y-m-d\TH:i');

        // a started meeting WITHOUT attendance may still be postponed by its instructor
        Sanctum::actingAs($teacher);
        $this->putJson("/api/instructor/sessions/{$session->id}", ['start_at' => $tomorrow])->assertOk();
        $session->forceFill(['start_at' => now()->subHour(), 'end_at' => now()->addHour()])->saveQuietly();
        $occ->forceFill(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()])->saveQuietly();

        // once attendance was recorded for it, moving it into the future is refused and nothing moves
        Attendance::query()->create(['course_session_id' => $session->id, 'user_id' => $student->id, 'status' => 'present']);
        $this->putJson("/api/instructor/sessions/{$session->id}", ['start_at' => $tomorrow, 'end_at' => now()->addDay()->addHour()->format('Y-m-d\TH:i')])
            ->assertStatus(422)->assertJsonValidationErrors('start_at');
        $this->assertTrue($occ->fresh()->starts_at->isPast());
        $this->putJson("/api/instructor/sessions/{$session->id}", ['title' => 'لقاء معدّل'])->assertOk();

        // an administrator (programs management) may still reschedule it
        Sanctum::actingAs($this->user('admin'));
        $this->putJson("/api/instructor/sessions/{$session->id}", ['start_at' => $tomorrow])->assertOk();
    }

    public function test_the_instructor_is_told_when_somebody_else_approves_and_the_idempotency_key_is_persistent(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructor([$course]);
        $student = $this->user();
        $this->enroll($student, $course);
        $occ = $this->occurrence($course);

        Sanctum::actingAs($this->user('programs_manager'));
        $this->putJson($this->url('admin', $course, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'present']]])->assertOk();
        $this->postJson($this->url('admin', $course, $occ, 'attendance/approve'))->assertOk();

        $this->assertSame(1, $this->notices($teacher, 'class_attendance_completed'));
        $this->assertSame(1, $this->notices($student, 'attendance_marked'));
        $this->assertSame(
            "program-attendance-approved:{$occ->id}:{$student->id}:marked",
            PlatformNotification::query()->where('user_id', $student->id)->where('type', 'attendance_marked')->value('idempotency_key'),
        );

        // even a re-announcement of the same approval (a replayed job) cannot duplicate it
        $service = app(\App\Services\ProgramAttendanceService::class);
        $method = new \ReflectionMethod($service, 'announceApproval');
        $method->setAccessible(true);
        $method->invoke($service, $occ->refresh(), $this->user('programs_manager'));
        $this->assertSame(1, $this->notices($student, 'attendance_marked'));
        $this->assertSame(1, $this->notices($teacher, 'class_attendance_completed'));
    }

    public function test_the_absence_streak_and_the_low_attendance_notices_are_evaluated_at_approval_once(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructor([$course]);
        $student = $this->user();
        $this->enroll($student, $course);

        $occurrences = [];
        foreach ([3, 2, 1] as $daysAgo) {
            $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => "لقاء قبل {$daysAgo}", 'status' => 'scheduled', 'start_at' => now()->subDays($daysAgo), 'end_at' => now()->subDays($daysAgo)->addHour()]);
            $occurrences[] = $this->occurrence($course, ['course_session_id' => $session->id, 'starts_at' => now()->subDays($daysAgo)->format('Y-m-d H:i:s'), 'ends_at' => now()->subDays($daysAgo)->addHour()->format('Y-m-d H:i:s')]);
        }

        Sanctum::actingAs($teacher);
        foreach ($occurrences as $i => $occ) {
            // round 4: a complete save after the start IS the confirmation (approval), so the notices are evaluated here, once
            $this->putJson($this->url('instructor', $course, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'absent']]])->assertOk()->assertJsonPath('sheet.status', 'approved');
            $this->assertSame($i === 2 ? 1 : 0, $this->notices($student, 'attendance_repeated_absence'), 'only the confirmation that makes the third absence in a row');
            $lowAfterSave = $this->notices($student, 'attendance_low_warning');
            $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertOk();
            $this->assertSame($i === 2 ? 1 : 0, $this->notices($student, 'attendance_repeated_absence'), 'approving again repeats nothing');
            $this->assertSame($lowAfterSave, $this->notices($student, 'attendance_low_warning'), 'approving again repeats nothing');
        }

        $this->assertSame(3, $this->notices($student, 'attendance_marked'), 'one notice per approved meeting');
        $this->assertSame(1, $this->notices($student, 'attendance_low_warning'), 'the crossing below the threshold is announced once');
    }

    public function test_a_session_without_a_program_meeting_keeps_the_legacy_notices_on_every_save(): void
    {
        $course = $this->course();
        [$teacher, $profile] = $this->instructor([$course]);
        $student = $this->user();
        $this->enroll($student, $course);
        $session = $this->live($course, $profile, 'جلسة قديمة');

        Sanctum::actingAs($teacher);
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['student_id' => $student->id, 'status' => 'present']]])->assertOk();

        $this->assertSame(1, $this->notices($student, 'attendance_marked'));
        $this->assertSame(1, $this->notices($teacher, 'class_attendance_completed'));
    }
}
