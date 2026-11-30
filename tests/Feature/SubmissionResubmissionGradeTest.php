<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a request for a new submission ("إعادة التسليم", stored `needs_revision`) does to the grade.
 *
 * Rules (InstructorSubmissionController::review / bulkReview, StudentAssignmentController::submit):
 *   - no score sent  → the stored score is kept as it is (NULL stays NULL = «لم يُقيَّم»);
 *   - an explicit 0  → a real grade of 0;
 *   - a score saved earlier survives the request unchanged (it cannot be cleared from here);
 *   - when the student actually resubmits, the old row (score, feedback) is snapshotted into the
 *     attempt history first, then the current score and feedback are reset to NULL.
 */
class SubmissionResubmissionGradeTest extends TestCase
{
    use RefreshDatabase;

    private User $instructorUser;

    private User $student;

    private Assignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instructorUser = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        $profile = Instructor::create(['user_id' => $this->instructorUser->id, 'name' => $this->instructorUser->name, 'title' => 'Instructor']);
        $course = Course::factory()->create(['title' => 'English', 'status' => 'published', 'instructor_id' => $profile->id]);

        $this->student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        Registration::create([
            'user_id' => $this->student->id, 'course_id' => $course->id, 'full_name' => $this->student->name,
            'email' => $this->student->email, 'phone' => '0500000000', 'status' => 'registered',
        ]);

        $this->assignment = Assignment::create(['course_id' => $course->id, 'title' => 'HW', 'status' => 'published', 'max_score' => 20]);
    }

    private function submission(array $over = []): AssignmentSubmission
    {
        return AssignmentSubmission::create(array_merge([
            'assignment_id' => $this->assignment->id, 'user_id' => $this->student->id,
            'text_answer' => 'first answer', 'status' => 'submitted', 'submitted_at' => now()->subDay(),
        ], $over));
    }

    private function review(AssignmentSubmission $s, array $payload)
    {
        return $this->actingAs($this->instructorUser, 'sanctum')
            ->putJson("/api/instructor/submissions/{$s->id}/review", $payload);
    }

    /** What the instructor sees when the submission is opened again. */
    private function reopen(AssignmentSubmission $s): array
    {
        return $this->actingAs($this->instructorUser, 'sanctum')
            ->getJson("/api/instructor/submissions/{$s->id}")->assertOk()->json('data');
    }

    public function test_a_request_to_resubmit_without_a_score_leaves_an_ungraded_submission_ungraded(): void
    {
        $s = $this->submission();

        // Exactly what the review window sends for a blank score: no score key at all.
        $this->review($s, ['status' => 'needs_revision', 'feedback' => 'أعد الترجمة'])->assertOk()
            ->assertJsonPath('data.score', null)->assertJsonPath('data.status', 'needs_revision');

        $this->assertNull($s->fresh()->score);
        $this->assertSame('needs_revision', $s->fresh()->status);

        $again = $this->reopen($s);
        $this->assertNull($again['score']);
        $this->assertSame('needs_revision', $again['status']);
        $this->assertEquals(20, $again['max_score']);
    }

    public function test_an_explicit_zero_is_saved_and_reopened_as_a_real_zero(): void
    {
        $s = $this->submission();

        $this->review($s, ['status' => 'needs_revision', 'score' => 0])->assertOk()->assertJsonPath('data.score', 0);

        $this->assertSame(0.0, (float) $s->fresh()->score);
        $this->assertNotNull($s->fresh()->score);
        $again = $this->reopen($s);
        $this->assertSame(0, (int) $again['score']);
        $this->assertNotNull($again['score']);
        $this->assertEquals(20, $again['max_score']); // shown as «0 / 20»
    }

    public function test_a_previously_saved_grade_survives_a_request_to_resubmit_without_a_score(): void
    {
        $s = $this->submission(['status' => 'graded', 'score' => 15, 'feedback' => 'جيد', 'reviewed_at' => now()]);

        $this->review($s, ['status' => 'needs_revision', 'feedback' => 'حسّن الخاتمة'])->assertOk()
            ->assertJsonPath('data.status', 'needs_revision');

        $this->assertEquals(15, $s->fresh()->score);
        $this->assertSame('حسّن الخاتمة', $s->fresh()->feedback);
        $this->assertEquals(15, $this->reopen($s)['score']);
    }

    public function test_an_explicit_null_score_does_not_clear_a_saved_grade_either(): void
    {
        $s = $this->submission(['status' => 'graded', 'score' => 15, 'reviewed_at' => now()]);

        $this->review($s, ['status' => 'needs_revision', 'score' => null])->assertOk();

        $this->assertEquals(15, $s->fresh()->score);
    }

    public function test_a_previously_saved_grade_can_be_replaced_by_an_explicit_score_with_the_request(): void
    {
        $s = $this->submission(['status' => 'graded', 'score' => 15, 'reviewed_at' => now()]);

        $this->review($s, ['status' => 'needs_revision', 'score' => 0])->assertOk();

        $this->assertSame(0.0, (float) $s->fresh()->score);
    }

    public function test_the_bulk_request_to_resubmit_sends_no_score_and_keeps_each_grade_as_it_was(): void
    {
        $other = User::factory()->create(['role' => 'student', 'is_active' => true]);
        Registration::create([
            'user_id' => $other->id, 'course_id' => $this->assignment->course_id, 'full_name' => $other->name,
            'email' => $other->email, 'phone' => '0500000001', 'status' => 'registered',
        ]);
        $ungraded = $this->submission();
        $graded = $this->submission(['user_id' => $other->id, 'status' => 'graded', 'score' => 12, 'reviewed_at' => now()]);

        // Exactly what the page sends for bulk «إعادة التسليم»: no score key.
        $this->actingAs($this->instructorUser, 'sanctum')->putJson('/api/instructor/submissions/bulk-review', [
            'submission_ids' => [$ungraded->id, $graded->id], 'status' => 'needs_revision',
        ])->assertOk()->assertJsonPath('updated_count', 2);

        $this->assertNull($ungraded->fresh()->score);
        $this->assertEquals(12, $graded->fresh()->score);
    }

    public function test_when_the_student_resubmits_the_old_grade_moves_to_history_and_the_new_attempt_is_ungraded(): void
    {
        $s = $this->submission(['status' => 'graded', 'score' => 15, 'feedback' => 'جيد', 'reviewed_at' => now()]);
        $this->review($s, ['status' => 'needs_revision', 'feedback' => 'حسّن الخاتمة'])->assertOk();

        $this->actingAs($this->student, 'sanctum')
            ->postJson("/api/student/assignments/{$this->assignment->id}/submit", ['text_answer' => 'second answer'])
            ->assertSuccessful();

        $fresh = $s->fresh();
        $this->assertNull($fresh->score);
        $this->assertNull($fresh->feedback);
        $this->assertSame('second answer', $fresh->text_answer);
        $this->assertNull($this->reopen($s)['score']); // the new attempt reads «لم يُقيَّم»

        $history = $this->actingAs($this->instructorUser, 'sanctum')
            ->getJson("/api/instructor/submissions/{$s->id}/history")->assertOk()->json('data');
        $previous = collect($history)->firstWhere('text_answer', 'first answer');
        $this->assertNotNull($previous, 'the previous attempt is kept in the history');
        $this->assertEquals(15, $previous['score']);
        $this->assertSame('needs_revision', $previous['status']);
        $this->assertSame('حسّن الخاتمة', $previous['feedback']);
    }
}
