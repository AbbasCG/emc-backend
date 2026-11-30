<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\AssignmentSubmissionFile;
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
 * Showing a submission's file INSIDE the instructor's review window: GET /api/submissions/{id}/files/{file}/preview.
 * Same access rule as the download; inline only for PDF, jpeg / png / webp and plain text / csv; every other type (Office
 * documents, .rar and the other archives) is a 415 with an Arabic message; nothing is converted or sent outside.
 */
class SubmissionFilePreviewTest extends TestCase
{
    use BuildsUploadFixtures;
    use RefreshDatabase;

    private User $student;

    private User $teacher;

    private Instructor $profile;

    private Course $course;

    private Assignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->teacher = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        $this->profile = Instructor::create(['user_id' => $this->teacher->id, 'name' => $this->teacher->name, 'title' => 'Instructor']);
        $this->course = Course::factory()->create(['title' => 'English', 'status' => 'published', 'instructor_id' => $this->profile->id]);
        $this->student = $this->enrolledStudent($this->course);
        $this->assignment = Assignment::create([
            'course_id' => $this->course->id, 'title' => 'HW', 'status' => 'published', 'max_score' => 20, 'resubmission_allowed' => true,
        ]);
    }

    private function enrolledStudent(Course $course): User
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        Registration::create([
            'user_id' => $student->id, 'course_id' => $course->id,
            'full_name' => $student->name, 'email' => $student->email, 'phone' => '0500000000', 'status' => 'registered',
        ]);

        return $student;
    }

    private function submitFile(string $name, string $bytes, ?User $as = null): AssignmentSubmissionFile
    {
        $this->actingAs($as ?? $this->student, 'sanctum')
            ->post("/api/student/assignments/{$this->assignment->id}/submit", ['files' => [UploadedFile::fake()->createWithContent($name, $bytes)]], ['Accept' => 'application/json'])
            ->assertSuccessful();

        return AssignmentSubmissionFile::orderByDesc('id')->firstOrFail();
    }

    private function previewUrl(AssignmentSubmissionFile $f): string
    {
        return "/api/submissions/{$f->submission_id}/files/{$f->id}/preview";
    }

    private function otherInstructor(): User
    {
        $other = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        Instructor::create(['user_id' => $other->id, 'name' => $other->name, 'title' => 'Instructor']);

        return $other;
    }

    public function test_the_course_instructor_opens_a_pdf_inline_with_safe_headers(): void
    {
        $file = $this->submitFile('ملف الطالب.pdf', $this->pdfBytes());

        $response = $this->actingAs($this->teacher, 'sanctum')->get($this->previewUrl($file))->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($this->pdfBytes(), $response->streamedContent());
    }

    public function test_images_open_inline_with_a_locked_down_csp(): void
    {
        foreach ([['a.png', $this->pngBytes(), 'image/png'], ['b.jpg', $this->jpgBytes(), 'image/jpeg'], ['c.webp', $this->webpBytes(), 'image/webp']] as [$name, $bytes, $mime]) {
            $file = $this->submitFile($name, $bytes);
            $response = $this->actingAs($this->teacher, 'sanctum')->get($this->previewUrl($file))->assertOk();

            $this->assertSame($mime, $response->headers->get('Content-Type'));
            $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
            $this->assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        }
    }

    public function test_plain_text_is_served_as_inert_text_and_never_as_html(): void
    {
        $file = $this->submitFile('answer.txt', "<script>alert(document.cookie)</script>\nإجابتي");

        $response = $this->actingAs($this->teacher, 'sanctum')->get($this->previewUrl($file))->assertOk();

        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('html', (string) $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('0', $response->headers->get('X-Preview-Truncated'));
        $this->assertStringContainsString('إجابتي', $response->getContent());
    }

    public function test_a_large_text_file_is_cut_on_a_character_boundary_and_flagged(): void
    {
        $file = $this->submitFile('long.txt', str_repeat('ا', 200000));   // ~400 KB of two-byte Arabic letters

        $response = $this->actingAs($this->teacher, 'sanctum')->get($this->previewUrl($file))->assertOk();

        $this->assertSame('1', $response->headers->get('X-Preview-Truncated'));
        $body = $response->getContent();
        $this->assertLessThanOrEqual(262144, strlen($body));
        $this->assertTrue(mb_check_encoding($body, 'UTF-8'), 'never cut in the middle of a letter');
    }

    public function test_a_file_name_with_a_percent_sign_previews_fine_and_arabic_names_survive(): void
    {
        foreach (['100%.txt', 'نتيجة 50%.txt'] as $name) {
            $file = $this->submitFile($name, 'نص عادي');
            $response = $this->actingAs($this->teacher, 'sanctum')->get($this->previewUrl($file))->assertOk();

            $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
            $this->assertStringNotContainsString("\n", (string) $response->headers->get('Content-Disposition'));        }
    }

    public function test_windows_1256_and_utf16_text_are_shown_as_readable_arabic(): void
    {
        $arabic = 'مرحبا بالعالم';

        $cp1256 = $this->submitFile('excel.txt', iconv('UTF-8', 'Windows-1256', $arabic));
        $response = $this->actingAs($this->teacher, 'sanctum')->get($this->previewUrl($cp1256))->assertOk();
        $this->assertSame($arabic, $response->getContent());

        // the other encodings the converter knows (the upload check decides what may be stored; this is what the preview does with it)
        $this->assertSame($arabic, \App\Support\SubmissionFilePreview::toUtf8("\xFF\xFE".mb_convert_encoding($arabic, 'UTF-16LE', 'UTF-8')));
        $this->assertSame($arabic, \App\Support\SubmissionFilePreview::toUtf8("\xFE\xFF".mb_convert_encoding($arabic, 'UTF-16BE', 'UTF-8')));
        $this->assertSame($arabic, \App\Support\SubmissionFilePreview::toUtf8("\xEF\xBB\xBF".$arabic));
        // UTF-8 cut in the middle of its last letter is still UTF-8, never mistaken for Windows-1256
        $cut = substr($arabic, 0, strlen($arabic) - 1);
        $this->assertSame(mb_strcut($arabic, 0, strlen($arabic) - 1, 'UTF-8'), \App\Support\SubmissionFilePreview::toUtf8($cut));
    }

    public function test_the_truncation_flag_is_exposed_to_the_browser_across_origins(): void
    {
        $this->assertContains('X-Preview-Truncated', config('cors.exposed_headers'));
        $this->assertContains('Content-Disposition', config('cors.exposed_headers'));
    }

    public function test_office_documents_and_archives_have_no_preview_but_a_pointer_to_the_download(): void
    {
        $cases = [
            // Word (.docx) is NOT here any more: it is previewed as a converted PDF (SubmissionDocxPreviewTest). Excel stays download-only.
            ['sheet.xlsx', $this->ooxmlBytes('xl')],
            ['archive.rar', $this->rarBytes()],
            ['bundle.zip', $this->zipBytes()],
            ['seven.7z', $this->sevenZipBytes()],
        ];

        foreach ($cases as [$name, $bytes]) {
            $file = $this->submitFile($name, $bytes);
            $response = $this->actingAs($this->teacher, 'sanctum')->getJson($this->previewUrl($file))->assertStatus(415);

            $this->assertSame('PREVIEW_UNSUPPORTED', $response->json('code'));
            $this->assertSame('المعاينة غير متاحة لهذا النوع من الملفات. يمكنك تنزيله.', $response->json('message'));
            $this->assertStringContainsString("/files/{$file->id}/download", $response->json('download_url'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        }
    }

    public function test_an_instructor_of_another_course_a_classmate_and_a_guest_cannot_preview(): void
    {
        $file = $this->submitFile('mine.pdf', $this->pdfBytes());

        $this->actingAs($this->otherInstructor(), 'sanctum')->getJson($this->previewUrl($file))->assertStatus(403);
        $this->actingAs($this->enrolledStudent($this->course), 'sanctum')->getJson($this->previewUrl($file))->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->getJson($this->previewUrl($file))->assertStatus(401);

        // the owner and an admin still can
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->student, 'sanctum')->get($this->previewUrl($file))->assertOk();
        $this->actingAs($admin, 'sanctum')->get($this->previewUrl($file))->assertOk();
    }

    public function test_a_file_id_from_another_submission_is_not_reachable(): void
    {
        $mine = $this->submitFile('mine.pdf', $this->pdfBytes());
        $classmate = $this->enrolledStudent($this->course);
        $theirs = $this->submitFile('theirs.png', $this->pngBytes(), $classmate);

        // my submission + THEIR file id: the file does not belong to it
        $this->actingAs($this->teacher, 'sanctum')->getJson("/api/submissions/{$mine->submission_id}/files/{$theirs->id}/preview")->assertStatus(404);
        $this->actingAs($this->teacher, 'sanctum')->getJson("/api/submissions/{$mine->submission_id}/files/999999/preview")->assertStatus(404);
        $this->actingAs($this->teacher, 'sanctum')->getJson("/api/submissions/{$mine->submission_id}/files/abc/preview")->assertStatus(404);
    }

    public function test_a_missing_physical_file_is_a_404_in_arabic_not_a_500(): void
    {
        $file = $this->submitFile('gone.pdf', $this->pdfBytes());
        Storage::disk('private')->delete($file->stored_path);

        $response = $this->actingAs($this->teacher, 'sanctum')->getJson($this->previewUrl($file))->assertStatus(404);

        $this->assertSame('الملف غير موجود.', $response->json('message'));
    }

    public function test_the_attachment_payload_says_what_can_be_previewed_and_where(): void
    {
        // two files of ONE submission (the current attempt)
        $this->actingAs($this->student, 'sanctum')
            ->post("/api/student/assignments/{$this->assignment->id}/submit", ['files' => [
                UploadedFile::fake()->createWithContent('a.pdf', $this->pdfBytes()),
                UploadedFile::fake()->createWithContent('b.rar', $this->rarBytes()),
            ]], ['Accept' => 'application/json'])->assertSuccessful();
        $pdf = AssignmentSubmissionFile::where('original_name', 'a.pdf')->firstOrFail();
        $rar = AssignmentSubmissionFile::where('original_name', 'b.rar')->firstOrFail();

        $show = $this->actingAs($this->teacher, 'sanctum')->getJson("/api/instructor/submissions/{$pdf->submission_id}")->assertOk();
        $attachments = collect($show->json('data.attachments') ?? $show->json('attachments'))->keyBy('id');

        $this->assertSame('pdf', $attachments[$pdf->id]['preview_kind'] ?? null);
        $this->assertStringContainsString("/files/{$pdf->id}/preview", $attachments[$pdf->id]['preview_url']);
        $this->assertArrayHasKey('preview_kind', $attachments[$rar->id]);
        $this->assertNull($attachments[$rar->id]['preview_kind']);
        $this->assertNull($attachments[$rar->id]['preview_url']);
    }

    public function test_a_legacy_single_file_previews_through_the_instructor_file_endpoint_only_for_pdf_and_images(): void
    {
        Storage::disk('private')->put('assignment-submissions/old.pdf', $this->pdfBytes());
        Storage::disk('private')->put('assignment-submissions/old.rar', $this->rarBytes());
        $pdf = AssignmentSubmission::updateOrCreate(
            ['assignment_id' => $this->assignment->id, 'user_id' => $this->student->id],
            ['file_path' => 'assignment-submissions/old.pdf', 'text_answer' => 'x', 'status' => 'submitted', 'submitted_at' => now()],
        );

        $legacy = app(\App\Services\AssignmentUploads\AssignmentSubmissionFileService::class)->attachmentsFor($pdf->fresh())[0];
        $this->assertSame('legacy', $legacy['id']);
        $this->assertSame('pdf', $legacy['preview_kind']);
        $this->assertStringContainsString("/instructor/submissions/{$pdf->id}/file", $legacy['preview_url']);

        $pdf->update(['file_path' => 'assignment-submissions/old.rar']);
        $archive = app(\App\Services\AssignmentUploads\AssignmentSubmissionFileService::class)->attachmentsFor($pdf->fresh())[0];
        $this->assertNull($archive['preview_kind']);
        $this->assertNull($archive['preview_url']);
    }
}
