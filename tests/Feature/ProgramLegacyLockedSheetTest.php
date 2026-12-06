<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceLock;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\PlatformNotification;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramOccurrence;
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
 * A sheet the OLD instructor screen saved and locked before the meeting entered the journey (the meeting is created by the backfill
 * afterwards). The new attendance page says so (`sheet.legacy_locked`) and offers one action: review and approve it.
 *   - who: a course sheet = its assigned instructor (management may do it too); a workshop sheet = nobody (round 4: a workshop's
 *     attendance is recorded by the accepted join, its sheet has no approval; management reads it);
 *   - approving it records the decision and sends NOTHING again: the old screen already told the participants at the time, and the
 *     meeting ended before it entered the journey, so no evaluation invitation is sent retroactively.
 */
class ProgramLegacyLockedSheetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        // round 8: evaluation sending is off by default (program_journey.evaluations_auto_send); these tests run the real command on purpose
        config(['program_journey.evaluations_auto_send' => true]);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    private function user(string $role = 'student'): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subMonth()]);
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(): array
    {
        $user = $this->user('instructor');

        return [$user, Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب'])];
    }

    private function enroll(User $user, Course $course): void
    {
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    /** The old screen's save of a meeting that ended three days ago: legacy rows + its lock, written back then. */
    private function oldLockedSave(CourseSession $session, User $student, User $by): void
    {
        $then = now()->subDays(3);
        Attendance::query()->insert([
            'user_id' => $student->id, 'course_session_id' => $session->id, 'status' => 'present', 'created_at' => $then, 'updated_at' => $then,
        ]);
        AttendanceLock::query()->create(['course_session_id' => $session->id, 'locked_by' => $by->id, 'locked_at' => $then]);
    }

    private function url(string $surface, Course $course, ProgramOccurrence $occurrence, string $tail = 'attendance'): string
    {
        return "/api/{$surface}/programs/{$course->id}/occurrences/{$occurrence->id}/{$tail}";
    }

    public function test_an_old_locked_course_sheet_is_flagged_approved_by_its_instructor_and_announces_nothing_again(): void
    {
        [$teacher, $profile] = $this->instructor();
        [$otherTeacher] = $this->instructor();
        $course = Course::withoutEvents(fn () => Course::factory()->create([
            'status' => 'published', 'program_type' => 'course', 'instructor_id' => $profile->id, 'end_date' => now()->subDays(3)->toDateString(),
        ]));
        $session = CourseSession::create([
            'course_id' => $course->id, 'title' => 'اللقاء الأخير', 'start_at' => now()->subDays(3)->subHour(), 'end_at' => now()->subDays(3),
            'status' => 'scheduled', 'is_visible' => true,
        ]);
        $student = $this->user();
        $this->enroll($student, $course);
        $this->oldLockedSave($session, $student, $teacher);

        // the meeting enters the journey after the fact
        $this->artisan('programs:backfill-occurrences', ['--convention' => 'utc', '--without-states' => true])->assertSuccessful();
        $occurrence = ProgramOccurrence::query()->where('course_session_id', $session->id)->firstOrFail();
        $this->assertTrue($occurrence->created_at->greaterThan($occurrence->ends_at), 'created after it ended (backfilled)');

        // the page tells the instructor what this sheet is
        Sanctum::actingAs($teacher);
        $this->getJson($this->url('instructor', $course, $occurrence))->assertOk()
            ->assertJsonPath('sheet.status', 'draft')->assertJsonPath('sheet.legacy_locked', true);
        // and the old screen points to it: the sheet is locked there and waits for its approval, which this instructor may give
        $this->getJson("/api/instructor/attendance/{$session->id}?type=course_session")->assertOk()
            ->assertJsonPath('data.is_locked', true)
            ->assertJsonPath('data.program_sheet.occurrence_id', $occurrence->id)
            ->assertJsonPath('data.program_sheet.course_id', $course->id)
            ->assertJsonPath('data.program_sheet.kind', 'course')
            ->assertJsonPath('data.program_sheet.allowed_statuses', ['present', 'absent'])   // r5: the old screen hides late / excused
            ->assertJsonPath('data.program_sheet.legacy_locked', true)
            ->assertJsonPath('data.program_sheet.can_approve', true)
            ->assertJsonPath('data.program_sheet.approver', 'instructor');
        // its rows stay as the old screen locked them (only management corrects them)
        $this->putJson($this->url('instructor', $course, $occurrence), ['rows' => [['user_id' => $student->id, 'status' => 'absent']]])
            ->assertStatus(423)->assertJsonPath('code', 'ATTENDANCE_LOCKED');

        // nobody else may approve it
        foreach ([$otherTeacher, $student] as $intruder) {
            Sanctum::actingAs($intruder);
            $this->postJson($this->url('instructor', $course, $occurrence, 'attendance/approve'))->assertForbidden();
            $this->postJson($this->url('admin', $course, $occurrence, 'attendance/approve'))->assertForbidden();
        }
        $this->assertSame(0, ProgramAttendanceSheet::query()->where('status', ProgramAttendanceSheet::APPROVED)->count());

        $noticesBefore = PlatformNotification::query()->where('user_id', $student->id)->count();

        // the assigned instructor approves it
        Sanctum::actingAs($teacher);
        $this->postJson($this->url('instructor', $course, $occurrence, 'attendance/approve'))->assertOk();
        $this->getJson($this->url('instructor', $course, $occurrence))->assertOk()
            ->assertJsonPath('sheet.status', 'approved')->assertJsonPath('sheet.legacy_locked', false);
        // the old screen no longer offers an approval for it
        $this->getJson("/api/instructor/attendance/{$session->id}?type=course_session")->assertOk()
            ->assertJsonPath('data.program_sheet.status', 'approved')
            ->assertJsonPath('data.program_sheet.can_approve', false)
            ->assertJsonPath('data.program_sheet.approver', null);

        // nothing is announced again, and no evaluation is sent for a meeting that ended before it entered the journey
        $this->assertSame($noticesBefore, PlatformNotification::query()->where('user_id', $student->id)->count(), 'no «تم تسجيل حضورك» again');
        $this->artisan('programs:send-evaluations')->assertSuccessful();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'no retroactive evaluation');
        $this->assertSame('present', Attendance::query()->where('course_session_id', $session->id)->value('status'), 'the old rows are untouched');
    }

    public function test_an_old_workshop_sheet_has_no_approval_for_anybody_and_is_never_evaluated_retroactively(): void
    {
        [$teacher, $profile] = $this->instructor();
        $day = now()->subDays(3);
        $workshop = Course::withoutEvents(fn () => Course::factory()->create([
            'status' => 'published', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session', 'instructor_id' => $profile->id,
            'start_date' => $day->toDateString(), 'end_date' => $day->toDateString(), 'start_time' => '10:00', 'end_time' => '12:00',
        ]));
        $student = $this->user();
        $this->enroll($student, $workshop);
        $this->artisan('programs:backfill-occurrences', ['--convention' => 'utc', '--without-states' => true])->assertSuccessful();
        $occurrence = ProgramOccurrence::query()->where('course_id', $workshop->id)->firstOrFail();

        Sanctum::actingAs($teacher);
        $this->getJson($this->url('instructor', $workshop, $occurrence))->assertForbidden()->assertJsonPath('code', ProgramAccess::WORKSHOP_ATTENDANCE_RESTRICTED);
        $this->postJson($this->url('instructor', $workshop, $occurrence, 'attendance/approve'))->assertForbidden();

        // round 4 (decision 1): programs management reads it, but a workshop sheet is never approved by hand
        $manager = $this->user('programs_manager');
        Sanctum::actingAs($manager);
        $this->getJson($this->url('admin', $workshop, $occurrence))->assertOk()->assertJsonPath('mode', 'auto')->assertJsonPath('can_edit', false);
        $this->postJson($this->url('admin', $workshop, $occurrence, 'attendance/approve'))->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
        $this->assertSame(0, ProgramAttendanceSheet::query()->where('occurrence_id', $occurrence->id)->where('status', ProgramAttendanceSheet::APPROVED)->count());

        $this->artisan('programs:send-evaluations')->assertSuccessful();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'no retroactive evaluation');
    }

    public function test_a_sheet_saved_by_the_old_screen_after_the_meeting_entered_the_journey_still_announces_once(): void
    {
        // the round-2 path: the occurrence exists first, then the old screen saves after the start (lock + approval): notices go out once
        [$teacher, $profile] = $this->instructor();
        $course = Course::withoutEvents(fn () => Course::factory()->create(['status' => 'published', 'program_type' => 'course', 'instructor_id' => $profile->id]));
        $session = CourseSession::create([
            'course_id' => $course->id, 'title' => 'لقاء', 'start_at' => now()->subHour(), 'end_at' => now()->addHour(), 'status' => 'scheduled', 'is_visible' => true,
        ]);
        $student = $this->user();
        $this->enroll($student, $course);
        $this->artisan('programs:backfill-occurrences', ['--convention' => 'utc', '--without-states' => true])->assertSuccessful();
        $occurrence = ProgramOccurrence::query()->where('course_session_id', $session->id)->firstOrFail();
        $this->travel(1)->minutes();
        AttendanceLock::query()->create(['course_session_id' => $session->id, 'locked_by' => $teacher->id, 'locked_at' => now()]);
        Attendance::query()->insert(['user_id' => $student->id, 'course_session_id' => $session->id, 'status' => 'present', 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs($teacher);
        $this->postJson($this->url('instructor', $course, $occurrence, 'attendance/approve'))->assertOk();
        $this->assertSame(1, PlatformNotification::query()->where('user_id', $student->id)->where('type', 'attendance_marked')->count());
    }
}
