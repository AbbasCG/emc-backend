<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Instructor;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Services\ProgramOccurrenceService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GET /api/instructor/programs/{course}/occurrences (the meetings picker of the instructor attendance page) and the program_type /
 * session_format keys of GET /api/instructor/courses (the page hides attendance for a workshop from them).
 */
class ProgramInstructorOccurrencesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    private function course(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge(['status' => 'published', 'program_type' => 'course'], $over)));
    }

    private function workshop(): Course
    {
        return $this->course(['program_type' => 'one_session', 'session_format' => 'workshop_single_session']);
    }

    private function occurrence(Course $course, array $over = []): ProgramOccurrence
    {
        $seq = (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1;

        return ProgramOccurrence::query()->create(array_merge([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(), 'sequence' => $seq,
            'starts_at' => now()->addDays($seq)->format('Y-m-d H:i:s'), 'ends_at' => now()->addDays($seq)->addHour()->format('Y-m-d H:i:s'),
            'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ], $over));
    }

    private function user(string $role = 'student'): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()]);
    }

    private function enroll(User $user, Course $course): void
    {
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructorOf(?Course $course): array
    {
        $user = $this->user('instructor');
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        if ($course) {
            Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());
        }

        return [$user, $profile];
    }

    public function test_the_course_instructor_lists_the_meetings_with_counts_and_the_unique_attended(): void
    {
        $course = $this->course(['title' => 'دورة المحادثة']);
        [$instructor] = $this->instructorOf($course);
        $first = $this->occurrence($course);
        $second = $this->occurrence($course);
        [$a, $b, $c] = [$this->user(), $this->user(), $this->user()];
        foreach ([$a, $b, $c] as $u) {
            $this->enroll($u, $course);
        }
        ProgramJoinAttempt::query()->create(['occurrence_id' => $first->id, 'user_id' => $a->id, 'first_attempt_at' => now(), 'last_attempt_at' => now(), 'attempts_count' => 3]);
        // a and b confirmed in the first meeting, a again in the second: two DIFFERENT participants
        foreach ([[$first, $a], [$first, $b], [$second, $a]] as [$occ, $u]) {
            ProgramAttendance::query()->create(['occurrence_id' => $occ->id, 'user_id' => $u->id, 'status' => 'present', 'source' => 'sheet', 'confirmed_by' => $instructor->id, 'confirmed_at' => now()]);
        }
        ProgramAttendanceSheet::query()->create(['occurrence_id' => $first->id, 'status' => 'approved', 'approved_by' => $instructor->id, 'approved_at' => now()]);

        Sanctum::actingAs($instructor);
        $res = $this->getJson("/api/instructor/programs/{$course->id}/occurrences")->assertOk();

        $res->assertJsonPath('course.id', $course->id)->assertJsonPath('course.title', 'دورة المحادثة')->assertJsonPath('unique_attended', 2);
        $rows = collect($res->json('occurrences'));
        $this->assertSame([$first->id, $second->id], $rows->pluck('id')->all());
        $this->assertSame(['registered' => 3, 'tried_join' => 1, 'confirmed' => 2], $rows[0]['counts']);
        $this->assertSame('approved', $rows[0]['sheet_status']);
        $this->assertSame(['registered' => 3, 'tried_join' => 0, 'confirmed' => 1], $rows[1]['counts']);
        $this->assertSame('draft', $rows[1]['sheet_status']);
        $this->assertArrayHasKey('starts_at_utc', $rows[0]);
        $this->assertArrayHasKey('starts_at_nl', $rows[0]);
        $this->assertStringNotContainsString('meeting_link', $res->getContent());
    }

    public function test_a_workshop_is_refused_even_for_its_own_instructor(): void
    {
        $workshop = $this->workshop();
        [$instructor] = $this->instructorOf($workshop);
        $this->occurrence($workshop);

        Sanctum::actingAs($instructor);
        $this->getJson("/api/instructor/programs/{$workshop->id}/occurrences")
            ->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
    }

    public function test_another_instructor_and_a_student_are_refused_and_a_missing_course_is_a_404(): void
    {
        $course = $this->course();
        $this->instructorOf($course);
        $this->occurrence($course);
        [$other] = $this->instructorOf(null);

        Sanctum::actingAs($other);
        $this->getJson("/api/instructor/programs/{$course->id}/occurrences")->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->getJson('/api/instructor/programs/999999/occurrences')->assertNotFound();

        Sanctum::actingAs($this->user());
        $this->getJson("/api/instructor/programs/{$course->id}/occurrences")->assertForbidden();

        // another instructor of ANOTHER workshop gets the generic refusal, never the workshop code of a program that is not his
        $workshop = $this->workshop();
        Sanctum::actingAs($other);
        $this->getJson("/api/instructor/programs/{$workshop->id}/occurrences")->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_a_guest_is_unauthenticated(): void
    {
        $course = $this->course();
        $this->getJson("/api/instructor/programs/{$course->id}/occurrences")->assertUnauthorized();
    }

    public function test_the_instructor_course_list_exposes_the_program_type_and_session_format(): void
    {
        $course = $this->course(['program_type' => 'course', 'session_format' => 'multi_session']);
        [$instructor, $profile] = $this->instructorOf($course);
        $workshop = $this->workshop();
        Course::withoutEvents(fn () => $workshop->forceFill(['instructor_id' => $profile->id])->save());

        Sanctum::actingAs($instructor);
        $data = collect($this->getJson('/api/instructor/courses')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('course', $data[$course->id]['program_type']);
        $this->assertArrayHasKey('session_format', $data[$course->id]);
        $this->assertSame('one_session', $data[$workshop->id]['program_type']);
        $this->assertSame('workshop_single_session', $data[$workshop->id]['session_format']);
    }
}
