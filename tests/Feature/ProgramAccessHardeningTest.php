<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceLock;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\Permission;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Models\UserPermissionAssignment;
use App\Models\Workshop;
use App\Services\AccountErasureService;
use App\Services\PersonalDataExportService;
use App\Services\ProgramEvaluationService;
use App\Services\ProgramMailBuilder;
use App\Services\ProgramOccurrenceService;
use App\Support\ProgramAccess;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The access / attendance / privacy hardening of the program journey: a workshop's roster never reaches its own instructor through a
 * legacy endpoint, a participant's own payloads never hand out a workshop's meeting link, one attendance truth, one identity rule,
 * and what erasure / export cover.
 */
class ProgramAccessHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/secret-room';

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
            'status' => 'published', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session', 'meeting_link' => self::LINK,
        ], $over)));
    }

    private function course(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge(['status' => 'published', 'program_type' => 'course', 'meeting_link' => self::LINK], $over)));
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

    private function enroll(User $user, Course $course, string $status = 'registered'): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => $status,
        ]));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(?Course $teaches = null): array
    {
        $user = $this->user('instructor');
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        if ($teaches) {
            Course::withoutEvents(fn () => $teaches->forceFill(['instructor_id' => $profile->id])->save());
        }

        return [$user, $profile];
    }

    private function url(string $surface, Course $course, ProgramOccurrence $occurrence, string $tail = 'attendance'): string
    {
        return "/api/{$surface}/programs/{$course->id}/occurrences/{$occurrence->id}/{$tail}";
    }

    // ── SEC-H1: a workshop's roster never reaches its own instructor ─────────

    public function test_a_workshops_own_instructor_gets_no_roster_from_the_legacy_instructor_endpoints(): void
    {
        $workshop = $this->workshop();
        $course = $this->course();
        [$teacher] = $this->instructor($workshop);
        Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $workshop->instructor_id])->save());   // the same instructor teaches both

        $participant = $this->user('student', ['name' => 'مشارك الورشة', 'email' => 'workshop-person@example.test']);
        $this->enroll($participant, $workshop);
        $student = $this->user('student', ['name' => 'طالب الدورة', 'email' => 'course-person@example.test']);
        $this->enroll($student, $course);

        Sanctum::actingAs($teacher);

        // the students list: only the course's roster
        $body = $this->getJson('/api/instructor/students')->assertOk()->getContent();
        $this->assertStringContainsString('course-person@example.test', $body);
        $this->assertStringNotContainsString('workshop-person@example.test', $body);
        $this->getJson('/api/instructor/students?course_id='.$workshop->id)->assertOk()->assertJsonPath('meta.total', 0);

        // the course-scoped roster and the class endpoints
        $this->getJson("/api/instructor/courses/{$workshop->id}/students")->assertForbidden()->assertJsonPath('code', ProgramAccess::WORKSHOP_ATTENDANCE_RESTRICTED);
        $this->getJson("/api/instructor/courses/{$course->id}/students")->assertOk();

        // the dashboard: no names / e-mails of the workshop's registrants, and no pending-attendance count for it
        $dash = $this->getJson('/api/instructor/dashboard')->assertOk();
        $this->assertStringNotContainsString('workshop-person@example.test', $dash->getContent());
        $this->assertStringNotContainsString('مشارك الورشة', $dash->getContent());

        // a programs manager keeps the roster
        Sanctum::actingAs($this->user('programs_manager'));
        $this->assertSame([$workshop->id], ProgramAccess::oneSessionCourseIds([$workshop->id, $course->id]));
    }

    // ── SEC-M1: one predicate, legacy workshops included ─────────────────────

    public function test_a_legacy_workshop_is_one_session_for_access_but_a_multi_meeting_course_typed_workshop_is_not(): void
    {
        $legacySingle = $this->course(['program_type' => 'workshop', 'session_format' => 'online']);
        $this->occurrence($legacySingle);
        $legacyMany = $this->course(['program_type' => 'workshop', 'session_format' => 'online']);
        $this->occurrence($legacyMany);
        $this->occurrence($legacyMany);
        $withRow = $this->course(['program_type' => 'course']);
        Workshop::withoutEvents(fn () => Workshop::query()->create(['course_id' => $withRow->id, 'slug' => 'legacy-workshop-row', 'title' => 'ورشة قديمة', 'instructor_id' => null, 'start_date' => now()->toDateString(), 'status' => 'published']));
        $plain = $this->course();

        $this->assertTrue(ProgramAccess::isOneSession($legacySingle));
        $this->assertFalse(ProgramAccess::isOneSession($legacyMany));
        $this->assertTrue(ProgramAccess::isOneSession($withRow));
        $this->assertFalse(ProgramAccess::isOneSession($plain));
        $this->assertEqualsCanonicalizing([$legacySingle->id, $withRow->id], ProgramAccess::oneSessionCourseIds([$legacySingle->id, $legacyMany->id, $withRow->id, $plain->id]));

        // and the instructor of the legacy single-meeting workshop is refused on the attendance route
        [$teacher] = $this->instructor($legacySingle);
        $occ = ProgramOccurrence::query()->where('course_id', $legacySingle->id)->first();
        Sanctum::actingAs($teacher);
        $this->getJson($this->url('instructor', $legacySingle, $occ))->assertForbidden()->assertJsonPath('code', ProgramAccess::WORKSHOP_ATTENDANCE_RESTRICTED);
    }

    public function test_the_instructor_payload_says_whether_attendance_is_restricted(): void
    {
        $workshop = $this->workshop();
        $this->occurrence($workshop);
        [$teacher] = $this->instructor($workshop);
        $course = $this->course();
        [$courseTeacher] = $this->instructor($course);

        Sanctum::actingAs($teacher);
        $this->getJson("/api/instructor/programs/{$workshop->id}/occurrences")->assertForbidden()->assertJsonPath('attendance_restricted', true);

        Sanctum::actingAs($courseTeacher);
        $this->getJson("/api/instructor/programs/{$course->id}/occurrences")->assertOk()->assertJsonPath('attendance_restricted', false);
    }

    // ── SEC-H2 / BUG-1: the raw link only where it is allowed ────────────────

    public function test_a_registration_that_does_not_grant_access_never_carries_the_meeting_link_and_no_programs_link_is_handed_out(): void
    {
        $course = $this->course();
        $workshop = $this->workshop();
        $student = $this->user();
        $this->enroll($student, $course, 'pending_payment');
        $this->enroll($student, $workshop, 'registered');
        $this->occurrence($workshop);   // each program has its meeting (a program with none has no EMC way in and keeps its link)
        $this->occurrence($course);
        Sanctum::actingAs($student);

        $rows = collect($this->getJson('/api/student/registrations')->assertOk()->json('data'))->keyBy('course_id');
        $this->assertNull($rows[$course->id]['course']['meeting_link'], 'pending_payment');
        $this->assertNull($rows[$workshop->id]['course']['meeting_link'], 'a one-session workshop: only the join POST hands the link out');
        $this->assertSame(rtrim(config('program_journey.frontend_url'), '/').'/programs/'.$workshop->slug, $rows[$workshop->id]['course']['join_url']);

        // a multi-meeting course is concealed the same way once enrollment is active: only the join page, never the raw link
        Registration::query()->where('course_id', $course->id)->update(['status' => 'registered']);
        $rows = collect($this->getJson('/api/student/registrations')->json('data'))->keyBy('course_id');
        $this->assertNull($rows[$course->id]['course']['meeting_link']);
        $this->assertSame(rtrim(config('program_journey.frontend_url'), '/').'/programs/'.$course->slug, $rows[$course->id]['course']['join_url']);
    }

    // ── attendance: one truth, one identity rule ─────────────────────────────

    public function test_a_guest_registrant_who_opened_an_account_can_be_recorded_and_duplicate_rows_write_once(): void
    {
        $course = $this->course();
        $occ = $this->occurrence($course);
        $account = $this->user('student', ['email' => 'later@example.test']);
        Registration::withoutEvents(fn () => Registration::query()->create(['course_id' => $course->id, 'full_name' => 'ضيف', 'email' => 'Later@Example.test', 'phone' => '1', 'status' => 'registered']));
        $unverified = $this->user('student', ['email' => 'unverified@example.test', 'email_verified_at' => null]);
        Registration::withoutEvents(fn () => Registration::query()->create(['course_id' => $course->id, 'full_name' => 'ضيف ٢', 'email' => 'unverified@example.test', 'phone' => '1', 'status' => 'registered']));
        [$teacher] = $this->instructor($course);

        Sanctum::actingAs($teacher);
        // an unverified account is not the registrant: the guest is not recorded as that account
        // (checked first: round 4 makes the complete save below the confirmation, after which the sheet is locked for the instructor)
        $this->putJson($this->url('instructor', $course, $occ), ['rows' => [['user_id' => $unverified->id, 'status' => 'present']]])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_REGISTERED');

        $this->putJson($this->url('instructor', $course, $occ), ['rows' => [
            ['user_id' => $account->id, 'status' => 'absent'],
            ['user_id' => $account->id, 'status' => 'present'],   // the same participant twice: the last row wins
        ]])->assertOk()->assertJsonPath('groups.confirmed.0.user_id', $account->id);
        $this->assertSame(1, ProgramAttendance::query()->where('user_id', $account->id)->count());
        $this->assertSame('present', ProgramAttendance::query()->where('user_id', $account->id)->value('status'));
    }

    public function test_the_policy_answers_before_the_url_mismatch_and_a_big_sheet_is_refused(): void
    {
        $mine = $this->course();
        $other = $this->course();
        $foreign = $this->occurrence($other);
        [$stranger] = $this->instructor();
        Sanctum::actingAs($stranger);

        // a caller who may not touch the meeting gets the same 403 whatever course the URL names
        $this->getJson($this->url('instructor', $mine, $foreign))->assertForbidden();
        $this->getJson($this->url('instructor', $other, $foreign))->assertForbidden();

        [$teacher] = $this->instructor($mine);
        $occ = $this->occurrence($mine);
        Sanctum::actingAs($teacher);
        $rows = array_map(fn (int $i) => ['user_id' => $i + 1, 'status' => 'present'], range(1, 501));
        $this->putJson($this->url('instructor', $mine, $occ), ['rows' => $rows])->assertStatus(422);
    }

    public function test_a_sheet_cannot_be_approved_before_the_meeting_started_and_an_empty_future_sheet_is_refused_for_everyone(): void
    {
        $course = $this->course();
        $future = $this->occurrence($course, ['starts_at' => now()->addDay()->format('Y-m-d H:i:s'), 'ends_at' => now()->addDay()->addHour()->format('Y-m-d H:i:s')]);
        [$teacher] = $this->instructor($course);

        Sanctum::actingAs($teacher);
        $this->postJson($this->url('instructor', $course, $future, 'attendance/approve'))->assertStatus(422)->assertJsonPath('code', 'MEETING_NOT_STARTED');

        Sanctum::actingAs($this->user('programs_manager'));
        $this->postJson($this->url('admin', $course, $future, 'attendance/approve'))->assertStatus(422)->assertJsonPath('code', 'EMPTY_SHEET');
        $this->assertSame(0, ProgramAttendanceSheet::query()->where('status', 'approved')->count());

        // once it started, the instructor approves
        $started = $this->occurrence($course);
        Sanctum::actingAs($teacher);
        $this->postJson($this->url('instructor', $course, $started, 'attendance/approve'))->assertOk()->assertJsonPath('sheet.status', 'approved');
    }

    public function test_the_legacy_save_goes_through_the_program_attendance_and_an_approved_sheet_locks_it(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructor($course);
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'اللقاء الأول', 'status' => 'scheduled', 'start_at' => now()->subHour(), 'end_at' => now()->addHour()]);
        $occ = $this->occurrence($course, ['course_session_id' => $session->id]);
        $student = $this->user();
        $this->enroll($student, $course);

        Sanctum::actingAs($teacher);
        $this->putJson("/api/instructor/attendance/{$session->id}", ['attendances' => [['student_id' => $student->id, 'status' => 'present']]])->assertOk();

        $this->assertSame('present', ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('user_id', $student->id)->value('status'), 'program_attendances is the truth');
        $this->assertSame(1, Attendance::query()->where('course_session_id', $session->id)->where('user_id', $student->id)->count(), 'mirrored once into the legacy table');

        // the first legacy save after the start locked the session AND approved its sheet: the program save of a non-manager is refused
        $this->assertSame(ProgramAttendanceSheet::APPROVED, ProgramAttendanceSheet::query()->where('occurrence_id', $occ->id)->value('status'));
        $this->putJson($this->url('instructor', $course, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'absent']]])
            ->assertStatus(423)->assertJsonPath('code', 'ATTENDANCE_SHEET_APPROVED');
        // a manager still edits
        Sanctum::actingAs($this->user('programs_manager'));
        $this->putJson($this->url('admin', $course, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'absent']]])->assertOk();
        $this->assertSame('absent', Attendance::query()->where('course_session_id', $session->id)->where('user_id', $student->id)->value('status'));
    }

    public function test_approving_a_sheet_locks_the_legacy_screen_of_a_live_session_meeting_too(): void
    {
        $course = $this->course();
        [$teacher, $profile] = $this->instructor($course);
        $lms = \App\Models\LmsSession::query()->create(['course_id' => $course->id, 'instructor_id' => $profile->id, 'title' => 'جلسة', 'session_date' => now()->toDateString(), 'start_time' => '10:00', 'end_time' => '11:00', 'status' => 'scheduled']);
        $occ = $this->occurrence($course, ['lms_session_id' => $lms->id]);

        Sanctum::actingAs($teacher);
        $this->postJson($this->url('instructor', $course, $occ, 'attendance/approve'))->assertOk();
        $this->assertTrue(AttendanceLock::query()->where('session_id', $lms->id)->exists());
    }

    // ── share: the client never uses its own clock ───────────────────────────

    public function test_the_share_action_names_the_target_meeting_and_join_accepts_it_in_the_body(): void
    {
        $course = $this->course(['type' => 'free', 'is_paid' => false, 'price' => 0, 'finance_approval_status' => 'approved']);
        $past = $this->occurrence($course, ['starts_at' => now()->subDays(2)->format('Y-m-d H:i:s'), 'ends_at' => now()->subDays(2)->addHour()->format('Y-m-d H:i:s')]);
        $now = $this->occurrence($course);
        $later = $this->occurrence($course, ['starts_at' => now()->addDays(3)->format('Y-m-d H:i:s'), 'ends_at' => now()->addDays(3)->addHour()->format('Y-m-d H:i:s')]);
        $student = $this->user();
        $this->enroll($student, $course);
        Sanctum::actingAs($student);

        $this->getJson("/api/programs/{$course->slug}/share")->assertOk()->assertJsonPath('action.type', 'join')->assertJsonPath('action.target_code', $now->code);
        $this->postJson("/api/programs/{$course->slug}/join")->assertStatus(422)->assertJsonPath('code', 'SESSION_REQUIRED');
        $this->postJson("/api/programs/{$course->slug}/join", ['code' => $now->code])->assertOk()->assertJsonPath('url', self::LINK);
        $this->assertSame(1, ProgramJoinAttempt::query()->where('occurrence_id', $now->id)->count());
        $this->assertNotNull($past);
        $this->assertNotNull($later);
    }

    // ── evaluation rollout ───────────────────────────────────────────────────

    public function test_a_meeting_locked_on_the_legacy_screen_counts_as_an_approved_sheet_for_the_evaluation(): void
    {
        $course = $this->course();
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'قديم', 'status' => 'scheduled', 'start_at' => now()->subDays(2), 'end_at' => now()->subDays(2)->addHour()]);
        $this->occurrence($course, ['course_session_id' => $session->id, 'starts_at' => now()->subDays(2)->format('Y-m-d H:i:s'), 'ends_at' => now()->subDays(2)->addHour()->format('Y-m-d H:i:s')]);
        $service = app(ProgramEvaluationService::class);

        $this->assertSame('sheets_pending', $service->eligibility($course)['reason']);

        AttendanceLock::query()->create(['course_session_id' => $session->id, 'locked_by' => $this->user('admin')->id, 'locked_at' => now()->subDay()]);
        $this->assertTrue($service->eligibility($course)['eligible']);

        // and the people who attended it on the legacy screen are the recipients
        $student = $this->user();
        Attendance::query()->create(['course_session_id' => $session->id, 'user_id' => $student->id, 'status' => 'present']);
        $this->assertSame([$student->id], $service->pendingRecipients($course)->pluck('id')->all());
    }

    // ── M2 / L6: what a delegated permission holder and a non-super role see ──

    public function test_a_delegated_permission_holder_sees_the_overview_without_contacts_and_errors_lose_their_hosts(): void
    {
        $course = $this->workshop();
        $this->occurrence($course);
        $student = $this->user('student', ['email' => 'participant@example.test']);
        $this->enroll($student, $course);
        $log = \App\Models\NotificationLog::query()->create([
            'user_id' => $student->id, 'recipient' => 'participant@example.test', 'type' => 'program_schedule_confirmed', 'channel' => 'email',
            'status' => 'failed', 'error_message' => 'Connection could not be established with host smtp.internal-mail.example:587 for participant@example.test',
        ]);
        ProgramNotification::query()->create([
            'course_id' => $course->id, 'type' => 'program_schedule_confirmed', 'recipient_user_id' => $student->id, 'recipient_email' => 'participant@example.test',
            'dedupe_key' => 'confirm:'.$course->id.':'.$student->id.':x', 'status' => 'failed', 'notification_log_id' => $log->id,
        ]);

        $delegate = $this->user('student');
        UserPermissionAssignment::query()->create(['user_id' => $delegate->id, 'permission_id' => Permission::query()->where('name', 'manage_programs')->value('id'), 'state' => 'allow', 'scope_type' => 'global', 'source_type' => 'direct_admin']);

        Sanctum::actingAs($delegate);
        $participants = $this->getJson("/api/admin/programs/{$course->id}/participants")->assertOk();
        $this->assertStringNotContainsString('participant@example.test', $participants->getContent());
        $notes = $this->getJson("/api/admin/programs/{$course->id}/notifications")->assertOk();
        $this->assertStringNotContainsString('participant@example.test', $notes->getContent());
        $this->assertStringNotContainsString('smtp.internal-mail.example', $notes->getContent());
        $this->getJson("/api/admin/programs/{$course->id}/overview")->assertOk();

        // a programs manager keeps the contacts; only a super admin reads the raw error
        Sanctum::actingAs($this->user('programs_manager'));
        $this->assertStringContainsString('participant@example.test', $this->getJson("/api/admin/programs/{$course->id}/participants")->getContent());
        $managerNotes = $this->getJson("/api/admin/programs/{$course->id}/notifications")->getContent();
        $this->assertStringNotContainsString('smtp.internal-mail.example', $managerNotes);
        Sanctum::actingAs($this->user('super_admin'));
        $this->assertStringContainsString('smtp.internal-mail.example', $this->getJson("/api/admin/programs/{$course->id}/notifications")->getContent());
    }

    // ── M3: erasure and export ───────────────────────────────────────────────

    public function test_erasure_anonymises_the_programme_journey_traces_and_the_export_lists_them(): void
    {
        $course = $this->workshop();
        $occ = $this->occurrence($course);
        $person = $this->user('student', ['email' => 'erase-me@example.test', 'timezone' => 'Asia/Riyadh', 'timezone_confirmed_at' => now()]);
        $this->enroll($person, $course);
        ProgramNotification::query()->create([
            'course_id' => $course->id, 'occurrence_id' => $occ->id, 'type' => 'program_schedule_updated', 'recipient_user_id' => $person->id, 'recipient_email' => 'erase-me@example.test',
            'dedupe_key' => 'update:'.$course->id.':'.$person->id.':h', 'payload' => ['previous' => [['starts_at' => '2026-12-01 10:00:00']]], 'status' => 'sent', 'error' => 'boom',
        ]);
        ProgramJoinAttempt::query()->create(['occurrence_id' => $occ->id, 'user_id' => $person->id, 'first_attempt_at' => now(), 'last_attempt_at' => now(), 'attempts_count' => 2]);
        ProgramAttendance::query()->create(['occurrence_id' => $occ->id, 'user_id' => $person->id, 'status' => 'present', 'source' => 'sheet', 'confirmed_by' => $this->user('programs_manager')->id, 'confirmed_at' => now(), 'notes' => 'ملاحظة خاصة']);
        $invitation = ProgramEvaluationInvitation::query()->create([
            'course_id' => $course->id, 'user_id' => $person->id, 'questions_snapshot' => [], 'token_hash' => hash('sha256', 'x'), 'sent_at' => now(), 'expires_at' => now()->addDay(), 'answered_at' => now(),
        ]);
        DB::table('program_evaluation_responses')->insert(['invitation_id' => $invitation->id, 'answers' => json_encode(['what_did_you_like' => 'تفاصيل']), 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $export = app(PersonalDataExportService::class)->build($person);
        $this->assertSame('Asia/Riyadh', $export['account']['timezone']);
        $this->assertCount(1, $export['program_notifications']);
        $this->assertCount(1, $export['program_join_attempts']);
        $this->assertSame('ملاحظة خاصة', $export['program_attendances'][0]['notes']);
        $this->assertCount(1, $export['program_evaluation_invitations']);
        $this->assertSame('تفاصيل', $export['program_evaluation_responses'][0]['answers']['what_did_you_like']);
        $this->assertStringNotContainsString('token_hash', json_encode($export));

        $this->assertNull(app(AccountErasureService::class)->erase($person->fresh()));

        $row = ProgramNotification::query()->first();
        $this->assertNull($row->recipient_user_id);
        $this->assertSame('deleted@'.AccountErasureService::DELETED_DOMAIN, $row->recipient_email);
        $this->assertNull($row->payload);
        $this->assertNull($row->error);
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->assertSame(0, DB::table('program_evaluation_responses')->count());
        $this->assertNull(ProgramAttendance::query()->first()->notes);
        $erased = User::withTrashed()->find($person->id);
        $this->assertNull($erased->timezone);
        $this->assertNull($erased->timezone_confirmed_at);
    }

    // ── venue ────────────────────────────────────────────────────────────────

    public function test_a_web_address_is_never_a_venue(): void
    {
        $online = $this->course(['location' => 'https://zoom.example.test/j/123', 'location_type' => 'hybrid', 'session_format' => 'hybrid']);
        $inPerson = $this->course(['location' => 'قاعة EMC، أمستردام', 'location_type' => 'offline', 'session_format' => 'offline']);

        $this->assertNull(ProgramMailBuilder::venue($online));
        $this->assertSame('قاعة EMC، أمستردام', ProgramMailBuilder::venue($inPerson));
    }
}
