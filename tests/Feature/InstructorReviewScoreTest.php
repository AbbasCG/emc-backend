<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\AssignmentSubmissionAttempt;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsUploadFixtures;
use Tests\TestCase;

/**
 * What a review does to the SCORE, as the instructor's review window relies on it:
 *  - a request to resubmit WITHOUT a score keeps the grade as it was (never graded stays ungraded, a saved grade is not erased);
 *  - an explicit 0 is a real grade (0, not "no grade");
 *  - the student's own resubmission is the only thing that clears the grade, and it first keeps it in the attempt history.
 */
class InstructorReviewScoreTest extends TestCase
{
    use BuildsUploadFixtures;
    use RefreshDatabase;

    private User $student;

    private User $teacher;

    private Assignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->teacher = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        $profile = Instructor::create(['user_id' => $this->teacher->id, 'name' => $this->teacher->name, 'title' => 'Instructor']);
        $course = Course::factory()->create(['title' => 'English', 'status' => 'published', 'instructor_id' => $profile->id]);
        $this->student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        Registration::create([
            'user_id' => $this->student->id, 'course_id' => $course->id,
            'full_name' => $this->student->name, 'email' => $this->student->email, 'phone' => '0500000000', 'status' => 'registered',
        ]);
        $this->assignment = Assignment::create([
            'course_id' => $course->id, 'title' => 'HW', 'status' => 'published', 'max_score' => 20, 'resubmission_allowed' => true,
        ]);
    }

    private function studentSubmits(): AssignmentSubmission
    {
        $this->actingAs($this->student, 'sanctum')
            ->post("/api/student/assignments/{$this->assignment->id}/submit", ['files' => [UploadedFile::fake()->createWithContent('a.pdf', $this->pdfBytes())]], ['Accept' => 'application/json'])
            ->assertSuccessful();

        return AssignmentSubmission::where('assignment_id', $this->assignment->id)->where('user_id', $this->student->id)->firstOrFail();
    }

    private function review(AssignmentSubmission $s, array $payload)
    {
        return $this->actingAs($this->teacher, 'sanctum')->putJson("/api/instructor/submissions/{$s->id}/review", $payload);
    }

    private function reopen(AssignmentSubmission $s): array
    {
        return $this->actingAs($this->teacher, 'sanctum')->getJson("/api/instructor/submissions/{$s->id}")->assertOk()->json('data');
    }

    public function test_a_request_to_resubmit_without_a_score_leaves_a_never_graded_submission_ungraded(): void
    {
        $s = $this->studentSubmits();

        $this->review($s, ['status' => 'needs_revision', 'feedback' => 'أعد الصياغة'])->assertOk()->assertJsonPath('data.score', null);

        $this->assertNull($s->fresh()->score);
        $this->assertSame('needs_revision', $s->fresh()->status);

        $again = $this->reopen($s);
        $this->assertNull($again['score']);
        $this->assertNull($again['grade']);
        $this->assertSame('needs_revision', $again['status']);
        $this->assertSame('أعد الصياغة', $again['feedback']);
    }

    public function test_an_explicit_zero_is_a_real_grade_and_comes_back_as_zero(): void
    {
        $s = $this->studentSubmits();

        $this->review($s, ['status' => 'reviewed', 'score' => 0])->assertOk();

        $this->assertSame(0.0, (float) $s->fresh()->score);
        $this->assertNotNull($s->fresh()->score);

        $again = $this->reopen($s);
        $this->assertNotNull($again['score']);
        $this->assertSame(0.0, (float) $again['score']);
        $this->assertSame(20.0, (float) $again['max_score']);
    }

    public function test_an_explicit_score_with_a_resubmission_request_is_kept(): void
    {
        $s = $this->studentSubmits();

        $this->review($s, ['status' => 'needs_revision', 'score' => 7])->assertOk();

        $this->assertSame(7.0, (float) $this->reopen($s)['score']);
    }

    public function test_requesting_a_resubmission_does_not_erase_a_saved_grade_and_only_the_students_resubmission_clears_it(): void
    {
        $s = $this->studentSubmits();
        $this->review($s, ['status' => 'reviewed', 'score' => 15, 'feedback' => 'جيد'])->assertOk();

        // blank score box + «إعادة التسليم»: the grade is not sent, so it stays as it was
        $this->review($s, ['status' => 'needs_revision'])->assertOk();
        $this->assertSame(15.0, (float) $s->fresh()->score);
        $this->assertSame('needs_revision', $s->fresh()->status);
        $this->assertSame(15.0, (float) $this->reopen($s)['score']);

        // the student's own resubmission clears the grade, after keeping it in the attempt history
        $this->studentSubmits();
        $fresh = $s->fresh();
        $this->assertNull($fresh->score);
        $this->assertNull($fresh->feedback);
        $this->assertContains($fresh->status, ['submitted', 'late']);

        $attempt = AssignmentSubmissionAttempt::where('assignment_submission_id', $s->id)->orderByDesc('attempt_number')->firstOrFail();
        $this->assertSame(15.0, (float) $attempt->score);
        $this->assertSame('needs_revision', $attempt->status);
    }
}
