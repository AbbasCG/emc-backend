<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\ProgramEvaluationTemplate;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Services\ProgramLifecycle;
use App\Services\ProgramOccurrenceService;
use App\Services\ProgramScheduleValidator;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The schedule truth of the program journey (program_occurrences): how a workshop and the meetings of a course get theirs from every
 * write path, that a legacy invalid schedule is never rewritten by an unrelated save, and the hooks that tell the lifecycle.
 */
class ProgramOccurrenceTest extends TestCase
{
    use RefreshDatabase;

    private const GAP_MSG = 'هذا الوقت غير موجود بتوقيت هولندا يوم التحوّل إلى التوقيت الصيفي، اختر وقتًا آخر';

    private const REPEAT_MSG = 'هذا الوقت يتكرر مرتين بتوقيت هولندا يوم التحوّل إلى التوقيت الشتوي، اختر وقتًا آخر';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true, 'email_verified_at' => now()->subDay()]));
    }

    private function workshopPayload(array $over = []): array
    {
        return array_merge([
            'title' => 'ورشة الجدولة', 'status' => 'draft', 'program_type' => 'workshop', 'session_format' => 'ورشة / لقاء واحد',
            'start_date' => '2026-07-24', 'start_time' => '20:00', 'end_time' => '22:00',
        ], $over);
    }

    private function course(array $over = []): Course
    {
        return Course::factory()->create(array_merge(['status' => 'draft', 'program_type' => 'course'], $over));
    }

    // ── schema + seed ────────────────────────────────────────────────────────

    public function test_evaluation_template_version_one_exists_for_both_kinds_with_the_review_form_questions(): void
    {
        foreach (['workshop', 'course'] as $kind) {
            $tpl = ProgramEvaluationTemplate::current($kind);
            $this->assertNotNull($tpl, "template for {$kind}");
            $this->assertSame(1, $tpl->version);
            $this->assertSame(
                ['overall_rating', 'course_content_rating', 'instructor_rating', 'organization_rating', 'difficulty_level', 'what_did_you_like', 'what_can_be_improved', 'would_recommend', 'additional_notes'],
                array_column($tpl->questions, 'key'),
            );
            $byKey = array_column($tpl->questions, null, 'key');
            $this->assertSame(['سهل', 'متوسط', 'صعب'], $byKey['difficulty_level']['options']);
            $this->assertFalse($byKey['additional_notes']['required']);
            $this->assertTrue($byKey['what_did_you_like']['required']);
        }
        $this->assertStringContainsString('الورشة', ProgramEvaluationTemplate::current('workshop')->questions[0]['label_ar']);
        $this->assertStringContainsString('الدورة', ProgramEvaluationTemplate::current('course')->questions[0]['label_ar']);
    }

    // ── workshop: one occurrence from the course record ──────────────────────

    public function test_creating_a_workshop_creates_its_single_occurrence_with_the_amsterdam_wall_clock_converted_to_utc(): void
    {
        $this->postJson('/api/admin/courses', $this->workshopPayload())->assertSuccessful();

        $course = Course::query()->where('title', 'ورشة الجدولة')->firstOrFail();
        $this->assertSame(1, ProgramOccurrence::query()->where('course_id', $course->id)->count());
        $occ = ProgramOccurrence::query()->where('course_id', $course->id)->firstOrFail();

        $this->assertSame('2026-07-24 18:00:00', $occ->starts_at->format('Y-m-d H:i:s'));   // 20:00 CEST = 18:00 UTC
        $this->assertSame('2026-07-24 20:00:00', $occ->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('Europe/Amsterdam', $occ->schedule_timezone);
        $this->assertSame('scheduled', $occ->status);
        $this->assertSame(1, $occ->sequence);
        $this->assertSame(0, $occ->revision);
        $this->assertSame(10, strlen($occ->code));
        $api = $occ->toApi();
        $this->assertSame('2026-07-24T20:00:00+02:00', $api['starts_at_nl']);
        $this->assertSame('2026-07-24T18:00:00Z', $api['starts_at_utc']);
        $this->assertArrayNotHasKey('meeting_link', $api);
    }

    public function test_the_same_wall_clock_in_winter_uses_a_different_utc_offset(): void
    {
        $this->postJson('/api/admin/courses', $this->workshopPayload(['title' => 'ورشة شتوية', 'start_date' => '2026-12-17']))->assertSuccessful();

        $occ = ProgramOccurrence::query()->firstOrFail();
        $this->assertSame('2026-12-17 19:00:00', $occ->starts_at->format('Y-m-d H:i:s'));   // 20:00 CET = 19:00 UTC
    }

    public function test_moving_the_workshop_bumps_the_revision_and_keeps_the_code_but_an_unrelated_save_changes_nothing(): void
    {
        $this->postJson('/api/admin/courses', $this->workshopPayload())->assertSuccessful();
        $course = Course::query()->firstOrFail();
        $code = ProgramOccurrence::query()->firstOrFail()->code;

        $this->putJson("/api/admin/courses/{$course->id}", ['title' => 'عنوان جديد'])->assertSuccessful();
        $occ = ProgramOccurrence::query()->firstOrFail();
        $this->assertSame(0, $occ->revision, 'a title is not a schedule change');

        $this->putJson("/api/admin/courses/{$course->id}", ['start_time' => '19:00', 'end_time' => '21:00'])->assertSuccessful();
        $occ = ProgramOccurrence::query()->firstOrFail();
        $this->assertSame('2026-07-24 17:00:00', $occ->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, $occ->revision);
        $this->assertSame($code, $occ->code, 'the public code never changes');
        $this->assertSame(1, ProgramOccurrence::query()->count());

        $this->putJson("/api/admin/courses/{$course->id}", ['start_time' => '19:00', 'end_time' => '21:00'])->assertSuccessful();
        $this->assertSame(1, ProgramOccurrence::query()->firstOrFail()->revision, 'the same times again are not a change');
    }

    public function test_a_workshop_time_that_does_not_exist_or_happens_twice_in_amsterdam_is_a_422_on_that_field(): void
    {
        $this->postJson('/api/admin/courses', $this->workshopPayload(['start_date' => '2026-03-29', 'start_time' => '02:30', 'end_time' => '04:00']))
            ->assertStatus(422)->assertJsonValidationErrors(['start_time'])->assertJsonPath('errors.start_time.0', self::GAP_MSG);

        $this->postJson('/api/admin/courses', $this->workshopPayload(['start_date' => '2026-10-25', 'start_time' => '01:00', 'end_time' => '02:30']))
            ->assertStatus(422)->assertJsonValidationErrors(['end_time'])->assertJsonPath('errors.end_time.0', self::REPEAT_MSG);

        $this->assertSame(0, Course::query()->count());
        $this->assertSame(0, ProgramOccurrence::query()->count());

        // moving an existing workshop onto the gap day is refused too (the date is a schedule field)
        $this->postJson('/api/admin/courses', $this->workshopPayload(['start_time' => '02:30', 'end_time' => '04:00']))->assertSuccessful();
        $course = Course::query()->firstOrFail();
        $this->putJson("/api/admin/courses/{$course->id}", ['start_date' => '2026-03-29'])
            ->assertStatus(422)->assertJsonValidationErrors(['start_time']);
        $this->assertSame('2026-07-24', $course->fresh()->start_date->format('Y-m-d'));
    }

    public function test_a_legacy_invalid_schedule_is_never_rewritten_or_refused_by_an_unrelated_save(): void
    {
        // saved before the rules existed: two days, and an end that is before the start
        $course = $this->course([
            'program_type' => 'one_session', 'session_format' => 'workshop_single_session', 'title' => 'ورشة قديمة',
            'start_date' => '2026-07-24', 'end_date' => '2026-07-26', 'start_time' => '22:00', 'end_time' => '09:00',
        ]);

        $this->putJson("/api/admin/courses/{$course->id}", ['title' => 'ورشة قديمة معدّلة', 'notes' => 'ملاحظة'])->assertSuccessful();
        // even when the form re-sends the classification, no schedule field is in the request
        $this->putJson("/api/admin/courses/{$course->id}", ['program_type' => 'workshop', 'session_format' => 'ورشة / لقاء واحد', 'notes' => 'ثانية'])->assertSuccessful();

        $fresh = $course->fresh();
        $this->assertSame('2026-07-24', $fresh->start_date->format('Y-m-d'));
        $this->assertSame('2026-07-26', $fresh->end_date->format('Y-m-d'));
        $this->assertSame('22:00', substr((string) $fresh->start_time, 0, 5));
        $this->assertSame('09:00', substr((string) $fresh->end_time, 0, 5));
        $this->assertSame(0, ProgramOccurrence::query()->count(), 'an invalid schedule never becomes an occurrence');

        // the validator says why, in Arabic
        $this->assertSame('جدول هذه الورشة غير صالح: الورشة تمتد على أكثر من يوم؛ يجب أن تبدأ وتنتهي في اليوم نفسه', app(ProgramScheduleValidator::class)->reasonFor($fresh));
        $this->assertSame(
            'جدول هذه الورشة غير صالح: وقت الانتهاء يسبق وقت البداية',
            ProgramScheduleValidator::oneSessionProblem('2026-07-24', '22:00', '2026-07-24', '09:00', false),
        );
        $empty = $this->course(['program_type' => 'one_session', 'session_format' => 'workshop_single_session']);
        $this->assertNull(app(ProgramScheduleValidator::class)->reasonFor($empty), 'an empty schedule is not a contradiction');
        $this->assertNotNull(app(ProgramScheduleValidator::class)->reasonFor($empty, true), 'but it cannot be confirmed');

        // and the action that needs a valid schedule refuses it with the reason
        $this->putJson("/api/admin/courses/{$course->id}", ['status' => 'published'])
            ->assertStatus(422)->assertJsonPath('code', 'SCHEDULE_INVALID');
        $this->assertStringContainsString('جدول هذه الورشة غير صالح', (string) $this->putJson("/api/admin/courses/{$course->id}", ['status' => 'published'])->json('errors.schedule.0'));
        $this->assertSame('draft', $fresh->fresh()->status);
    }

    // ── course meetings: one occurrence per curriculum session ───────────────

    public function test_admin_lms_sessions_are_wall_clock_and_stay_exactly_as_stored(): void
    {
        $course = $this->course();

        $id = $this->postJson('/api/admin/lms/sessions', [
            'course_id' => $course->id, 'title' => 'اللقاء الأول', 'session_date' => '2026-07-24', 'start_time' => '20:00', 'end_time' => '21:30',
        ])->assertCreated()->json('data.id');

        // the stored value is still the naive wall clock (AdminLmsSessionWallClockTest pins this) ...
        $this->assertSame('2026-07-24 20:00:00', CourseSession::query()->findOrFail($id)->start_at->format('Y-m-d H:i:s'));
        // ... and the occurrence is the real instant
        $occ = ProgramOccurrence::query()->where('course_session_id', $id)->firstOrFail();
        $this->assertSame('2026-07-24 18:00:00', $occ->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-24 19:30:00', $occ->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('اللقاء الأول', $occ->title);
        $this->assertSame(1, $occ->sequence);

        // a second meeting gets the next sequence and its own code
        $id2 = $this->postJson('/api/admin/lms/sessions', [
            'course_id' => $course->id, 'title' => 'اللقاء الثاني', 'session_date' => '2026-12-17', 'start_time' => '20:00', 'end_time' => '21:00',
        ])->assertCreated()->json('data.id');
        $occ2 = ProgramOccurrence::query()->where('course_session_id', $id2)->firstOrFail();
        $this->assertSame(2, $occ2->sequence);
        $this->assertNotSame($occ->code, $occ2->code);
        $this->assertSame('2026-12-17 19:00:00', $occ2->starts_at->format('Y-m-d H:i:s'));

        // a title alone keeps the instants and the revision; a new time moves them and bumps the revision
        $this->putJson("/api/admin/lms/sessions/{$id}", ['title' => 'اللقاء الأول (معدّل)'])->assertOk();
        $occ = $occ->fresh();
        $this->assertSame('اللقاء الأول (معدّل)', $occ->title);
        $this->assertSame(0, $occ->revision);
        $this->putJson("/api/admin/lms/sessions/{$id}", ['session_date' => '2026-07-24', 'start_time' => '21:00', 'end_time' => '22:00'])->assertOk();
        $occ = $occ->fresh();
        $this->assertSame('2026-07-24 19:00:00', $occ->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, $occ->revision);

        // deleting the session cancels its meeting (the row stays) and bumps the SEQUENCE a calendar will see
        $this->deleteJson("/api/admin/lms/sessions/{$id}")->assertOk();
        $occ = $occ->fresh();
        $this->assertSame('cancelled', $occ->status);
        $this->assertSame(2, $occ->revision);
    }

    public function test_admin_lms_session_on_a_dst_gap_or_repeated_hour_is_a_422_on_the_time_field(): void
    {
        $course = $this->course();

        $this->postJson('/api/admin/lms/sessions', ['course_id' => $course->id, 'title' => 'x', 'session_date' => '2026-03-29', 'start_time' => '02:30', 'end_time' => '03:30'])
            ->assertStatus(422)->assertJsonPath('errors.start_time.0', self::GAP_MSG);
        $this->postJson('/api/admin/lms/sessions', ['course_id' => $course->id, 'title' => 'x', 'session_date' => '2026-10-25', 'start_time' => '01:00', 'end_time' => '02:30'])
            ->assertStatus(422)->assertJsonPath('errors.end_time.0', self::REPEAT_MSG);
        $this->assertSame(0, CourseSession::query()->count());
    }

    public function test_content_screen_sessions_are_already_utc_and_pass_through_to_the_occurrence(): void
    {
        $course = $this->course();

        $id = $this->postJson("/api/admin/courses/{$course->id}/sessions", [
            'title' => 'لقاء المحتوى', 'start_at' => '2026-07-24T20:00', 'end_at' => '2026-07-24T21:00',
        ])->assertCreated()->json('data.id');

        // the screen converts Amsterdam -> UTC when it stores (unchanged behaviour) ...
        $this->assertSame('2026-07-24 18:00:00', CourseSession::query()->findOrFail($id)->start_at->format('Y-m-d H:i:s'));
        // ... so the occurrence takes the stored instant as it is
        $occ = ProgramOccurrence::query()->where('course_session_id', $id)->firstOrFail();
        $this->assertSame('2026-07-24 18:00:00', $occ->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-24 19:00:00', $occ->ends_at->format('Y-m-d H:i:s'));

        $this->putJson("/api/admin/courses/{$course->id}/sessions/{$id}", ['start_at' => '2026-07-25T20:00', 'end_at' => '2026-07-25T21:00'])->assertOk();
        $occ = $occ->fresh();
        $this->assertSame('2026-07-25 18:00:00', $occ->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, $occ->revision);

        $this->putJson("/api/admin/courses/{$course->id}/sessions/{$id}", ['title' => 'عنوان آخر'])->assertOk();
        $this->assertSame(1, $occ->fresh()->revision);
        $this->assertSame('2026-07-25 18:00:00', $occ->fresh()->starts_at->format('Y-m-d H:i:s'), 'a title save never re-reads the instants');

        $this->postJson("/api/admin/courses/{$course->id}/sessions", ['title' => 'فجوة', 'start_at' => '2026-03-29T02:30', 'end_at' => '2026-03-29T03:30'])
            ->assertStatus(422)->assertJsonPath('errors.start_at.0', self::GAP_MSG);

        $this->deleteJson("/api/admin/courses/{$course->id}/sessions/{$id}")->assertOk();
        $this->assertSame('cancelled', $occ->fresh()->status);
    }

    public function test_instructor_screen_sessions_are_already_utc_and_pass_through_to_the_occurrence(): void
    {
        $teacher = User::factory()->create(['role' => 'instructor', 'is_active' => true, 'email_verified_at' => now()->subDay()]);
        $profile = Instructor::create(['user_id' => $teacher->id, 'name' => $teacher->name, 'title' => 'Instructor']);
        $course  = $this->course(['instructor_id' => $profile->id]);
        Sanctum::actingAs($teacher);

        $id = $this->postJson("/api/instructor/courses/{$course->id}/sessions", [
            'title' => 'لقاء المدرب', 'start_at' => '2026-12-17T20:00', 'end_at' => '2026-12-17T21:00',
        ])->assertCreated()->json('data.id');

        $occ = ProgramOccurrence::query()->where('course_session_id', $id)->firstOrFail();
        $this->assertSame('2026-12-17 19:00:00', $occ->starts_at->format('Y-m-d H:i:s'));

        $this->postJson("/api/instructor/courses/{$course->id}/sessions", ['title' => 'تكرار', 'start_at' => '2026-10-25T02:30', 'end_at' => '2026-10-25T03:30'])
            ->assertStatus(422)->assertJsonPath('errors.start_at.0', self::REPEAT_MSG);

        $this->deleteJson("/api/instructor/sessions/{$id}")->assertOk();
        $this->assertSame('cancelled', $occ->fresh()->status);
    }

    public function test_one_session_programs_ignore_curriculum_session_rows(): void
    {
        $workshop = $this->course(['program_type' => 'one_session', 'session_format' => 'workshop_single_session']);
        $session = CourseSession::query()->create(['course_id' => $workshop->id, 'title' => 'x', 'start_at' => '2026-07-24 20:00:00', 'end_at' => '2026-07-24 21:00:00', 'status' => 'scheduled']);

        $this->assertNull(app(ProgramOccurrenceService::class)->syncFromCourseSession($session, true));
        $this->assertSame(0, ProgramOccurrence::query()->count());
    }

    public function test_deleting_a_course_cancels_all_its_meetings(): void
    {
        $this->postJson('/api/admin/courses', $this->workshopPayload())->assertSuccessful();
        $course = Course::query()->firstOrFail();

        $course->delete();

        $occ = ProgramOccurrence::query()->firstOrFail();
        $this->assertSame('cancelled', $occ->status);
        $this->assertSame(1, $occ->revision);
    }

    public function test_schedule_hash_follows_the_live_meetings_only(): void
    {
        $service = app(ProgramOccurrenceService::class);
        $course  = $this->course();
        $this->assertSame($service->scheduleHash($course), $service->scheduleHash($course), 'stable');

        $a = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'a', 'start_at' => '2026-07-24 18:00:00', 'end_at' => '2026-07-24 19:00:00', 'status' => 'scheduled']);
        $service->syncFromCourseSession($a, false);
        $one = $service->scheduleHash($course);
        $b = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'b', 'start_at' => '2026-07-25 18:00:00', 'end_at' => '2026-07-25 19:00:00', 'status' => 'scheduled']);
        $service->syncFromCourseSession($b, false);
        $two = $service->scheduleHash($course);
        $this->assertNotSame($one, $two);

        $b->update(['status' => 'cancelled']);
        $service->syncFromCourseSession($b->fresh(), false);
        $this->assertSame($one, $service->scheduleHash($course), 'a cancelled meeting leaves the schedule');
        $this->assertCount(2, $service->list($course));
        $this->assertCount(1, $service->list($course, false));
    }

    // ── backfill command ─────────────────────────────────────────────────────

    public function test_backfill_dry_run_writes_nothing_and_the_real_run_is_idempotent(): void
    {
        $workshop = $this->course(['program_type' => 'one_session', 'session_format' => 'workshop_single_session', 'start_date' => '2026-07-24', 'end_date' => '2026-07-24', 'start_time' => '20:00', 'end_time' => '22:00']);
        ProgramOccurrence::query()->delete();   // the model hook already made it; start from «before the table existed»
        $multi = $this->course();
        CourseSession::query()->create(['course_id' => $multi->id, 'title' => 'ل1', 'start_at' => '2026-07-24 20:00:00', 'end_at' => '2026-07-24 21:00:00', 'status' => 'scheduled']);
        CourseSession::query()->create(['course_id' => $multi->id, 'title' => 'ل2', 'start_at' => '2026-07-25 21:00:00', 'end_at' => '2026-07-25 20:00:00', 'status' => 'scheduled']);   // invalid: end before start

        $this->artisan('programs:backfill-occurrences', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ProgramOccurrence::query()->count());

        $this->artisan('programs:backfill-occurrences')->assertSuccessful();
        $this->assertSame(2, ProgramOccurrence::query()->count(), 'the workshop and the one valid session; the invalid one is skipped, not rewritten');
        $this->assertSame('2026-07-24 18:00:00', ProgramOccurrence::query()->where('course_id', $workshop->id)->firstOrFail()->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-24 18:00:00', ProgramOccurrence::query()->where('course_id', $multi->id)->firstOrFail()->starts_at->format('Y-m-d H:i:s'), 'wall convention: 20:00 Amsterdam');
        $codes = ProgramOccurrence::query()->orderBy('id')->pluck('code')->all();

        $this->artisan('programs:backfill-occurrences')->assertSuccessful();
        $this->assertSame($codes, ProgramOccurrence::query()->orderBy('id')->pluck('code')->all());
        $this->assertSame(0, (int) ProgramOccurrence::query()->max('revision'));
        $this->assertSame('2026-07-25 21:00:00', CourseSession::query()->where('title', 'ل2')->firstOrFail()->start_at->format('Y-m-d H:i:s'), 'the invalid session row is untouched');
    }

    public function test_backfill_utc_convention_passes_course_sessions_through(): void
    {
        $multi = $this->course();
        CourseSession::query()->create(['course_id' => $multi->id, 'title' => 'ل1', 'start_at' => '2026-07-24 18:00:00', 'end_at' => '2026-07-24 19:00:00', 'status' => 'scheduled']);

        $this->artisan('programs:backfill-occurrences', ['--convention' => 'utc'])->assertSuccessful();
        $this->assertSame('2026-07-24 18:00:00', ProgramOccurrence::query()->firstOrFail()->starts_at->format('Y-m-d H:i:s'));

        $this->artisan('programs:backfill-occurrences', ['--convention' => 'nonsense'])->assertFailed();
    }

    // ── lifecycle hooks ──────────────────────────────────────────────────────

    private function spyLifecycle(): object
    {
        $spy = new class extends ProgramLifecycle {
            public array $courseCalls = [];

            public array $registrationCalls = [];

            public function courseChanged(Course $course, string $cause): void
            {
                $this->courseCalls[] = [$course->id, $cause];
            }

            public function registrationActivated(Registration $registration): void
            {
                $this->registrationCalls[] = $registration->id;
            }
        };
        $this->app->instance(ProgramLifecycle::class, $spy);

        return $spy;
    }

    public function test_the_course_hook_fires_only_for_journey_fields_with_the_right_cause(): void
    {
        $course = $this->course(['title' => 'برنامج الأحداث']);
        $spy = $this->spyLifecycle();

        $course->update(['title' => 'اسم آخر', 'description' => 'وصف جديد']);
        $this->assertSame([], $spy->courseCalls, 'an unrelated save does nothing');

        $course->update(['status' => 'published']);
        $this->assertSame([[$course->id, 'publish']], $spy->courseCalls);

        $spy->courseCalls = [];
        $instructor = Instructor::create(['user_id' => User::factory()->create(['role' => 'instructor'])->id, 'name' => 'م', 'title' => 'م']);
        $course->update(['instructor_id' => $instructor->id]);
        $this->assertSame([[$course->id, 'instructor_assigned']], $spy->courseCalls);

        $spy->courseCalls = [];
        $course->update(['finance_approval_status' => 'approved']);
        $this->assertSame([[$course->id, 'finance_approval']], $spy->courseCalls);

        $spy->courseCalls = [];
        $course->update(['start_date' => '2026-09-01']);
        $this->assertSame([[$course->id, 'schedule_changed']], $spy->courseCalls);

        // a new program: a draft has nothing to confirm, one created already published is told to the journey
        $spy->courseCalls = [];
        $this->course(['title' => 'مسودة جديدة']);
        $this->assertSame([], $spy->courseCalls);
        $published = $this->course(['title' => 'منشور فورًا', 'status' => 'published']);
        $this->assertSame([[$published->id, 'publish']], $spy->courseCalls);
    }

    public function test_a_failing_lifecycle_never_breaks_the_save_and_does_not_re_enter(): void
    {
        $boom = new class extends ProgramLifecycle {
            public int $calls = 0;

            public function courseChanged(Course $course, string $cause): void
            {
                $this->calls++;
                $course->update(['start_date' => '2027-01-01']);   // the lifecycle's own write must not start it again
                throw new \RuntimeException('boom');
            }
        };
        $this->app->instance(ProgramLifecycle::class, $boom);

        $course = $this->course();
        $course->update(['status' => 'published']);   // would throw if the failure leaked

        $this->assertSame('published', $course->fresh()->status);
        $this->assertSame('2027-01-01', $course->fresh()->start_date->format('Y-m-d'));
        $this->assertGreaterThanOrEqual(1, $boom->calls);
        $this->assertLessThanOrEqual(2, $boom->calls, 'the nested save is not a new lifecycle run');
    }

    public function test_the_registration_hook_fires_only_when_the_status_becomes_active(): void
    {
        $course = $this->course();
        $spy = $this->spyLifecycle();

        $reg = Registration::factory()->create(['course_id' => $course->id, 'status' => 'pending_payment']);
        $this->assertSame([], $spy->registrationCalls, 'a pending payment is not active');

        $reg->update(['notes' => 'ملاحظة']);
        $this->assertSame([], $spy->registrationCalls, 'an unrelated save does nothing');

        $reg->update(['status' => 'payment_confirmed']);
        $this->assertSame([$reg->id], $spy->registrationCalls);

        $reg->update(['notes' => 'ملاحظة أخرى']);
        $this->assertSame([$reg->id], $spy->registrationCalls, 'saving an already-active row again does not repeat');

        $reg2 = Registration::factory()->create(['course_id' => $course->id, 'status' => 'registered']);
        $this->assertSame([$reg->id, $reg2->id], $spy->registrationCalls, 'created already active');

        $reg2->update(['status' => 'cancelled']);
        $this->assertCount(2, $spy->registrationCalls);
    }
}
