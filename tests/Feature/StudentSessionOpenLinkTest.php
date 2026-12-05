<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\LmsSession;
use App\Models\Registration;
use App\Models\SessionLinkOpen;
use App\Models\User;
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

    public function test_an_enrolled_student_gets_the_meeting_url_and_the_open_is_recorded(): void
    {
        $course  = $this->course();
        $student = $this->enrolledStudent($course);
        $session = $this->courseSession($course);

        Sanctum::actingAs($student);
        $this->postJson("/api/student/sessions/{$session->id}/open-link")
            ->assertOk()
            ->assertJson(['success' => true, 'meeting_url' => 'https://meet.example.test/room-1']);

        $this->assertDatabaseHas('session_link_opens', ['session_id' => $session->id, 'session_type' => 'course_session', 'user_id' => $student->id]);

        // a second click updates the same row
        $this->postJson("/api/student/sessions/{$session->id}/open-link")->assertOk();
        $this->assertSame(1, SessionLinkOpen::query()->where('session_id', $session->id)->where('user_id', $student->id)->count());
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
        $this->postJson("/api/student/sessions/{$session->id}/open-link")
            ->assertOk()
            ->assertJson(['meeting_url' => 'https://meet.example.test/room-1']);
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

    public function test_a_cancelled_session_is_refused_and_a_session_without_a_link_is_a_422(): void
    {
        $course  = $this->course();
        $student = $this->enrolledStudent($course);
        $cancelled = $this->courseSession($course, ['status' => 'cancelled']);
        $noLink    = $this->courseSession($course, ['meeting_link' => null]);

        Sanctum::actingAs($student);
        $this->postJson("/api/student/sessions/{$cancelled->id}/open-link")->assertStatus(409);
        $this->postJson("/api/student/sessions/{$noLink->id}/open-link")->assertStatus(422);
    }
}
