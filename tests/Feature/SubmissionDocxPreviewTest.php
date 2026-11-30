<?php

namespace Tests\Feature;

use App\Jobs\ConvertSubmissionDocumentJob;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\AssignmentSubmissionFile;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\Registration;
use App\Models\SubmissionDocumentPreview;
use App\Models\User;
use App\Services\SubmissionPreviews\DocumentPreviewService;
use App\Services\SubmissionPreviews\OfficeConversionException;
use App\Services\SubmissionPreviews\OfficeToPdfConverter;
use App\Support\SubmissionFilePreview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsUploadFixtures;
use Tests\TestCase;

/**
 * Showing a Word (.docx) attachment INSIDE the instructor's review window: the server converts it to a PDF in a background job
 * (LibreOffice in production, a fake engine here), keeps the PDF on the private disk and serves it through the SAME access
 * rule as the download. Conversion itself is exercised with the real engine by `submissions:check-preview-converter`.
 */
class SubmissionDocxPreviewTest extends TestCase
{
    use BuildsUploadFixtures;
    use RefreshDatabase;

    private User $student;

    private User $teacher;

    private Course $course;

    private Assignment $assignment;

    private FakeOfficeConverter $engine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->engine = new FakeOfficeConverter();
        $this->app->instance(OfficeToPdfConverter::class, $this->engine);

        $this->teacher = $this->makeInstructor();
        $this->course = Course::factory()->create(['title' => 'English', 'status' => 'published', 'instructor_id' => $this->teacher->instructorProfile->id ?? Instructor::where('user_id', $this->teacher->id)->value('id')]);
        $this->student = $this->enrolledStudent($this->course);
        $this->assignment = Assignment::create(['course_id' => $this->course->id, 'title' => 'HW', 'status' => 'published', 'max_score' => 20, 'resubmission_allowed' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/tmp/office-preview'));
        parent::tearDown();
    }

    private function makeInstructor(): User
    {
        $user = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        Instructor::create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'Instructor']);

        return $user;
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

    /** A real submission made through the student endpoint, so the upload rules run. */
    private function submitDocx(?User $as = null, string $unique = 'a', ?Assignment $assignment = null): AssignmentSubmissionFile
    {
        $assignment ??= $this->assignment;
        $bytes = $this->ooxmlBytes('word', true, ['word/unique.xml' => '<u>'.$unique.'</u>']);

        $this->actingAs($as ?? $this->student, 'sanctum')
            ->post("/api/student/assignments/{$assignment->id}/submit", ['files' => [UploadedFile::fake()->createWithContent('تقرير.docx', $bytes)]], ['Accept' => 'application/json'])
            ->assertSuccessful();

        return AssignmentSubmissionFile::orderByDesc('id')->firstOrFail();
    }

    /** An attachment whose bytes bypassed the upload rules (an old upload, or a file changed on disk). */
    private function rawAttachment(string $bytes, string $name = 'old.docx'): AssignmentSubmissionFile
    {
        $submission = AssignmentSubmission::firstOrCreate(
            ['assignment_id' => $this->assignment->id, 'user_id' => $this->student->id],
            ['status' => 'submitted', 'submitted_at' => now()],
        );
        $path = 'assignment-submissions/legacy/'.Str::uuid().'.docx';
        Storage::disk('private')->put($path, $bytes);

        return AssignmentSubmissionFile::create([
            'submission_id' => $submission->id, 'attempt_number' => 0, 'original_name' => $name, 'stored_path' => $path,
            'mime' => SubmissionFilePreview::DOCX_MIME, 'extension' => 'docx', 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
        ]);
    }

    private function url(AssignmentSubmissionFile $f): string
    {
        return "/api/submissions/{$f->submission_id}/files/{$f->id}/preview";
    }

    private function open(AssignmentSubmissionFile $f, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->teacher, 'sanctum')->get($this->url($f));
    }

    private function convertNow(AssignmentSubmissionFile $f): void
    {
        $p = SubmissionDocumentPreview::where('sha256', $f->sha256)->firstOrFail();
        app(DocumentPreviewService::class)->convert($p->id, 'private', $f->stored_path);
    }

    private function workDirs(): array
    {
        $base = storage_path('app/tmp/office-preview');

        return is_dir($base) ? File::directories($base) : [];
    }

    // ── what the attachment list promises ────────────────────────────────────────────────────────────────────

    public function test_a_word_document_is_offered_for_preview_only_when_a_converter_is_installed(): void
    {
        $f = $this->submitDocx();
        $payload = fn () => collect($this->actingAs($this->teacher, 'sanctum')->getJson("/api/instructor/submissions/{$f->submission_id}")->assertOk()->json('data.attachments'))->firstWhere('id', $f->id);

        $this->assertSame('document', $payload()['preview_kind']);
        $this->assertStringEndsWith($this->url($f), $payload()['preview_url']);

        $this->engine->available = false;
        $this->assertNull($payload()['preview_kind']);
        $this->assertNull($payload()['preview_url']);
    }

    public function test_only_docx_is_a_document_excel_powerpoint_legacy_doc_and_archives_stay_download_only(): void
    {
        $this->assertSame('document', SubmissionFilePreview::kindForMime(SubmissionFilePreview::DOCX_MIME));
        foreach (['application/msword', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/vnd.rar', 'application/zip'] as $mime) {
            $this->assertNull(SubmissionFilePreview::kindForMime($mime), $mime);
        }
    }

    public function test_without_a_converter_the_preview_answers_503_with_the_download(): void
    {
        $f = $this->submitDocx();
        $this->engine->available = false;

        $this->open($f)->assertStatus(503)->assertJsonPath('reason', 'UNAVAILABLE')->assertJsonPath('retryable', true)->assertJsonStructure(['download_url']);
        $this->assertSame(0, SubmissionDocumentPreview::count());
    }

    // ── first open, ready, reuse, concurrency ────────────────────────────────────────────────────────────────

    public function test_the_first_open_queues_one_conversion_and_a_simultaneous_second_open_does_not_start_another(): void
    {
        Queue::fake();
        $f = $this->submitDocx();

        $this->open($f)->assertStatus(202)->assertJsonPath('code', 'PREVIEW_PREPARING')->assertHeader('Retry-After', '2');
        $this->open($f)->assertStatus(202);
        $this->open($f)->assertStatus(202);

        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 1);
        $this->assertSame(1, SubmissionDocumentPreview::count());
        $this->assertSame(0, $this->engine->calls);
    }

    public function test_once_converted_the_pdf_opens_inline_privately_and_is_reused_without_converting_again(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        $r = $this->open($f)->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', $r->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF-', $r->streamedContent());

        $this->open($f)->assertOk();
        $this->assertSame(1, $this->engine->calls, 'opened three times, converted once');

        $row = SubmissionDocumentPreview::firstOrFail();
        $this->assertSame('ready', $row->status);
        Storage::disk('private')->assertExists($row->pdf_path);
        $this->assertStringStartsWith('submission-previews/', $row->pdf_path);
        $this->assertNotNull($row->fresh()->last_served_at);
    }

    public function test_the_same_document_sent_by_two_students_is_converted_once_and_each_instructor_is_checked_on_their_own(): void
    {
        Queue::fake();
        $first = $this->submitDocx(unique: 'same');
        $this->open($first)->assertStatus(202);
        $this->convertNow($first);

        $other = $this->enrolledStudent($this->course);
        $second = $this->submitDocx($other, 'same');
        $this->assertSame($first->sha256, $second->sha256);

        $this->open($second)->assertOk();
        $this->assertSame(1, $this->engine->calls);
        $this->assertSame(1, SubmissionDocumentPreview::count());

        // the ready PDF does not make the file reachable by someone with no right to it
        $stranger = $this->makeInstructor();
        $this->open($second, $stranger)->assertForbidden();
    }

    public function test_running_the_same_conversion_twice_at_once_converts_once(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $p = SubmissionDocumentPreview::firstOrFail();

        $svc = app(DocumentPreviewService::class);
        $svc->convert($p->id, 'private', $f->stored_path);
        $svc->convert($p->id, 'private', $f->stored_path);

        $this->assertSame(1, $this->engine->calls);
        $this->assertSame('ready', $p->fresh()->status);
    }

    public function test_the_queue_job_itself_converts_and_leaves_no_temporary_files(): void
    {
        $f = $this->submitDocx();
        // sync queue: the first request runs the job inside itself; the answer to THAT request is still «preparing»
        $this->open($f)->assertStatus(202);

        $this->assertSame(1, $this->engine->calls);
        $this->assertSame([], $this->workDirs(), 'the job directory is removed after success');
        $this->open($f)->assertOk();
    }

    // ── replaced / other content ─────────────────────────────────────────────────────────────────────────────

    public function test_a_replaced_attachment_never_shows_the_old_pdf(): void
    {
        Queue::fake();
        $old = $this->submitDocx(unique: 'version-one');
        $this->open($old)->assertStatus(202);
        $this->convertNow($old);
        $oldPdf = $this->open($old)->assertOk()->streamedContent();

        // the student resubmits other content: the current attachment is a NEW row with other bytes
        $this->actingAs($this->teacher, 'sanctum')->putJson("/api/instructor/submissions/{$old->submission_id}/review", ['status' => 'needs_revision'])->assertOk();
        $new = $this->submitDocx(unique: 'version-two');
        $this->assertNotSame($old->sha256, $new->sha256);
        $this->assertSame($old->submission_id, $new->submission_id);

        $this->open($new)->assertStatus(202);                    // not the old PDF
        $this->convertNow($new);
        $newPdf = $this->open($new)->assertOk()->streamedContent();

        $this->assertNotSame($oldPdf, $newPdf);
        $this->assertSame(2, SubmissionDocumentPreview::count());
    }

    public function test_a_deleted_attachment_can_no_longer_be_previewed(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);
        $this->open($f)->assertOk();

        $f->delete();
        $this->open($f)->assertNotFound();
    }

    public function test_a_file_that_changed_on_disk_after_the_preview_was_requested_fails_instead_of_filing_the_wrong_pdf(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        Storage::disk('private')->put($f->stored_path, $this->ooxmlBytes('word', true, ['word/other.xml' => 'swapped']));

        $this->convertNow($f);

        $this->assertSame('failed', SubmissionDocumentPreview::firstOrFail()->status);
        $this->assertSame(0, $this->engine->calls);
        $this->assertSame([], $this->workDirs());
    }

    // ── authorization ───────────────────────────────────────────────────────────────────────────────────────

    public function test_access_is_the_same_as_the_download_before_and_after_the_pdf_exists(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $otherInstructor = $this->makeInstructor();
        $otherStudent = $this->enrolledStudent($this->course);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        foreach ([false, true] as $converted) {
            if ($converted) {
                $this->open($f)->assertStatus(202);
                $this->convertNow($f);
            }

            $this->open($f, $otherInstructor)->assertForbidden();
            $this->open($f, $otherStudent)->assertForbidden();
            $this->open($f)->assertStatus($converted ? 200 : 202);                      // the course's instructor
            // the student who submitted may SEE a finished preview but never starts a conversion
            $converted ? $this->open($f, $this->student)->assertOk() : $this->open($f, $this->student)->assertStatus(422)->assertJsonPath('reason', 'NOT_READY');
            $this->open($f, $admin)->assertStatus($converted ? 200 : 202);
        }

        $this->app['auth']->forgetGuards();
        $this->getJson($this->url($f))->assertUnauthorized();
        // nothing was started on behalf of the people who were refused
        $this->assertSame(1, SubmissionDocumentPreview::count());
    }

    public function test_the_student_who_submitted_cannot_start_a_conversion_so_cannot_flood_the_queue(): void
    {
        Queue::fake();
        foreach (range(1, 4) as $i) {
            $student = $this->enrolledStudent($this->course);
            $f = $this->submitDocx($student, 'flood'.$i);
            $this->open($f, $student)->assertStatus(422)->assertJsonPath('reason', 'NOT_READY')->assertJsonPath('retryable', false);
        }

        Queue::assertNotPushed(ConvertSubmissionDocumentJob::class);    // (notifications of the submissions themselves are not ours)
        $this->assertSame(0, SubmissionDocumentPreview::count());
    }

    public function test_only_this_many_conversions_run_at_once_and_the_rest_are_told_to_wait(): void
    {
        Queue::fake();
        config(['submission_previews.max_in_flight' => 1]);
        $first = $this->submitDocx(unique: 'one');
        $second = $this->submitDocx($this->enrolledStudent($this->course), 'two');

        $this->open($first)->assertStatus(202);
        $busy = $this->open($second)->assertStatus(503)->assertJsonPath('reason', 'BUSY')->assertJsonPath('retryable', true);
        $busy->assertHeader('Retry-After', '30');
        $this->assertSame(1, SubmissionDocumentPreview::count());

        // the one already in flight is unaffected, and once it is done the other may start
        $this->open($first)->assertStatus(202);
        $this->convertNow($first);
        $this->open($second)->assertStatus(202);
        $this->assertSame(2, SubmissionDocumentPreview::count());
    }

    public function test_a_file_id_from_another_submission_is_a_404_and_never_a_cross_submission_read(): void
    {
        Queue::fake();
        $mine = $this->submitDocx();
        $otherStudent = $this->enrolledStudent($this->course);
        $theirs = $this->submitDocx($otherStudent, 'theirs');

        $this->actingAs($this->teacher, 'sanctum')->get("/api/submissions/{$mine->submission_id}/files/{$theirs->id}/preview")->assertNotFound();
    }

    // ── documents that cannot be previewed ───────────────────────────────────────────────────────────────────

    public function test_each_kind_of_bad_document_gets_its_own_arabic_answer_with_the_download_and_leaves_no_temp_files(): void
    {
        Queue::fake();
        $cases = [
            'CORRUPT'            => 'PK this is not really a zip',
            'PASSWORD_PROTECTED' => "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600),
            'UNSAFE_CONTENT'     => $this->ooxmlBytes('word', true, ['word/vbaProject.bin' => 'macro']),
        ];

        foreach ($cases as $code => $bytes) {
            $f = $this->rawAttachment($bytes);
            $this->open($f)->assertStatus(202);
            $this->convertNow($f);

            $r = $this->open($f)->assertStatus(422);
            $r->assertJsonPath('code', 'PREVIEW_FAILED')->assertJsonPath('reason', $code)->assertJsonPath('retryable', false);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $r->json('message'));
            $this->assertStringContainsString("/files/{$f->id}/download", $r->json('download_url'));
            $this->assertSame([], $this->workDirs(), $code);
        }
        $this->assertSame(0, $this->engine->calls, 'an unsafe or broken document never reaches the engine');
    }

    public function test_an_external_image_link_is_refused_but_a_plain_hyperlink_is_fine(): void
    {
        Queue::fake();
        $ext = fn (string $type, string $target) => $this->ooxmlBytes('word', true, ['word/_rels/document.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$type.'" Target="'.$target.'" TargetMode="External"/></Relationships>']);

        $bad = $this->rawAttachment($ext('image', 'http://203.0.113.9/track.png'));
        $this->open($bad)->assertStatus(202);
        $this->convertNow($bad);
        $this->open($bad)->assertStatus(422)->assertJsonPath('reason', 'UNSAFE_CONTENT');

        $fine = $this->rawAttachment($ext('hyperlink', 'https://example.test/page'));
        $this->open($fine)->assertStatus(202);
        $this->convertNow($fine);
        $this->open($fine)->assertOk();
    }

    public function test_a_document_over_the_size_limit_is_refused_before_anything_is_converted(): void
    {
        Queue::fake();
        config(['submission_previews.limits.max_source_bytes' => 100]);
        $f = $this->rawAttachment($this->ooxmlBytes());
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'TOO_LARGE')->assertJsonPath('retryable', false);
        $this->assertSame(0, $this->engine->calls);
    }

    public function test_a_conversion_that_took_too_long_may_be_tried_again_after_a_pause_but_only_a_few_times(): void
    {
        Queue::fake();
        $this->engine->throws = new OfficeConversionException('TIMEOUT');
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        // a timeout can be the server's load, not the document: retryable, but not at once
        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'TIMEOUT')->assertJsonPath('retryable', true);
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 1);

        foreach ([2, 3] as $attempt) {
            $this->travel(10)->minutes();
            $this->open($f)->assertStatus(202);
            Queue::assertPushed(ConvertSubmissionDocumentJob::class, $attempt);
            $this->convertNow($f);
        }

        // three attempts used: from now on the page is told NOT to offer a retry that cannot start
        $this->travel(10)->minutes();
        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'TIMEOUT')->assertJsonPath('retryable', false);
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 3);
        $this->assertSame([], $this->workDirs());
    }

    public function test_a_crashed_engine_may_be_tried_again_after_a_pause_and_then_works(): void
    {
        Queue::fake();
        $this->engine->throws = new \RuntimeException('engine crashed');
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'CONVERSION_FAILED')->assertJsonPath('retryable', true);
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 1);          // not retried at once

        $this->engine->throws = null;
        $this->travel(10)->minutes();
        $this->open($f)->assertStatus(202);                                  // the pause is over: queued again
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 2);
        $this->convertNow($f);
        $this->open($f)->assertOk();
    }

    public function test_the_engine_output_must_really_be_a_pdf(): void
    {
        Queue::fake();
        $this->engine->output = 'not a pdf at all '.str_repeat('x', 200);
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'CONVERSION_FAILED');
        $this->assertNull(SubmissionDocumentPreview::firstOrFail()->pdf_path);
    }

    // ── recovery ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_conversion_the_worker_never_picked_up_is_queued_again_after_a_while(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->travel(11)->minutes();

        $this->open($f)->assertStatus(202);
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 2);
    }

    public function test_a_conversion_whose_worker_died_is_started_again_but_only_a_few_times(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $row = SubmissionDocumentPreview::firstOrFail();
        $row->update(['status' => 'processing', 'started_at' => now()->subMinutes(10), 'attempts' => 1]);

        $this->open($f)->assertStatus(202);
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 2);

        $row->refresh()->update(['status' => 'processing', 'started_at' => now()->subMinutes(10), 'attempts' => 3]);
        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'CONVERSION_FAILED');
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 2);
    }

    public function test_a_pdf_that_vanished_from_storage_is_rebuilt(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);
        Storage::disk('private')->delete(SubmissionDocumentPreview::firstOrFail()->pdf_path);

        $this->open($f)->assertStatus(202);
        $this->convertNow($f);
        $this->open($f)->assertOk();
    }

    public function test_the_job_marks_the_preview_failed_when_the_queue_gives_up_on_it(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $row = SubmissionDocumentPreview::firstOrFail();
        $row->update(['status' => 'processing']);

        (new ConvertSubmissionDocumentJob($row->id, 'private', $f->stored_path))->failed(new \RuntimeException('killed by a deploy'));

        // the cause is unknown, so it is the retryable «conversion failed», never a verdict about the document
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertSame('CONVERSION_FAILED', $row->fresh()->failure_code);
        $this->open($f)->assertStatus(422)->assertJsonPath('retryable', true);
    }

    public function test_a_late_failure_report_never_touches_a_preview_that_is_not_being_processed(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);
        $row = SubmissionDocumentPreview::firstOrFail();
        $this->assertSame('ready', $row->status);

        // a stale worker reports a failure after another run finished the job
        (new ConvertSubmissionDocumentJob($row->id, 'private', $f->stored_path))->failed(new \RuntimeException('late'));

        $this->assertSame('ready', $row->fresh()->status);
        $this->open($f)->assertOk();
    }

    public function test_a_pdf_that_could_not_be_stored_is_never_reported_ready_and_does_not_loop(): void
    {
        Queue::fake();
        // a disk that refuses writes without throwing (like the private disk's `throw => false`)
        config([
            'filesystems.disks.preview_ro' => ['driver' => 'local', 'root' => storage_path('framework/testing/preview_ro'), 'read-only' => true, 'throw' => false],
            'submission_previews.disk' => 'preview_ro',
        ]);
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        $row = SubmissionDocumentPreview::firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertSame('CONVERSION_FAILED', $row->failure_code);
        $this->assertNull($row->pdf_path);
        $this->open($f)->assertStatus(422);
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 1);   // not a new conversion on every poll
    }

    public function test_a_queue_that_refuses_the_job_fails_the_preview_at_once_instead_of_leaving_it_pending(): void
    {
        $f = $this->submitDocx();
        config(['queue.default' => 'no_such_connection']);

        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'CONVERSION_FAILED')->assertJsonPath('retryable', true);
        $this->assertSame('failed', SubmissionDocumentPreview::firstOrFail()->status);
    }

    public function test_a_vanished_pdf_is_rebuilt_only_a_few_times(): void
    {
        Queue::fake();
        $f = $this->submitDocx();
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);
        SubmissionDocumentPreview::firstOrFail()->update(['attempts' => 3]);
        Storage::disk('private')->delete(SubmissionDocumentPreview::firstOrFail()->pdf_path);

        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'CONVERSION_FAILED')->assertJsonPath('retryable', false);
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 1);
    }

    // ── what the converter would read, and where it may run ──────────────────────────────────────────────────

    public function test_in_production_nothing_is_converted_without_isolation(): void
    {
        $f = $this->submitDocx();
        $this->app['env'] = 'production';

        // no wrapper, no confirmation: the document stays «download only» and the preview answers 503
        $payload = fn () => collect($this->actingAs($this->teacher, 'sanctum')->getJson("/api/instructor/submissions/{$f->submission_id}")->json('data.attachments'))->firstWhere('id', $f->id);
        $this->assertNull($payload()['preview_kind']);
        $this->open($f)->assertStatus(503)->assertJsonPath('reason', 'UNAVAILABLE');
        $this->assertSame(0, $this->engine->calls);

        config(['submission_previews.wrapper' => 'bwrap --unshare-all {workdir}']);
        $this->assertSame('document', $payload()['preview_kind']);

        config(['submission_previews.wrapper' => '', 'submission_previews.isolation_confirmed' => true]);
        $this->assertSame('document', $payload()['preview_kind']);
    }

    /** @return array<string, array{0:string, 1:array<string,string>}> */
    public static function hostileParts(): array
    {
        $field = fn (string $instr) => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:instrText xml:space="preserve"> '.$instr.' </w:instrText></w:r></w:p></w:body></w:document>';

        return [
            'DOCTYPE in the main text'    => ['UNSAFE_CONTENT', ['word/document.xml' => '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>']],
            'ENTITY in styles'            => ['UNSAFE_CONTENT', ['word/styles.xml' => '<!ENTITY a "b"><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>']],
            'INCLUDEPICTURE from the net' => ['UNSAFE_CONTENT', ['word/document.xml' => $field('INCLUDEPICTURE "http://203.0.113.5/x.png" \\d')]],
            'INCLUDETEXT'                 => ['UNSAFE_CONTENT', ['word/header1.xml' => $field('INCLUDETEXT "\\\\server\\share\\a.docx"')]],
            'a LINK field'                => ['UNSAFE_CONTENT', ['word/document.xml' => $field('LINK Excel.Sheet.12 "C:\\a.xlsx" "Sheet1!R1C1"')]],
            'DDEAUTO'                     => ['UNSAFE_CONTENT', ['word/document.xml' => $field('DDEAUTO c:\\\\windows\\\\system32\\\\cmd.exe "/k calc"')]],
            'a simple field with LINK'    => ['UNSAFE_CONTENT', ['word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:fldSimple w:instr=" INCLUDEPICTURE &quot;http://x/y.png&quot; "/></w:body></w:document>']],
            'an altChunk'                 => ['UNSAFE_CONTENT', ['word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:altChunk r:id="rId9" xmlns:r="x"/></w:body></w:document>']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileParts')]
    public function test_a_document_whose_inner_parts_read_from_elsewhere_never_reaches_the_converter(string $expected, array $parts): void
    {
        Queue::fake();
        $f = $this->rawAttachment($this->ooxmlBytes('word', true, $parts));
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        $this->open($f)->assertStatus(422)->assertJsonPath('reason', $expected)->assertJsonPath('retryable', false);
        $this->assertSame(0, $this->engine->calls);
        $this->assertSame([], $this->workDirs());
    }

    public function test_ordinary_field_instructions_are_fine(): void
    {
        Queue::fake();
        $field = fn (string $instr) => '<w:p><w:r><w:instrText xml:space="preserve"> '.$instr.' </w:instrText></w:r></w:p>';
        $f = $this->rawAttachment($this->ooxmlBytes('word', true, ['word/footer1.xml' => '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.$field('PAGE \\* MERGEFORMAT').$field('NUMPAGES').$field('HYPERLINK "https://example.test"').'</w:ftr>']));
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        $this->open($f)->assertOk();
    }

    public function test_a_document_that_unpacks_to_far_more_than_it_weighs_is_refused_for_preview(): void
    {
        Queue::fake();
        config(['submission_previews.limits.max_unpacked_bytes' => 40]);
        $f = $this->rawAttachment($this->ooxmlBytes('word', true, ['word/big.xml' => '<a>'.str_repeat('x', 200).'</a>']));
        $this->open($f)->assertStatus(202);
        $this->convertNow($f);

        $this->open($f)->assertStatus(422)->assertJsonPath('reason', 'TOO_LARGE');
        $this->assertSame(0, $this->engine->calls);
    }

    // ── a submission from before multi-file uploads ──────────────────────────────────────────────────────────

    public function test_an_old_single_file_docx_is_previewed_on_demand_through_the_instructor_file_endpoint(): void
    {
        Queue::fake();
        $path = 'assignment-submissions/old/'.Str::uuid().'.docx';
        Storage::disk('private')->put($path, $this->ooxmlBytes('word', true, ['word/legacy.xml' => 'legacy']));
        $submission = AssignmentSubmission::create(['assignment_id' => $this->assignment->id, 'user_id' => $this->student->id, 'file_path' => $path, 'status' => 'submitted', 'submitted_at' => now()]);

        $attachment = $this->actingAs($this->teacher, 'sanctum')->getJson("/api/instructor/submissions/{$submission->id}")->assertOk()->json('data.attachments.0');
        $this->assertSame('legacy', $attachment['id']);
        $this->assertSame('document', $attachment['preview_kind']);
        $this->assertStringContainsString('preview=1', $attachment['preview_url']);

        $legacy = fn (?User $as = null) => $this->actingAs($as ?? $this->teacher, 'sanctum')->get("/api/instructor/submissions/{$submission->id}/file?preview=1");
        $legacy()->assertStatus(202);
        $legacy()->assertStatus(202);
        Queue::assertPushed(ConvertSubmissionDocumentJob::class, 1);

        $row = SubmissionDocumentPreview::firstOrFail();
        app(DocumentPreviewService::class)->convert($row->id, 'private', $path);
        $r = $legacy()->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));

        $legacy($this->makeInstructor())->assertForbidden();
        // without ?preview=1 the old behaviour is unchanged: a Word file is an octet-stream download
        $this->actingAs($this->teacher, 'sanctum')->get("/api/instructor/submissions/{$submission->id}/file")->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    }

    // ── housekeeping ───────────────────────────────────────────────────────────────────────────────────────

    public function test_previews_nobody_opened_for_a_month_are_deleted_and_recent_ones_stay(): void
    {
        Queue::fake();
        $old = $this->submitDocx(unique: 'old');
        $new = $this->submitDocx($this->enrolledStudent($this->course), 'new');
        foreach ([$old, $new] as $f) {
            $this->open($f)->assertStatus(202);
            $this->convertNow($f);
            $this->open($f)->assertOk();
        }
        $oldRow = SubmissionDocumentPreview::where('sha256', $old->sha256)->firstOrFail();
        $oldRow->update(['last_served_at' => now()->subDays(40)]);

        $this->artisan('submissions:prune-previews')->assertSuccessful();

        $this->assertNull(SubmissionDocumentPreview::where('sha256', $old->sha256)->first());
        Storage::disk('private')->assertMissing($oldRow->pdf_path);
        $this->assertNotNull(SubmissionDocumentPreview::where('sha256', $new->sha256)->first());

        // opening the pruned one again simply rebuilds it
        $this->open($old)->assertStatus(202);
    }

    public function test_the_converter_check_command_reports_success_and_failure(): void
    {
        $this->artisan('submissions:check-preview-converter')->assertSuccessful();

        $this->engine->available = false;
        $this->artisan('submissions:check-preview-converter')->assertFailed();
    }
}

/** A stand-in for LibreOffice: counts calls, can be made to fail, and writes a PDF that depends on the document. */
final class FakeOfficeConverter implements OfficeToPdfConverter
{
    public bool $available = true;

    public int $calls = 0;

    public ?\Throwable $throws = null;

    public ?string $output = null;

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function convert(string $inputPath, string $workDir): string
    {
        $this->calls++;
        if ($this->throws) {
            throw $this->throws;
        }

        $pdf = $workDir.DIRECTORY_SEPARATOR.'out.pdf';
        file_put_contents($pdf, $this->output ?? ("%PDF-1.4\n% fake pdf of ".hash_file('sha256', $inputPath)."\n".str_repeat('0', 120)."\n%%EOF\n"));

        return $pdf;
    }
}
