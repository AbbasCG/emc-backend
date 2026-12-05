<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\InstructorCourseInvitation;
use App\Models\NotificationLog;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationResponse;
use App\Models\ProgramEvaluationTemplate;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Models\Registration;
use App\Models\User;
use App\Support\ProgramEvaluationQuestions;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The admin program details API (overview, participants, evaluation results, mail log): who may read it, the numbers for a workshop and
 * for a multi-meeting course, the privacy of the evaluation comments, the mail statuses, and that no payload ever carries a meeting link.
 */
class ProgramOverviewApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_LINK = 'https://zoom.example.test/j/SECRET-MEETING-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    // ── builders ─────────────────────────────────────────────────────────────

    private function user(string $role, array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    private function manager(): User
    {
        return $this->user('programs_manager');
    }

    private function occurrence(Course $course, int $sequence, string $startsUtc, string $endsUtc, array $over = []): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create(array_merge([
            'course_id' => $course->id, 'code' => strtolower(Str::random(10)), 'sequence' => $sequence, 'title' => null,
            'starts_at' => Carbon::parse($startsUtc, 'UTC'), 'ends_at' => Carbon::parse($endsUtc, 'UTC'),
            'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ], $over));
    }

    private function register(Course $course, ?User $user, string $status = 'registered', array $over = []): Registration
    {
        return Registration::query()->create(array_merge([
            'course_id' => $course->id, 'user_id' => $user?->id,
            'full_name' => $user?->name ?? 'ضيف بلا حساب', 'email' => $user?->email ?? 'guest-'.Str::random(5).'@example.test',
            'phone' => '0500000000', 'status' => $status,
        ], $over));
    }

    private function attempt(ProgramOccurrence $o, User $u, int $count = 1, string $first = '2026-07-24 17:55:00', ?string $last = null): void
    {
        ProgramJoinAttempt::query()->create([
            'occurrence_id' => $o->id, 'user_id' => $u->id, 'first_attempt_at' => $first,
            'last_attempt_at' => $last ?? $first, 'attempts_count' => $count,
        ]);
    }

    private function attend(ProgramOccurrence $o, User $u, string $status, ?User $by = null): void
    {
        ProgramAttendance::query()->create([
            'occurrence_id' => $o->id, 'user_id' => $u->id, 'status' => $status, 'source' => 'sheet',
            'confirmed_by' => $by?->id, 'confirmed_at' => '2026-07-24 20:30:00',
        ]);
    }

    /** A published free one-session workshop with ONE meeting, an instructor and a meeting link that must never be shown. */
    private function workshop(array $over = []): array
    {
        $instructorUser = $this->user('instructor', ['name' => 'المدرب سالم', 'email' => 'salem.'.Str::random(5).'@example.test', 'timezone' => 'Asia/Riyadh']);
        $instructor = Instructor::query()->create(['user_id' => $instructorUser->id, 'name' => 'المدرب سالم']);

        $course = Course::factory()->create(array_merge([
            'title' => 'ورشة التحليل', 'slug' => 'analysis-workshop', 'status' => 'published',
            'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'instructor_id' => $instructor->id, 'capacity' => 20, 'registration_open' => true,
            'meeting_link' => self::SECRET_LINK, 'location' => self::SECRET_LINK,
        ], $over));

        $occ = $this->occurrence($course, 1, '2026-07-24 18:00:00', '2026-07-24 20:00:00');

        return [$course, $occ, $instructorUser];
    }

    /** Workshop with the full seeded picture used by the numbers tests. @return array<string, mixed> */
    private function seededWorkshop(): array
    {
        [$course, $occ, $instructorUser] = $this->workshop();
        $manager = $this->manager();

        $u = [];
        foreach (['u1' => 'registered', 'u2' => 'registered', 'u3' => 'registered', 'u4' => 'payment_confirmed', 'u5' => 'Registered', 'u6' => 'pending_payment', 'u7' => 'cancelled'] as $key => $status) {
            $u[$key] = $this->user('student', ['name' => 'Name-'.$key, 'email' => $key.'@example.test']);
            $this->register($course, $u[$key], $status);
        }
        $guest = $this->register($course, null, 'registered', ['full_name' => 'Name-guest', 'email' => 'guest@example.test']);

        $this->attempt($occ, $u['u1'], 3, '2026-07-24 17:51:00', '2026-07-24 18:05:00');
        $this->attempt($occ, $u['u2']);
        $this->attempt($occ, $u['u3']);

        $this->attend($occ, $u['u1'], 'present', $manager);
        $this->attend($occ, $u['u2'], 'late', $manager);
        $this->attend($occ, $u['u3'], 'absent', $manager);
        $this->attend($occ, $u['u4'], 'present', $manager);   // never pressed «انضمام»: still confirmed
        ProgramAttendanceSheet::query()->create(['occurrence_id' => $occ->id, 'status' => 'draft']);

        return compact('course', 'occ', 'instructorUser', 'manager', 'u', 'guest');
    }

    /** A published free course with three meetings (the third cancelled). @return array<string, mixed> */
    private function seededCourse(): array
    {
        $instructorUser = $this->user('instructor');
        $instructor = Instructor::query()->create(['user_id' => $instructorUser->id, 'name' => 'مدرب الدورة']);
        $course = Course::factory()->create([
            'title' => 'دورة متعددة', 'slug' => 'multi-course', 'status' => 'published', 'program_type' => 'course',
            'instructor_id' => $instructor->id, 'meeting_link' => self::SECRET_LINK,
        ]);
        $o1 = $this->occurrence($course, 1, '2026-08-01 17:00:00', '2026-08-01 19:00:00');
        $o2 = $this->occurrence($course, 2, '2026-08-08 17:00:00', '2026-08-08 19:00:00');
        $o3 = $this->occurrence($course, 3, '2026-08-15 17:00:00', '2026-08-15 19:00:00', ['status' => 'cancelled']);

        $manager = $this->manager();
        $u = [];
        foreach (['a', 'b', 'c', 'd'] as $key) {
            $u[$key] = $this->user('student', ['name' => 'Student-'.$key, 'email' => $key.'@course.test']);
            $this->register($course, $u[$key], 'registered');
        }
        $this->register($course, $this->user('student'), 'pending_payment');

        $this->attempt($o1, $u['a']);
        $this->attempt($o1, $u['b']);
        $this->attempt($o2, $u['a'], 2);

        $this->attend($o1, $u['a'], 'present', $manager);
        $this->attend($o1, $u['b'], 'late', $manager);
        $this->attend($o1, $u['c'], 'absent', $manager);
        $this->attend($o2, $u['a'], 'present', $manager);
        $this->attend($o2, $u['d'], 'excused', $manager);
        ProgramAttendanceSheet::query()->create(['occurrence_id' => $o1->id, 'status' => 'approved', 'approved_by' => $manager->id, 'approved_at' => '2026-08-01 20:00:00']);

        return compact('course', 'o1', 'o2', 'o3', 'u', 'manager', 'instructorUser');
    }

    private function invitation(Course $course, User $user, ?array $answers, string $kind = 'workshop', ?array $snapshot = null, ?string $submittedAt = null, ?string $expires = null): ProgramEvaluationInvitation
    {
        $tpl = ProgramEvaluationTemplate::current($kind);
        $inv = ProgramEvaluationInvitation::query()->create([
            'course_id' => $course->id, 'user_id' => $user->id, 'template_id' => $tpl->id,
            'questions_snapshot' => $snapshot ?? ProgramEvaluationQuestions::forKind($kind),
            'token_hash' => hash('sha256', Str::random(40)), 'sent_at' => now(), 'expires_at' => $expires ?? now()->addDays(20),
            'answered_at' => $answers !== null ? now() : null,
        ]);
        if ($answers !== null) {
            ProgramEvaluationResponse::query()->create(['invitation_id' => $inv->id, 'answers' => $answers, 'submitted_at' => $submittedAt ?? now()]);
        }

        return $inv;
    }

    private function noMeetingLink(string $body): void
    {
        $this->assertStringNotContainsString('SECRET-MEETING-123', $body);
        $this->assertStringNotContainsString('meeting_link', $body);
        $this->assertStringNotContainsString('meeting_url', $body);
        $this->assertStringNotContainsString('zoom.example.test', $body);
    }

    // ── authorization ────────────────────────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function endpoints(): array
    {
        return ['overview' => ['overview'], 'participants' => ['participants'], 'evaluations' => ['evaluations'], 'notifications' => ['notifications']];
    }

    #[DataProvider('endpoints')]
    public function test_unauthenticated_requests_get_401(string $endpoint): void
    {
        [$course] = $this->workshop();

        $this->getJson("/api/admin/programs/{$course->id}/{$endpoint}")->assertUnauthorized();
    }

    #[DataProvider('endpoints')]
    public function test_the_programs_gate_roles_may_read_every_endpoint(string $endpoint): void
    {
        [$course] = $this->workshop();

        foreach (['programs_manager', 'admin', 'super_admin', 'tech_admin', 'department_manager'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson("/api/admin/programs/{$course->id}/{$endpoint}")->assertOk();
        }
    }

    #[DataProvider('endpoints')]
    public function test_other_roles_are_refused_including_the_programs_own_instructor(string $endpoint): void
    {
        [$course, , $instructorUser] = $this->workshop();
        $enrolled = $this->user('student');
        $this->register($course, $enrolled);

        foreach ([$instructorUser, $enrolled, $this->user('hr_manager'), $this->user('finance_manager'), $this->user('volunteer'), $this->user('ambassador')] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson("/api/admin/programs/{$course->id}/{$endpoint}")->assertForbidden();
        }
    }

    public function test_a_missing_or_deleted_course_is_404_and_a_bad_occurrence_filter_is_404(): void
    {
        Sanctum::actingAs($this->manager());
        [$course] = $this->workshop();
        [$other] = $this->workshop(['title' => 'ورشة أخرى', 'slug' => 'other-workshop']);
        $foreign = ProgramOccurrence::query()->where('course_id', $other->id)->firstOrFail();

        $this->getJson('/api/admin/programs/999999/overview')->assertNotFound();
        $this->getJson("/api/admin/programs/{$course->id}/participants?occurrence={$foreign->id}")->assertNotFound();

        $course->delete();
        $this->getJson("/api/admin/programs/{$course->id}/overview")->assertNotFound();
    }

    // ── overview: workshop ───────────────────────────────────────────────────

    public function test_workshop_overview_numbers_header_schedule_and_share(): void
    {
        $d = $this->seededWorkshop();
        $course = $d['course'];
        $occ = $d['occ'];
        ProgramScheduleState::query()->updateOrCreate(['course_id' => $course->id], ['confirmed_at' => '2026-07-20 10:00:00', 'schedule_hash' => 'h1', 'snapshot' => []]);

        // evaluation: 3 invited, 2 answered
        $this->invitation($course, $d['u']['u1'], ['overall_rating' => 5]);
        $this->invitation($course, $d['u']['u2'], ['overall_rating' => 3]);
        $this->invitation($course, $d['u']['u4'], null);

        Sanctum::actingAs($d['manager']);
        $res = $this->getJson("/api/admin/programs/{$course->id}/overview")->assertOk();

        $res->assertJsonPath('program.id', $course->id)
            ->assertJsonPath('program.slug', 'analysis-workshop')
            ->assertJsonPath('program.kind', 'workshop')
            ->assertJsonPath('program.title', 'ورشة التحليل')
            ->assertJsonPath('program.status', 'published')
            ->assertJsonPath('program.registration_open', true)
            ->assertJsonPath('program.is_paid', false)
            ->assertJsonPath('instructor.name', 'المدرب سالم')
            ->assertJsonPath('instructor.email', $d['instructorUser']->email)
            ->assertJsonPath('instructor.timezone', 'Asia/Riyadh')
            ->assertJsonPath('instructor.invitation', null)
            ->assertJsonPath('schedule.timezone', 'Europe/Amsterdam')
            ->assertJsonPath('schedule.timezone_label', 'توقيت هولندا (Europe/Amsterdam)')
            ->assertJsonPath('schedule.confirmed', true)
            ->assertJsonCount(1, 'schedule.occurrences')
            ->assertJsonPath('schedule.occurrences.0.code', $occ->code)
            ->assertJsonPath('schedule.occurrences.0.starts_at_utc', '2026-07-24T18:00:00Z')
            ->assertJsonPath('schedule.occurrences.0.starts_at_nl', '2026-07-24T20:00:00+02:00')
            ->assertJsonPath('schedule.occurrences.0.ends_at_nl', '2026-07-24T22:00:00+02:00')
            ->assertJsonPath('schedule.occurrences.0.sheet_status', 'draft')
            ->assertJsonPath('schedule.occurrences.0.counts', ['registered' => 6, 'tried_join' => 3, 'confirmed' => 3])
            ->assertJsonPath('schedule.occurrences.0.join_url', rtrim((string) config('program_journey.frontend_url'), '/').'/programs/analysis-workshop/sessions/'.$occ->code)
            ->assertJsonPath('share.program_url', rtrim((string) config('program_journey.frontend_url'), '/').'/programs/analysis-workshop')
            ->assertJsonPath('share.registration_status_label_ar', 'التسجيل مفتوح')
            ->assertJsonPath('share.registration_is_open', true)
            // u1..u3 registered, u4 payment_confirmed, u5 legacy «Registered», the guest = 6; u6 pending; u7 cancelled counts nowhere
            ->assertJsonPath('counts.registered', 6)
            ->assertJsonPath('counts.pending_payment', 1)
            ->assertJsonPath('counts.tried_join_unique', 3)
            ->assertJsonPath('counts.confirmed_unique', 3)        // u1 present, u2 late, u4 present (u3 absent does not count)
            ->assertJsonPath('counts.evaluation_invited', 3)
            ->assertJsonPath('counts.evaluation_responses', 2)
            ->assertJsonPath('counts.response_rate', 66.7);

        $this->noMeetingLink($res->getContent());
    }

    public function test_overview_of_an_unconfirmed_draft_without_instructor_or_attendance(): void
    {
        $course = Course::factory()->create(['status' => 'draft', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session', 'slug' => 'draft-ws', 'meeting_link' => self::SECRET_LINK]);
        $this->occurrence($course, 1, '2026-09-01 10:00:00', '2026-09-01 12:00:00');

        Sanctum::actingAs($this->manager());
        $res = $this->getJson("/api/admin/programs/{$course->id}/overview")->assertOk();

        $res->assertJsonPath('instructor', null)
            ->assertJsonPath('schedule.confirmed', false)
            ->assertJsonPath('schedule.confirmed_at', null)
            ->assertJsonPath('schedule.occurrences.0.sheet_status', 'none')
            ->assertJsonPath('schedule.occurrences.0.counts', ['registered' => 0, 'tried_join' => 0, 'confirmed' => 0])
            ->assertJsonPath('share.registration_is_open', false)
            ->assertJsonPath('share.registration_status_label_ar', 'غير منشور')
            ->assertJsonPath('counts.response_rate', 0)
            ->assertJsonPath('counts.evaluation_invited', 0);
        $this->noMeetingLink($res->getContent());
    }

    public function test_the_instructor_invitation_state_is_shown_with_or_without_an_assigned_instructor(): void
    {
        $course = Course::factory()->create(['status' => 'draft', 'program_type' => 'course', 'slug' => 'inv-course']);
        InstructorCourseInvitation::query()->create([
            'course_id' => $course->id, 'email' => 'invited@example.test', 'token_hash' => hash('sha256', 'x'), 'state' => 'pending',
            'expires_at' => now()->addDays(3), 'send_count' => 1,
        ]);

        Sanctum::actingAs($this->manager());
        $res = $this->getJson("/api/admin/programs/{$course->id}/overview")->assertOk()
            ->assertJsonPath('instructor.id', null)
            ->assertJsonPath('instructor.email', 'invited@example.test')
            ->assertJsonPath('instructor.invitation.state', 'pending')
            ->assertJsonPath('instructor.invitation.state_label_ar', 'بانتظار إكمال البيانات');

        $this->assertStringNotContainsString('token', strtolower($res->getContent()));
    }

    public function test_registration_label_reflects_why_registration_is_not_open(): void
    {
        Sanctum::actingAs($this->manager());
        $cases = [
            'closed'      => [['registration_status' => 'closed'], 'التسجيل مغلق', false],
            'coming soon' => [['registration_status' => 'coming_soon'], 'يبدأ التسجيل قريبًا', false],
            'paid unapproved' => [['type' => 'paid', 'price' => 50, 'is_paid' => true, 'finance_approval_status' => 'pending'], 'بانتظار اعتماد المالية', false],
            'switch off'  => [['registration_open' => false], 'التسجيل مغلق', false],
            'full'        => [['capacity' => 1], 'اكتمل العدد', false],
        ];
        foreach ($cases as $name => [$attrs, $label, $open]) {
            [$course] = $this->workshop(array_merge(['slug' => 'c-'.Str::random(6)], $attrs));
            if ($name === 'full') {
                $this->register($course, $this->user('student'));
            }
            $this->getJson("/api/admin/programs/{$course->id}/overview")->assertOk()
                ->assertJsonPath('share.registration_status_label_ar', $label)
                ->assertJsonPath('share.registration_is_open', $open)
                ->assertJsonPath('program.registration_open', $open);
        }
    }

    // ── overview: multi-meeting course ───────────────────────────────────────

    public function test_course_overview_counts_per_meeting_and_unique_across_meetings(): void
    {
        $d = $this->seededCourse();
        $course = $d['course'];

        Sanctum::actingAs($d['manager']);
        $res = $this->getJson("/api/admin/programs/{$course->id}/overview")->assertOk();

        $res->assertJsonPath('program.kind', 'course')
            ->assertJsonCount(3, 'schedule.occurrences')
            ->assertJsonPath('schedule.occurrences.0.counts', ['registered' => 4, 'tried_join' => 2, 'confirmed' => 2])   // a present, b late
            ->assertJsonPath('schedule.occurrences.0.sheet_status', 'approved')
            ->assertJsonPath('schedule.occurrences.1.counts', ['registered' => 4, 'tried_join' => 1, 'confirmed' => 1])   // a present; d excused does not count
            ->assertJsonPath('schedule.occurrences.1.sheet_status', 'none')
            ->assertJsonPath('schedule.occurrences.2.status', 'cancelled')
            ->assertJsonPath('schedule.occurrences.2.counts', ['registered' => 4, 'tried_join' => 0, 'confirmed' => 0])
            ->assertJsonPath('counts.registered', 4)
            ->assertJsonPath('counts.pending_payment', 1)
            ->assertJsonPath('counts.tried_join_unique', 2)       // a and b, however many meetings they tried
            ->assertJsonPath('counts.confirmed_unique', 2);       // a (twice) and b
        $this->noMeetingLink($res->getContent());
    }

    public function test_legacy_attendance_is_read_when_a_meeting_has_no_program_rows_and_program_rows_win_otherwise(): void
    {
        $course = Course::factory()->create(['status' => 'published', 'program_type' => 'course', 'slug' => 'legacy-course']);
        $s1 = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'اللقاء 1', 'start_at' => '2026-05-01 10:00:00', 'end_at' => '2026-05-01 12:00:00']);
        $s2 = CourseSession::query()->create(['course_id' => $course->id, 'title' => 'اللقاء 2', 'start_at' => '2026-05-08 10:00:00', 'end_at' => '2026-05-08 12:00:00']);
        $o1 = $this->occurrence($course, 1, '2026-05-01 08:00:00', '2026-05-01 10:00:00', ['course_session_id' => $s1->id]);
        $o2 = $this->occurrence($course, 2, '2026-05-08 08:00:00', '2026-05-08 10:00:00', ['course_session_id' => $s2->id]);

        $x = $this->user('student');
        $y = $this->user('student');
        $this->register($course, $x);
        $this->register($course, $y);
        // meeting 1 has only legacy rows; meeting 2 has a program row that overrides its legacy row
        Attendance::query()->create(['course_session_id' => $s1->id, 'user_id' => $x->id, 'status' => 'present']);
        Attendance::query()->create(['course_session_id' => $s1->id, 'user_id' => $y->id, 'status' => 'absent']);
        Attendance::query()->create(['course_session_id' => $s2->id, 'user_id' => $y->id, 'status' => 'present']);
        $this->attend($o2, $x, 'present');

        Sanctum::actingAs($this->manager());
        $this->getJson("/api/admin/programs/{$course->id}/overview")->assertOk()
            ->assertJsonPath('schedule.occurrences.0.counts.confirmed', 1)   // x from the legacy row
            ->assertJsonPath('schedule.occurrences.1.counts.confirmed', 1)   // x from the program row; y's legacy row is ignored
            ->assertJsonPath('counts.confirmed_unique', 1);

        $this->getJson("/api/admin/programs/{$course->id}/participants?occurrence={$o1->id}&group=confirmed")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $x->id)
            ->assertJsonPath('data.0.attendance.status', 'present')
            ->assertJsonPath('data.0.attendance.confirmed_by', null);
    }

    // ── participants ─────────────────────────────────────────────────────────

    public function test_workshop_participants_default_to_its_single_meeting_with_the_three_facts_apart(): void
    {
        $d = $this->seededWorkshop();
        $course = $d['course'];
        Sanctum::actingAs($d['manager']);

        $res = $this->getJson("/api/admin/programs/{$course->id}/participants?per_page=50")->assertOk();
        $res->assertJsonPath('view', 'occurrence')
            ->assertJsonPath('occurrence.id', $d['occ']->id)
            ->assertJsonPath('summary', ['registered' => 6, 'tried_join' => 3, 'confirmed' => 3])
            ->assertJsonPath('meta.total', 8);       // 7 users + the guest, every registration status

        $rows = collect($res->json('data'))->keyBy('name');

        $u1 = $rows['Name-u1'];
        $this->assertSame($d['u']['u1']->id, $u1['user_id']);
        $this->assertSame('registered', $u1['registration_status']);
        $this->assertSame(3, $u1['join_attempt']['count']);
        $this->assertSame('2026-07-24T17:51:00Z', $u1['join_attempt']['first_at']);
        $this->assertSame('2026-07-24T18:05:00Z', $u1['join_attempt']['last_at']);
        $this->assertSame('present', $u1['attendance']['status']);
        $this->assertSame(['id' => $d['manager']->id, 'name' => $d['manager']->name], $u1['attendance']['confirmed_by']);
        $this->assertNotNull($u1['attendance']['confirmed_at']);

        // pressed «انضمام» but was marked absent: tried, not confirmed
        $this->assertNotNull($rows['Name-u3']['join_attempt']);
        $this->assertSame('absent', $rows['Name-u3']['attendance']['status']);
        // confirmed without ever pressing «انضمام»
        $this->assertNull($rows['Name-u4']['join_attempt']);
        $this->assertSame('present', $rows['Name-u4']['attendance']['status']);
        $this->assertSame('payment_confirmed', $rows['Name-u4']['registration_status']);
        // legacy status value is normalised
        $this->assertSame('registered', $rows['Name-u5']['registration_status']);
        $this->assertNull($rows['Name-u5']['join_attempt']);
        $this->assertNull($rows['Name-u5']['attendance']);
        $this->assertSame('pending_payment', $rows['Name-u6']['registration_status']);
        $this->assertSame('cancelled', $rows['Name-u7']['registration_status']);

        // guest registration (no account) is listed
        $guest = $rows['Name-guest'];
        $this->assertNull($guest['user_id']);
        $this->assertTrue($guest['is_guest']);
        $this->assertSame('guest@example.test', $guest['email']);
        $this->assertNull($guest['join_attempt']);
        $this->assertNull($guest['attendance']);

        $this->noMeetingLink($res->getContent());
    }

    public function test_a_guest_who_later_opened_an_account_gets_the_attempt_and_attendance_of_that_account(): void
    {
        [$course, $occ] = $this->workshop();
        $account = $this->user('student', ['email' => 'later@example.test', 'name' => 'Later Account']);
        $this->register($course, null, 'registered', ['full_name' => 'Later Guest', 'email' => 'Later@Example.test']);
        $this->attempt($occ, $account);
        $this->attend($occ, $account, 'present');

        Sanctum::actingAs($this->manager());
        $this->getJson("/api/admin/programs/{$course->id}/participants")->assertOk()
            ->assertJsonPath('data.0.is_guest', true)
            ->assertJsonPath('data.0.user_id', $account->id)
            ->assertJsonPath('data.0.join_attempt.count', 1)
            ->assertJsonPath('data.0.attendance.status', 'present');
    }

    public function test_filters_status_search_group_and_pagination(): void
    {
        $d = $this->seededWorkshop();
        $course = $d['course'];
        Sanctum::actingAs($d['manager']);
        $base = "/api/admin/programs/{$course->id}/participants";

        $names = fn ($res) => collect($res->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['Name-u6'], $names($this->getJson("$base?status=pending_payment")->assertOk()));
        $this->assertSame(['Name-u7'], $names($this->getJson("$base?status=cancelled")->assertOk()));
        $this->assertSame(['Name-u4'], $names($this->getJson("$base?status=Payment%20Confirmed")->assertOk()));    // legacy spelling accepted
        $this->assertCount(6, $this->getJson("$base?status=active")->assertOk()->json('data'));
        $this->assertSame(['Name-u1', 'Name-u2', 'Name-u3'], $names($this->getJson("$base?group=tried_join")->assertOk()));
        $this->assertSame(['Name-u1', 'Name-u2', 'Name-u4'], $names($this->getJson("$base?group=confirmed")->assertOk()));
        $this->assertSame(['Name-u3'], $names($this->getJson("$base?q=u3@example")->assertOk()));
        $this->assertSame(['Name-guest'], $names($this->getJson("$base?q=NAME-GUEST")->assertOk()));
        $this->assertSame([], $names($this->getJson("$base?q=%25")->assertOk()));                                   // a wildcard is a literal

        $p1 = $this->getJson("$base?per_page=3&page=1")->assertOk();
        $p3 = $this->getJson("$base?per_page=3&page=3")->assertOk();
        $this->assertCount(3, $p1->json('data'));
        $this->assertCount(2, $p3->json('data'));
        $this->assertSame(8, $p1->json('meta.total'));
        $this->assertSame(3, $p1->json('meta.last_page'));
        $this->assertSame([], array_intersect(array_column($p1->json('data'), 'registration_id'), array_column($p3->json('data'), 'registration_id')));

        $this->getJson("$base?per_page=1000")->assertStatus(422);
        $this->getJson("$base?group=nonsense")->assertStatus(422);
    }

    public function test_course_participants_program_level_and_per_occurrence_views(): void
    {
        $d = $this->seededCourse();
        $course = $d['course'];
        Sanctum::actingAs($d['manager']);

        $program = $this->getJson("/api/admin/programs/{$course->id}/participants")->assertOk();
        $program->assertJsonPath('view', 'program')->assertJsonPath('occurrence', null)
            ->assertJsonPath('summary', ['registered' => 4, 'tried_join' => 2, 'confirmed' => 2]);
        $rows = collect($program->json('data'))->keyBy('name');

        $this->assertSame(2, $rows['Student-a']['attended_meetings']);
        $this->assertSame(3, $rows['Student-a']['join_attempt']['count']);        // 1 + 2 clicks over two meetings
        $this->assertSame(1, $rows['Student-b']['attended_meetings']);
        $this->assertSame(0, $rows['Student-c']['attended_meetings']);            // absent
        $this->assertSame(0, $rows['Student-d']['attended_meetings']);            // excused
        $this->assertNull($rows['Student-a']['attendance']);

        $o2 = $this->getJson("/api/admin/programs/{$course->id}/participants?occurrence={$d['o2']->code}")->assertOk();   // by code
        $o2->assertJsonPath('view', 'occurrence')->assertJsonPath('occurrence.sequence', 2)
            ->assertJsonPath('summary', ['registered' => 4, 'tried_join' => 1, 'confirmed' => 1]);
        $rows2 = collect($o2->json('data'))->keyBy('name');
        $this->assertSame('present', $rows2['Student-a']['attendance']['status']);
        $this->assertSame(2, $rows2['Student-a']['join_attempt']['count']);
        $this->assertSame('excused', $rows2['Student-d']['attendance']['status']);
        $this->assertNull($rows2['Student-b']['attendance']);
        $this->assertNull($rows2['Student-b']['join_attempt']);
    }

    // ── evaluations ──────────────────────────────────────────────────────────

    private function answers(array $over = []): array
    {
        return array_merge([
            'overall_rating' => 5, 'course_content_rating' => 4, 'instructor_rating' => 5, 'organization_rating' => 3,
            'difficulty_level' => 'متوسط', 'what_did_you_like' => 'تنظيم ممتاز', 'what_can_be_improved' => 'مدة أطول',
            'would_recommend' => true, 'additional_notes' => 'شكرًا لكم',
        ], $over);
    }

    public function test_evaluation_results_are_computed_from_each_invitations_own_snapshot(): void
    {
        $d = $this->seededWorkshop();
        $course = $d['course'];
        $this->invitation($course, $d['u']['u1'], $this->answers(), submittedAt: '2026-07-25 09:00:00');
        $this->invitation($course, $d['u']['u2'], $this->answers([
            'overall_rating' => 3, 'course_content_rating' => 4, 'instructor_rating' => 5, 'organization_rating' => 4,
            'difficulty_level' => 'سهل', 'what_can_be_improved' => 'جودة الصوت', 'would_recommend' => false, 'additional_notes' => '',
        ]), submittedAt: '2026-07-26 09:00:00');
        $this->invitation($course, $d['u']['u4'], null);   // invited, not answered

        Sanctum::actingAs($d['manager']);
        $res = $this->getJson("/api/admin/programs/{$course->id}/evaluations")->assertOk();

        $res->assertJsonPath('invited', 3)
            ->assertJsonPath('responses', 2)
            ->assertJsonPath('response_rate', 66.7)
            ->assertJsonPath('template_version', 1)
            ->assertJsonPath('completed', false);       // one invitation is still open

        $q = collect($res->json('per_question'))->keyBy('key');
        $this->assertSame(['overall_rating', 'course_content_rating', 'instructor_rating', 'organization_rating', 'difficulty_level', 'what_did_you_like', 'what_can_be_improved', 'would_recommend', 'additional_notes'], $q->keys()->all());

        $this->assertSame('rating', $q['overall_rating']['type']);
        $this->assertEquals(4.0, $q['overall_rating']['avg']);
        $this->assertEquals([1 => 0, 2 => 0, 3 => 1, 4 => 0, 5 => 1], $q['overall_rating']['distribution']);
        $this->assertEquals(4.0, $q['course_content_rating']['avg']);
        $this->assertEquals(5.0, $q['instructor_rating']['avg']);
        $this->assertEquals(3.5, $q['organization_rating']['avg']);
        $this->assertSame(2, $q['organization_rating']['answered']);

        $this->assertSame('choice', $q['difficulty_level']['type']);
        $this->assertSame(['سهل' => 1, 'متوسط' => 1, 'صعب' => 0], $q['difficulty_level']['counts']);

        $this->assertSame('boolean', $q['would_recommend']['type']);
        $this->assertSame(1, $q['would_recommend']['yes']);
        $this->assertSame(1, $q['would_recommend']['no']);

        $this->assertSame('text', $q['what_did_you_like']['type']);
        $this->assertSame(2, $q['what_did_you_like']['answered']);
        $this->assertSame(1, $q['additional_notes']['answered']);     // the empty note is not counted

        // anonymity: with fewer than 3 responses no free text is shown at all (it would point at one person); the count is still reported
        $this->assertSame(5, $res->json('comments_total'));
        $this->assertTrue($res->json('comments_hidden'));
        $this->assertSame([], $res->json('comments'));

        $body = $res->getContent();
        foreach (['u1@example.test', 'u2@example.test', 'u4@example.test', 'Name-u1', 'Name-u2', 'Name-u4', 'user_id', 'invitation_id', 'token'] as $pii) {
            $this->assertStringNotContainsString($pii, $body);
        }
        $this->noMeetingLink($body);
    }

    public function test_comments_appear_from_three_responses_and_carry_only_the_day(): void
    {
        $d = $this->seededWorkshop();
        $course = $d['course'];
        $this->invitation($course, $d['u']['u1'], $this->answers(), submittedAt: '2026-07-25 09:13:44');
        $this->invitation($course, $d['u']['u2'], $this->answers(['what_can_be_improved' => 'جودة الصوت', 'additional_notes' => '']), submittedAt: '2026-07-26 21:40:10');
        $this->invitation($course, $d['u']['u3'], $this->answers(), submittedAt: '2026-07-26 22:05:00');

        Sanctum::actingAs($d['manager']);
        $res = $this->getJson("/api/admin/programs/{$course->id}/evaluations")->assertOk();

        $this->assertFalse($res->json('comments_hidden'));
        $comments = $res->json('comments');
        $this->assertSame(8, $res->json('comments_total'));   // 3 x (liked + improved) + 2 notes
        $this->assertCount(8, $comments);
        $this->assertSame('2026-07-26T00:00:00Z', $comments[0]['submitted_at']);
        $this->assertSame('2026-07-25T00:00:00Z', $comments[array_key_last($comments)]['submitted_at']);
        foreach ($comments as $c) {
            $this->assertSame(['key', 'label_ar', 'text', 'submitted_at'], array_keys($c));
            $this->assertStringEndsWith('T00:00:00Z', $c['submitted_at']);
        }
        $this->assertContains('جودة الصوت', array_column($comments, 'text'));
        $this->assertNotContains('', array_column($comments, 'text'));
    }

    public function test_each_invitation_is_read_with_its_own_questions_even_after_the_questions_changed(): void
    {
        [$course] = $this->workshop();
        $a = $this->user('student');
        $b = $this->user('student');

        $old = [
            ['key' => 'overall_rating', 'type' => 'rating', 'label_ar' => 'التقييم القديم', 'required' => true],
            ['key' => 'legacy_question', 'type' => 'boolean', 'label_ar' => 'سؤال قديم', 'required' => false],
        ];
        $new = [
            ['key' => 'overall_rating', 'type' => 'rating', 'label_ar' => 'التقييم الجديد', 'required' => true],
            ['key' => 'fresh_question', 'type' => 'choice', 'label_ar' => 'سؤال جديد', 'required' => false, 'options' => ['x', 'y']],
        ];
        $this->invitation($course, $a, ['overall_rating' => 2, 'legacy_question' => true], snapshot: $old);
        $this->invitation($course, $b, ['overall_rating' => 4, 'fresh_question' => 'y'], snapshot: $new);

        Sanctum::actingAs($this->manager());
        $q = collect($this->getJson("/api/admin/programs/{$course->id}/evaluations")->assertOk()->json('per_question'))->keyBy('key');

        $this->assertEquals(3.0, $q['overall_rating']['avg']);
        $this->assertSame('التقييم الجديد', $q['overall_rating']['label_ar']);       // the most recently asked wording
        $this->assertSame(1, $q['legacy_question']['yes']);
        $this->assertSame(['x' => 0, 'y' => 1], $q['fresh_question']['counts']);
    }

    public function test_evaluation_results_with_no_invitations_and_with_invitations_but_no_responses(): void
    {
        [$course] = $this->workshop();
        Sanctum::actingAs($this->manager());

        $this->getJson("/api/admin/programs/{$course->id}/evaluations")->assertOk()
            ->assertJsonPath('sent', false)
            ->assertJsonPath('invited', 0)
            ->assertJsonPath('responses', 0)
            ->assertJsonPath('response_rate', 0)
            ->assertJsonPath('template_version', 1)       // the version that would be used
            ->assertJsonPath('per_question', [])
            ->assertJsonPath('comments', [])
            ->assertJsonPath('completed', false);

        $this->invitation($course, $this->user('student'), null);
        $res = $this->getJson("/api/admin/programs/{$course->id}/evaluations")->assertOk()
            ->assertJsonPath('sent', true)
            ->assertJsonPath('invited', 1)
            ->assertJsonPath('responses', 0)
            ->assertJsonPath('response_rate', 0)
            ->assertJsonPath('comments', [])
            ->assertJsonPath('completed', false);

        $rating = collect($res->json('per_question'))->firstWhere('key', 'overall_rating');
        $this->assertNull($rating['avg']);
        $this->assertSame(0, $rating['answered']);
        $this->assertEquals([1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0], $rating['distribution']);
    }

    public function test_evaluation_is_completed_when_every_invitation_is_answered_or_expired(): void
    {
        [$course] = $this->workshop();
        $this->invitation($course, $this->user('student'), $this->answers());
        $this->invitation($course, $this->user('student'), null, expires: now()->subDay()->toDateTimeString());

        Sanctum::actingAs($this->manager());
        $this->getJson("/api/admin/programs/{$course->id}/evaluations")->assertOk()
            ->assertJsonPath('invited', 2)
            ->assertJsonPath('responses', 1)
            ->assertJsonPath('response_rate', 50)
            ->assertJsonPath('completed', true);
    }

    // ── notifications ────────────────────────────────────────────────────────

    private function ledger(Course $course, string $type, string $email, string $status, array $over = []): ProgramNotification
    {
        return ProgramNotification::query()->create(array_merge([
            'course_id' => $course->id, 'type' => $type, 'recipient_email' => $email, 'dedupe_key' => $type.':'.Str::random(12), 'status' => $status,
        ], $over));
    }

    private function log(string $status, array $over = []): NotificationLog
    {
        return NotificationLog::query()->create(array_merge(['channel' => 'email', 'type' => 'program_schedule_confirmed', 'recipient' => 'x@example.test', 'status' => $status], $over));
    }

    public function test_the_mail_log_shows_each_message_status_with_a_human_reason_and_never_writes(): void
    {
        // a course with no instructor and no registrations, so nothing else writes ledger rows for it
        $course = Course::factory()->create(['status' => 'draft', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session', 'slug' => 'mail-log', 'meeting_link' => self::SECRET_LINK]);
        $occ = $this->occurrence($course, 1, '2026-07-24 18:00:00', '2026-07-24 20:00:00');
        $person = $this->user('student', ['name' => 'Mail Person', 'email' => 'mail.person@example.test']);

        $sentLog = $this->log('sent', ['sent_at' => '2026-07-20 10:00:05']);
        $failedLog = $this->log('failed', ['type' => 'program_schedule_updated', 'error_message' => 'Connection refused by smtp.example.test']);
        $prefLog = $this->log('skipped_user_preference', ['type' => 'program_registration_confirmed']);
        $offLog = $this->log('skipped_disabled', ['type' => 'program_evaluation_invite']);

        $sent = $this->ledger($course, 'program_schedule_confirmed', 'mail.person@example.test', 'queued', ['recipient_user_id' => $person->id, 'occurrence_id' => $occ->id, 'notification_log_id' => $sentLog->id]);
        $failed = $this->ledger($course, 'program_schedule_updated', 'fail@example.test', 'queued', [
            'notification_log_id' => $failedLog->id,
            'payload' => [
                'previous' => [['occurrence_id' => $occ->id, 'code' => $occ->code, 'starts_at' => '2026-07-24 18:00:00', 'ends_at' => '2026-07-24 20:00:00']],
                'schedule' => [['occurrence_id' => $occ->id, 'code' => $occ->code, 'starts_at' => '2026-07-25 18:00:00', 'ends_at' => '2026-07-25 20:00:00', 'meeting_link' => self::SECRET_LINK]],
            ],
        ]);
        $pref = $this->ledger($course, 'program_registration_confirmed', 'pref@example.test', 'queued', ['notification_log_id' => $prefLog->id]);
        $off = $this->ledger($course, 'program_evaluation_invite', 'off@example.test', 'queued', ['notification_log_id' => $offLog->id]);
        $waiting = $this->ledger($course, 'program_schedule_confirmed', 'wait@example.test', 'pending');
        $noRecipient = $this->ledger($course, 'program_schedule_confirmed', 'nobody@example.test', 'skipped', ['error' => 'no_valid_recipient']);
        // another program's row must not leak in
        $other = Course::factory()->create(['slug' => 'other-ledger']);
        $this->ledger($other, 'program_schedule_confirmed', 'leak@example.test', 'sent');

        Sanctum::actingAs($this->manager());
        $res = $this->getJson("/api/admin/programs/{$course->id}/notifications?per_page=50")->assertOk();
        $res->assertJsonPath('meta.total', 6);
        $rows = collect($res->json('data'))->keyBy('id');

        $this->assertSame('sent', $rows[$sent->id]['status']);
        $this->assertSame('أُرسلت', $rows[$sent->id]['status_label_ar']);
        $this->assertSame('2026-07-20T10:00:05Z', $rows[$sent->id]['sent_at']);
        $this->assertSame('program_schedule_confirmed', $rows[$sent->id]['type']);
        $this->assertSame('اعتماد جدول البرنامج', $rows[$sent->id]['type_label_ar']);
        $this->assertSame('Mail Person', $rows[$sent->id]['recipient_name']);
        $this->assertSame('mail.person@example.test', $rows[$sent->id]['recipient_email']);
        $this->assertSame(['id' => $occ->id, 'code' => $occ->code, 'sequence' => 1], $rows[$sent->id]['occurrence']);
        $this->assertNull($rows[$sent->id]['error']);
        $this->assertNull($rows[$sent->id]['schedule_snapshot']);

        $this->assertSame('failed', $rows[$failed->id]['status']);
        $this->assertSame('فشل الإرسال', $rows[$failed->id]['status_label_ar']);
        $this->assertStringContainsString('تعذّر إرسال الرسالة', $rows[$failed->id]['error']);
        $this->assertSame('Connection refused by […]', $rows[$failed->id]['error_detail']);   // a non-super role never reads the host
        $this->assertSame('تحديث موعد البرنامج', $rows[$failed->id]['type_label_ar']);
        $this->assertSame('2026-07-24T18:00:00Z', $rows[$failed->id]['schedule_snapshot']['previous'][0]['starts_at_utc']);
        $this->assertSame('2026-07-24T20:00:00+02:00', $rows[$failed->id]['schedule_snapshot']['previous'][0]['starts_at_nl']);
        $this->assertSame('2026-07-25T18:00:00Z', $rows[$failed->id]['schedule_snapshot']['new'][0]['starts_at_utc']);
        $this->assertSame('2026-07-25T22:00:00+02:00', $rows[$failed->id]['schedule_snapshot']['new'][0]['ends_at_nl']);
        $this->assertArrayNotHasKey('meeting_link', $rows[$failed->id]['schedule_snapshot']['new'][0]);

        $this->assertSame('skipped', $rows[$pref->id]['status']);
        $this->assertSame('أوقف المستلم هذا النوع من الرسائل في تفضيلاته.', $rows[$pref->id]['error']);
        $this->assertSame('skipped', $rows[$off->id]['status']);
        $this->assertSame('هذا النوع من الرسائل موقوف من إعدادات البريد في المنصة.', $rows[$off->id]['error']);

        $this->assertSame('queued', $rows[$waiting->id]['status']);        // «pending» is shown as waiting to send
        $this->assertSame('skipped', $rows[$noRecipient->id]['status']);
        $this->assertSame('لا يوجد بريد إلكتروني صالح لهذا المستلم.', $rows[$noRecipient->id]['error']);

        $this->assertNotContains('leak@example.test', array_column($res->json('data'), 'recipient_email'));
        $this->noMeetingLink($res->getContent());

        // a GET is read-only: the ledger still says what it said
        $this->assertSame('queued', $sent->fresh()->status);
        $this->assertSame('queued', $failed->fresh()->status);
        $this->assertNull($failed->fresh()->error);
    }

    public function test_the_mail_log_filters_by_type_and_paginates_newest_first(): void
    {
        $course = Course::factory()->create(['status' => 'draft', 'slug' => 'mail-page']);
        $ids = [];
        foreach (range(1, 5) as $i) {
            $ids[] = $this->ledger($course, 'program_schedule_confirmed', "c{$i}@example.test", 'sent')->id;
        }
        $reg = $this->ledger($course, 'program_registration_confirmed', 'r@example.test', 'sent');

        Sanctum::actingAs($this->manager());
        $base = "/api/admin/programs/{$course->id}/notifications";

        $res = $this->getJson("$base?type=program_schedule_confirmed&per_page=2&page=1")->assertOk();
        $res->assertJsonPath('meta.total', 5)->assertJsonPath('meta.last_page', 3)->assertJsonCount(2, 'data');
        $this->assertSame([$ids[4], $ids[3]], array_column($res->json('data'), 'id'));          // newest first
        $this->assertSame([$ids[0]], array_column($this->getJson("$base?type=program_schedule_confirmed&per_page=2&page=3")->json('data'), 'id'));

        $this->assertSame([$reg->id], array_column($this->getJson("$base?type=program_registration_confirmed")->json('data'), 'id'));
        $this->assertSame(
            ['program_schedule_confirmed', 'program_schedule_updated', 'program_registration_confirmed', 'program_evaluation_invite'],
            array_column($res->json('meta.types'), 'type'),
        );

        $this->getJson("$base?type=password_reset")->assertStatus(422);
    }

    // ── no N+1 ───────────────────────────────────────────────────────────────

    public function test_the_number_of_queries_does_not_grow_with_participants_or_meetings(): void
    {
        $d = $this->seededCourse();
        $course = $d['course'];
        Sanctum::actingAs($d['manager']);

        $count = function (string $endpoint) use ($course): int {
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $this->getJson("/api/admin/programs/{$course->id}/{$endpoint}")->assertOk();
            $n = count(\DB::getQueryLog());
            \DB::disableQueryLog();

            return $n;
        };

        // a baseline that already has one invitation and one ledger row (with none, some queries are skipped on purpose)
        $this->invitation($course, $d['u']['a'], $this->answers(), 'course');
        $this->ledger($course, 'program_schedule_confirmed', 'first@example.test', 'sent');

        $before = [];
        foreach (['overview', 'participants', 'evaluations', 'notifications'] as $e) {
            $before[$e] = $count($e);
        }

        // many more meetings, participants, attempts, attendance, invitations and ledger rows
        foreach (range(4, 9) as $seq) {
            $o = $this->occurrence($course, $seq, '2026-09-0'.($seq - 3).' 17:00:00', '2026-09-0'.($seq - 3).' 19:00:00');
            foreach ($d['u'] as $user) {
                $this->attempt($o, $user);
                $this->attend($o, $user, 'present', $d['manager']);
            }
        }
        foreach (range(1, 15) as $i) {
            $user = $this->user('student');
            $this->register($course, $user);
            $this->invitation($course, $user, $this->answers(), 'course');
            $this->ledger($course, 'program_schedule_confirmed', "n{$i}@example.test", 'sent');
        }

        foreach (['overview', 'participants', 'evaluations', 'notifications'] as $e) {
            $this->assertSame($before[$e], $count($e), "{$e} runs a different number of queries with more data (N+1)");
        }
        $this->assertLessThanOrEqual(25, $before['overview']);
        $this->assertLessThanOrEqual(20, $before['participants']);
    }

    // ── the meeting link never leaks ─────────────────────────────────────────

    public function test_no_endpoint_ever_carries_the_meeting_link(): void
    {
        $d = $this->seededWorkshop();
        $course = $d['course'];
        $this->invitation($course, $d['u']['u1'], $this->answers(['additional_notes' => 'ملاحظة']));
        $log = $this->log('sent');
        $this->ledger($course, 'program_schedule_updated', 'a@example.test', 'queued', ['notification_log_id' => $log->id, 'payload' => ['previous' => ['meeting_url' => self::SECRET_LINK], 'new' => ['join_url' => self::SECRET_LINK, 'starts_at' => 'x']]]);

        Sanctum::actingAs($d['manager']);
        foreach (['overview', 'participants', 'evaluations', 'notifications'] as $endpoint) {
            $body = $this->getJson("/api/admin/programs/{$course->id}/{$endpoint}")->assertOk()->getContent();
            $this->noMeetingLink($body);
        }

        $courseData = $this->seededCourse();
        Sanctum::actingAs($courseData['manager']);
        foreach (['overview', 'participants', 'evaluations', 'notifications'] as $endpoint) {
            $this->noMeetingLink($this->getJson("/api/admin/programs/{$courseData['course']->id}/{$endpoint}")->assertOk()->getContent());
        }
    }
}
