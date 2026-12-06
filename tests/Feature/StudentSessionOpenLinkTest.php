<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\LmsSession;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\SessionLinkOpen;
use App\Models\User;
use App\Services\ProgramOccurrenceService;
use App\Support\ProgramLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * POST /api/student/sessions/{session}/open-link: the global {session} binder hands an LmsSession / CourseSession MODEL to the action, which
 * used to declare `int $session` (a 500). The endpoint stays about CourseSession rows only.
 */
class StudentSessionOpenLinkTest extends TestCase
{
    use RefreshDatabase;

    private function enrolledStudent(Course $course): User
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        Registration::create([
            'user_id' => $student->id, 'course_id' => $course->id, 'full_name' => $student->name, 'email' => $student->email,
            'phone' => '0500000000', 'status' => 'registered',
        ]);

        return $student;
    }

    private function course(): Course
    {
        $user = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        $profile = Instructor::create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'Instructor']);

        return Course::factory()->create(['title' => 'English Course', 'status' => 'published', 'instructor_id' => $profile->id]);
    }

    private function courseSession(Course $course, array $overrides = []): CourseSession
    {
        return CourseSession::create(array_merge([
            'course_id' => $course->id, 'title' => 'Session', 'start_at' => now()->addHour(), 'end_at' => now()->addHours(2),
            'meeting_link' => 'https://meet.example.test/room-1', 'status' => 'scheduled', 'is_visible' => true,
        ], $overrides));
    }

    /** The program meeting of a curriculum session: what makes the session joinable through EMC. */
    private function occurrenceFor(Course $course, CourseSession $session, int $sequence = 1): string
    {
        $code = app(ProgramOccurrenceService::class)->newCode();
        ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => $code, 'sequence' => $sequence, 'course_session_id' => $session->id,
            'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2), 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ]);

        return $code;
    }

    public function test_an_enrolled_student_is_sent_to_the_program_join_page_and_never_gets_the_link_or_a_link_open_row(): void
    {
        $course  = $this->course();
        $student = $this->enrolledStudent($course);
        $session = $this->courseSession($course);
        $code    = $this->occurrenceFor($course, $session);

        Sanctum::actingAs($student);
        foreach ([1, 2] as $_) {
            $response = $this->postJson("/api/student/sessions/{$session->id}/open-link")
                ->assertStatus(409)
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'USE_PROGRAM_JOIN')
                ->assertJsonPath('join_url', ProgramLinks::programUrl($course).'/sessions/'.$code);
            $this->assertStringNotContainsString('meet.example.test', $response->getContent());
            $this->assertArrayNotHasKey('meeting_url', $response->json());
        }
        $this->assertDatabaseCount('session_link_opens', 0);
        $this->assertDatabaseCount('program_join_attempts', 0);
    }

    public function test_a_soft_deleted_course_still_conceals_the_link_and_writes_no_link_open_row(): void
    {
        $course  = $this->course();
        $student = $this->enrolledStudent($course);
        $session = $this->courseSession($course);
        $this->occurrenceFor($course, $session);
        $course->delete();
        $this->assertNull($session->fresh()->course, 'the relation is blank for a soft-deleted course: the guard must not rely on it');

        Sanctum::actingAs($student);
        $response = $this->postJson("/api/student/sessions/{$session->id}/open-link")
            ->assertStatus(409)->assertJsonPath('code', 'USE_PROGRAM_JOIN');
        $this->assertStringNotContainsString('meet.example.test', $response->getContent());
        $this->assertDatabaseCount('session_link_opens', 0);
    }

    public function test_a_session_with_no_program_meeting_keeps_its_open_link_for_the_enrolled_student(): void
    {
        // no EMC join path (never backfilled, or the backfill could not link it): the eligible participant keeps the way in they had
        $course  = $this->course();
        $student = $this->enrolledStudent($course);
        $session = $this->courseSession($course);

        Sanctum::actingAs($student);
        $this->postJson("/api/student/sessions/{$session->id}/open-link")
            ->assertOk()->assertJson(['success' => true, 'meeting_url' => 'https://meet.example.test/room-1']);
        $this->assertDatabaseHas('session_link_opens', ['session_id' => $session->id, 'user_id' => $student->id]);
        $this->assertDatabaseCount('program_join_attempts', 0);   // not an EMC join: it has no program meeting to count against
    }

    public function test_the_endpoint_stays_about_course_sessions_even_when_an_lms_session_has_the_same_id(): void
    {
        $course  = $this->course();
        $student = $this->enrolledStudent($course);
        $session = $this->courseSession($course);

        // an LmsSession that the binder would pick first for the same numeric id
        LmsSession::query()->forceDelete();
        $lms = new LmsSession([
            'course_id' => $course->id, 'instructor_id' => $course->instructor_id, 'title' => 'Legacy', 'session_date' => now()->toDateString(),
            'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled',
        ]);
        $lms->id = $session->id;
        $lms->save();

        Sanctum::actingAs($student);
        // resolved as the CURRICULUM session (its own link), not as the live session that shares the id
        $this->postJson("/api/student/sessions/{$session->id}/open-link")
            ->assertOk()->assertJsonPath('meeting_url', 'https://meet.example.test/room-1');
        $this->occurrenceFor($course, $session);
        $this->postJson("/api/student/sessions/{$session->id}/open-link")
            ->assertStatus(409)->assertJsonPath('code', 'USE_PROGRAM_JOIN');
    }

    public function test_a_student_who_is_not_enrolled_is_refused_and_a_missing_session_is_a_404(): void
    {
        $course  = $this->course();
        $session = $this->courseSession($course);
        $outsider = User::factory()->create(['role' => 'student', 'is_active' => true]);

        Sanctum::actingAs($outsider);
        $this->postJson("/api/student/sessions/{$session->id}/open-link")->assertForbidden();
        $this->postJson('/api/student/sessions/999999/open-link')->assertNotFound();
        $this->assertDatabaseCount('session_link_opens', 0);
    }

    public function test_a_cancelled_or_link_less_session_never_reveals_anything_to_a_student_either(): void
    {
        $course  = $this->course();
        $student = $this->enrolledStudent($course);
        $cancelled = $this->courseSession($course, ['status' => 'cancelled']);
        $noLink    = $this->courseSession($course, ['meeting_link' => null]);

        Sanctum::actingAs($student);
        // without a program meeting: the legacy guards (cancelled 409, no link 422), and still no link in the body
        $r = $this->postJson("/api/student/sessions/{$cancelled->id}/open-link")->assertStatus(409);
        $this->assertStringNotContainsString('meet.example.test', $r->getContent());
        $this->postJson("/api/student/sessions/{$noLink->id}/open-link")->assertStatus(422);

        // with one: the EMC join page
        $this->occurrenceFor($course, $cancelled, 1);
        $this->occurrenceFor($course, $noLink, 2);
        $this->postJson("/api/student/sessions/{$cancelled->id}/open-link")->assertStatus(409)->assertJsonPath('code', 'USE_PROGRAM_JOIN');
        $this->postJson("/api/student/sessions/{$noLink->id}/open-link")->assertStatus(409)->assertJsonPath('code', 'USE_PROGRAM_JOIN');
        $this->assertDatabaseCount('session_link_opens', 0);
    }

    public function test_programs_staff_who_is_enrolled_keeps_the_legacy_behaviour_with_its_guards(): void
    {
        $course = $this->course();
        $admin  = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Registration::create([
            'user_id' => $admin->id, 'course_id' => $course->id, 'full_name' => $admin->name, 'email' => $admin->email,
            'phone' => '0500000000', 'status' => 'registered',
        ]);
        $session   = $this->courseSession($course);
        $cancelled = $this->courseSession($course, ['status' => 'cancelled']);
        $noLink    = $this->courseSession($course, ['meeting_link' => null]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/student/sessions/{$session->id}/open-link")->assertOk()->assertJson(['success' => true, 'meeting_url' => 'https://meet.example.test/room-1']);
        $this->assertDatabaseHas('session_link_opens', ['session_id' => $session->id, 'user_id' => $admin->id]);
        $this->postJson("/api/student/sessions/{$cancelled->id}/open-link")->assertStatus(409);
        $this->postJson("/api/student/sessions/{$noLink->id}/open-link")->assertStatus(422);
    }
}
