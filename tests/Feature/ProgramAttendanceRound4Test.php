<?php

namespace Tests\Feature;

use App\Mail\ProgramEvaluationInviteMail;
use App\Models\Attendance;
use App\Models\AttendanceLock;
use App\Models\ClassGroup;
use App\Models\ClassGroupStudent;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationResponse;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\ProgramAttendanceService;
use App\Services\ProgramOccurrenceService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Round 4 of the program journey (the binding contract r4-contract.md):
 *   1. a WORKSHOP's accepted «انضم الآن» records the participant present (source emc) once and finally; its sheet is read-only for
 *      everybody (409 WORKSHOP_ATTENDANCE_AUTOMATIC), managers included, and has no approval;
 *   2. a COURSE's join is a reference only; the instructor marks present | absent; a save after the start is the complete, confirmed save;
 *   3. the evaluation: a workshop 30 minutes after its end with no approval; a course once every sheet is confirmed; eligibility is
 *      re-checked when the form is opened and submitted; nothing retroactive.
 */
class ProgramAttendanceRound4Test extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/room/r4';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        // round 8: evaluation sending is off by default (program_journey.evaluations_auto_send); these tests run the real command on purpose
        config(['program_journey.evaluations_auto_send' => true]);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        $this->at('2026-12-10 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function at(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    private function program(string $kind): Course
    {
        $attributes = $kind === 'workshop'
            ? ['program_type' => 'one_session', 'session_format' => 'workshop_single_session']
            : ['program_type' => 'course'];

        return Course::withoutEvents(fn () => Course::factory()->create($attributes + [
            'status' => 'published', 'meeting_link' => self::LINK, 'capacity' => 50, 'registration_open' => true,
        ]));
    }

    private function meeting(Course $course, string $starts, string $ends): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(),
            'sequence' => (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1,
            'starts_at' => $starts, 'ends_at' => $ends, 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ]);
    }

    private function person(string $role = 'student'): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subMonth()]);
    }

    private function enroll(User $user, Course $course): void
    {
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    private function teacherOf(Course $course): User
    {
        $user = $this->person('instructor');
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());

        return $user;
    }

    private function sheet(string $surface, Course $course, ProgramOccurrence $occurrence, string $tail = 'attendance'): string
    {
        return "/api/{$surface}/programs/{$course->id}/occurrences/{$occurrence->id}/{$tail}";
    }

    private function join(User $user, Course $course, ?ProgramOccurrence $occurrence = null): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson($occurrence
            ? "/api/programs/{$course->slug}/sessions/{$occurrence->code}/join"
            : "/api/programs/{$course->slug}/join");
    }

    private function sendEvaluations(): void
    {
        $this->artisan('programs:send-evaluations')->assertSuccessful();
    }

    /** @return array<int, array<string, mixed>> roster rows keyed by user id */
    private function rowsOf(array $roster): array
    {
        return collect($roster['rows'])->filter(fn ($r) => $r['user_id'] !== null)->keyBy('user_id')->all();
    }

    // ── 1. workshop: the accepted join is the attendance ─────────────────────

    public function test_a_workshop_join_records_present_once_the_roster_says_who_did_not_join_and_the_evaluation_needs_no_approval(): void
    {
        $workshop = $this->program('workshop');
        $this->teacherOf($workshop);
        $occ = $this->meeting($workshop, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        $people = collect(range(1, 5))->map(fn () => $this->person());
        $people->each(fn (User $u) => $this->enroll($u, $workshop));
        [$first, $second, $third, $fourth, $absentee] = $people->all();

        // four join inside the window (it opens 10 minutes before the start)
        $this->at('2026-12-10 09:55:00');
        $this->join($first, $workshop)->assertOk()->assertJsonPath('url', self::LINK);
        $this->at('2026-12-10 10:05:00');
        foreach ([$second, $third, $fourth] as $u) {
            $this->join($u, $workshop)->assertOk();
        }

        $rows = ProgramAttendance::query()->where('occurrence_id', $occ->id)->get()->keyBy('user_id');
        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertSame('present', $row->status);
            $this->assertSame(ProgramAttendance::SOURCE_EMC, $row->source);
            $this->assertNull($row->confirmed_by);
        }
        $this->assertSame('2026-12-10 09:55:00', $rows[$first->id]->confirmed_at->clone()->utc()->format('Y-m-d H:i:s'), 'the FIRST accepted join');
        $this->assertSame('2026-12-10 10:05:00', $rows[$second->id]->confirmed_at->clone()->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($rows->get($absentee->id));

        // a second join by the same person changes nothing (the attempt counter alone moves)
        $this->at('2026-12-10 10:40:00');
        $this->join($first, $workshop)->assertOk();
        $again = ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('user_id', $first->id)->firstOrFail();
        $this->assertSame('2026-12-10 09:55:00', $again->confirmed_at->clone()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(4, ProgramAttendance::query()->where('occurrence_id', $occ->id)->count());
        $this->assertSame(2, (int) ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->where('user_id', $first->id)->value('attempts_count'));

        // before the end: «لم ينضم بعد»
        $manager = $this->person('programs_manager');
        Sanctum::actingAs($manager);
        $live = $this->getJson($this->sheet('admin', $workshop, $occ))->assertOk()
            ->assertJsonPath('mode', 'auto')->assertJsonPath('kind', 'workshop')->assertJsonPath('meeting_state', 'live')
            ->assertJsonPath('can_edit', false)->assertJsonPath('can_save', false)
            ->assertJsonPath('summary.present', 4)->assertJsonPath('summary.not_joined', 1)->assertJsonPath('summary.registered', 5)
            ->assertJsonPath('sheet.confirmed', false)->assertJsonPath('sheet.confirmed_at', null)->assertJsonPath('sheet.awaiting_save', false)->json();
        $liveRows = $this->rowsOf($live);
        $this->assertSame(ProgramAttendanceService::STATE_NOT_JOINED_YET, $liveRows[$absentee->id]['state']);
        $this->assertNull($liveRows[$absentee->id]['joined_at']);
        $this->assertNull($liveRows[$absentee->id]['source']);
        $this->assertSame('present', $liveRows[$first->id]['state']);
        $this->assertSame('emc', $liveRows[$first->id]['source']);
        $this->assertSame('2026-12-10T09:55:00Z', $liveRows[$first->id]['joined_at']);

        // after the end: «لم ينضم»
        $this->at('2026-12-10 12:05:00');
        $ended = $this->getJson($this->sheet('admin', $workshop, $occ))->assertOk()->assertJsonPath('meeting_state', 'ended')->json();
        $endedRows = $this->rowsOf($ended);
        $this->assertSame(4, collect($endedRows)->where('state', 'present')->count());
        $this->assertSame(ProgramAttendanceService::STATE_NOT_JOINED, $endedRows[$absentee->id]['state']);
        $this->assertSame(1, $ended['summary']['not_joined']);

        // the evaluation: 30 minutes after the end, to the four, with NO approval of anything
        $this->at('2026-12-10 12:29:00');
        $this->sendEvaluations();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->at('2026-12-10 12:30:00');
        $this->sendEvaluations();
        $this->assertEqualsCanonicalizing([$first->id, $second->id, $third->id, $fourth->id], ProgramEvaluationInvitation::query()->pluck('user_id')->all());
        $this->sendEvaluations();
        $this->assertSame(4, ProgramEvaluationInvitation::query()->count(), 'running it again issues 0');
        $this->assertSame(0, ProgramAttendanceSheet::query()->where('status', ProgramAttendanceSheet::APPROVED)->count());
    }

    public function test_an_existing_present_row_is_never_overwritten_and_a_join_outside_the_window_records_nothing(): void
    {
        $workshop = $this->program('workshop');
        $occ = $this->meeting($workshop, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        [$already, $early] = [$this->person(), $this->person()];
        $this->enroll($already, $workshop);
        $this->enroll($early, $workshop);
        $manager = $this->person('programs_manager');
        ProgramAttendance::query()->create(['occurrence_id' => $occ->id, 'user_id' => $already->id, 'status' => 'present', 'source' => 'sheet', 'confirmed_by' => $manager->id, 'confirmed_at' => now()]);

        // too early: refused, no attendance
        $this->at('2026-12-10 09:45:00');
        $this->join($early, $workshop)->assertStatus(409)->assertJsonPath('code', 'NOT_YET_OPEN');
        $this->assertNull(ProgramAttendance::query()->where('user_id', $early->id)->first());

        $this->at('2026-12-10 10:10:00');
        $this->join($already, $workshop)->assertOk();
        $row = ProgramAttendance::query()->where('user_id', $already->id)->firstOrFail();
        $this->assertSame('sheet', $row->source, 'the existing present row is left as it is');
        $this->assertSame($manager->id, (int) $row->confirmed_by);

        // the write is idempotent on the unique key (a duplicate call inserts nothing)
        $service = app(ProgramAttendanceService::class);
        $service->recordJoinPresence($occ, $early, CarbonImmutable::parse('2026-12-10 10:11:00', 'UTC'));
        $service->recordJoinPresence($occ, $early, CarbonImmutable::parse('2026-12-10 10:20:00', 'UTC'));
        $this->assertSame(1, ProgramAttendance::query()->where('user_id', $early->id)->count());
        $this->assertSame('2026-12-10 10:11:00', ProgramAttendance::query()->where('user_id', $early->id)->firstOrFail()->confirmed_at->clone()->utc()->format('Y-m-d H:i:s'));

        // after the end the join is refused and changes nothing
        $this->at('2026-12-10 12:01:00');
        $late = $this->person();
        $this->enroll($late, $workshop);
        $this->join($late, $workshop)->assertStatus(409)->assertJsonPath('code', 'ENDED');
        $this->assertNull(ProgramAttendance::query()->where('user_id', $late->id)->first());
    }

    // ── 2. workshop: no manual write, no approval, for anybody ───────────────

    public function test_a_workshop_sheet_refuses_every_write_with_409_and_its_instructor_stays_restricted(): void
    {
        $workshop = $this->program('workshop');
        $teacher = $this->teacherOf($workshop);
        $occ = $this->meeting($workshop, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        $student = $this->person();
        $this->enroll($student, $workshop);
        $this->at('2026-12-10 12:10:00');

        foreach (['programs_manager', 'admin'] as $role) {
            Sanctum::actingAs($this->person($role));
            $this->putJson($this->sheet('admin', $workshop, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'present']]])
                ->assertStatus(409)->assertJsonPath('code', ProgramAttendanceService::WORKSHOP_ATTENDANCE_AUTOMATIC)
                ->assertJsonPath('message', ProgramAttendanceService::WORKSHOP_ATTENDANCE_AUTOMATIC_AR);
            $this->postJson($this->sheet('admin', $workshop, $occ, 'attendance/approve'))
                ->assertStatus(409)->assertJsonPath('code', ProgramAttendanceService::WORKSHOP_ATTENDANCE_AUTOMATIC);
            $this->getJson($this->sheet('admin', $workshop, $occ))->assertOk()
                ->assertJsonPath('mode', 'auto')->assertJsonPath('can_edit', false)->assertJsonPath('can_save', false);
        }

        Sanctum::actingAs($teacher);
        $this->getJson($this->sheet('instructor', $workshop, $occ))->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->putJson($this->sheet('instructor', $workshop, $occ), ['rows' => [['user_id' => $student->id, 'status' => 'present']]])
            ->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->postJson($this->sheet('instructor', $workshop, $occ, 'attendance/approve'))->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');

        $this->assertSame(0, ProgramAttendance::query()->count());
        $this->assertSame(0, ProgramAttendanceSheet::query()->where('status', ProgramAttendanceSheet::APPROVED)->count());
    }

    // ── 3. course: join = reference, the instructor's complete save confirms ──

    public function test_a_course_join_is_a_reference_the_confirmed_save_must_be_complete_and_the_evaluation_waits_for_every_sheet(): void
    {
        $course = $this->program('course');
        $teacher = $this->teacherOf($course);
        $m1 = $this->meeting($course, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        $m2 = $this->meeting($course, '2026-12-10 14:00:00', '2026-12-10 16:00:00');
        [$present, $absent] = [$this->person(), $this->person()];
        $this->enroll($present, $course);
        $this->enroll($absent, $course);

        // the participant presses «انضمام»: an attempt, never attendance
        $this->at('2026-12-10 09:55:00');
        $this->join($present, $course, $m1)->assertOk()->assertJsonPath('url', self::LINK);
        $this->assertSame(1, ProgramJoinAttempt::query()->where('occurrence_id', $m1->id)->count());
        $this->assertSame(0, ProgramAttendance::query()->count(), 'a course join is a reference only');

        // a save before the start is a draft (partial is fine)
        Sanctum::actingAs($teacher);
        $this->putJson($this->sheet('instructor', $course, $m1), ['rows' => [['user_id' => $present->id, 'status' => 'present']]])->assertOk()
            ->assertJsonPath('mode', 'manual')->assertJsonPath('kind', 'course')->assertJsonPath('meeting_state', 'upcoming')
            ->assertJsonPath('sheet.status', 'draft')->assertJsonPath('sheet.confirmed', false)->assertJsonPath('sheet.awaiting_save', false)
            ->assertJsonPath('can_edit', true)->assertJsonPath('summary.unmarked', 1);

        // after the start: a save missing a registered participant is refused, nothing written
        $this->at('2026-12-10 10:30:00');
        $this->getJson($this->sheet('instructor', $course, $m1))->assertOk()->assertJsonPath('sheet.awaiting_save', true)->assertJsonPath('meeting_state', 'live');
        $this->putJson($this->sheet('instructor', $course, $m1), ['rows' => [['user_id' => $present->id, 'status' => 'present']]])
            ->assertStatus(422)->assertJsonPath('code', 'INCOMPLETE_SHEET')->assertJsonPath('missing_user_ids', [$absent->id]);
        $this->postJson($this->sheet('instructor', $course, $m1, 'attendance/approve'))->assertStatus(422)->assertJsonPath('code', 'INCOMPLETE_SHEET');
        // only present | absent on this path
        $this->putJson($this->sheet('instructor', $course, $m1), ['rows' => [['user_id' => $present->id, 'status' => 'present'], ['user_id' => $absent->id, 'status' => 'late']]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATUS');
        $this->assertSame('draft', ProgramAttendanceSheet::query()->where('occurrence_id', $m1->id)->value('status'));

        // the complete save confirms the sheet
        $body = $this->putJson($this->sheet('instructor', $course, $m1), ['rows' => [['user_id' => $present->id, 'status' => 'present'], ['user_id' => $absent->id, 'status' => 'absent']]])
            ->assertOk()->assertJsonPath('sheet.status', 'approved')->assertJsonPath('sheet.confirmed', true)
            ->assertJsonPath('sheet.confirmed_by.id', $teacher->id)->assertJsonPath('sheet.confirmed_at', '2026-12-10T10:30:00Z')
            ->assertJsonPath('sheet.awaiting_save', false)->assertJsonPath('can_edit', false)
            ->assertJsonPath('summary.present', 1)->assertJsonPath('summary.absent', 1)->assertJsonPath('summary.unmarked', 0)->json();
        $this->assertSame('absent', $this->rowsOf($body)[$absent->id]['state']);
        foreach (ProgramAttendance::query()->where('occurrence_id', $m1->id)->get() as $row) {
            $this->assertSame($teacher->id, (int) $row->confirmed_by);
            $this->assertSame('2026-12-10 10:30:00', $row->confirmed_at->clone()->utc()->format('Y-m-d H:i:s'));
        }
        $this->putJson($this->sheet('instructor', $course, $m1), ['rows' => [['user_id' => $absent->id, 'status' => 'present']]])->assertStatus(423);

        // the last meeting ended 30 minutes ago but its sheet is pending: nothing goes out
        $this->at('2026-12-10 16:30:00');
        $this->getJson($this->sheet('instructor', $course, $m2))->assertOk()->assertJsonPath('sheet.awaiting_save', true)->assertJsonPath('meeting_state', 'ended');
        $this->sendEvaluations();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'a pending sheet holds the evaluation back');

        // a late confirmation: the next run sends, to the participant present in at least one meeting only
        $this->at('2026-12-10 16:45:00');
        Sanctum::actingAs($teacher);
        $this->putJson($this->sheet('instructor', $course, $m2), ['rows' => [['user_id' => $present->id, 'status' => 'present'], ['user_id' => $absent->id, 'status' => 'absent']]])
            ->assertOk()->assertJsonPath('sheet.confirmed', true);
        $this->sendEvaluations();
        $this->sendEvaluations();
        $this->assertSame([$present->id], ProgramEvaluationInvitation::query()->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    // ── 4. evaluation eligibility, re-checked on the form ────────────────────

    /** r5 (4): a correction after the notice flips the eligibility, and the notice already sent stays exactly as it was, with no new one. */
    public function test_an_invitee_who_no_longer_qualifies_sees_not_eligible_and_cannot_submit_and_the_earlier_notice_stays_as_sent(): void
    {
        Mail::fake();
        $course = $this->program('course');
        $this->teacherOf($course);
        $occ = $this->meeting($course, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        $person = $this->person();
        $this->enroll($person, $course);
        $manager = $this->person('programs_manager');

        $this->at('2026-12-10 11:00:00');
        Sanctum::actingAs($manager);
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $person->id, 'status' => 'present']]])->assertOk()->assertJsonPath('sheet.confirmed', true);
        $this->at('2026-12-10 12:30:00');
        $this->sendEvaluations();
        $this->assertSame(1, ProgramEvaluationInvitation::query()->count());
        $mail = Mail::sent(ProgramEvaluationInviteMail::class)->first();
        $this->assertNotNull($mail);
        preg_match('#\#t=([A-Za-z0-9]{48})$#', $mail->evaluateUrl, $m);
        $token = $m[1];
        // round 6 (on purpose): the evaluation link works only for its signed-in invitee
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($person);
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertOk()->assertJsonPath('state', 'open');

        // the «تم تسجيل حضورك» notice went out once, at the confirmation: snapshot every notice row of this person
        $notices = fn () => [
            \Illuminate\Support\Facades\DB::table('platform_notifications')->where('user_id', $person->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            \Illuminate\Support\Facades\DB::table('program_notifications')->where('recipient_user_id', $person->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
        $before = $notices();
        $this->assertCount(1, collect($before[0])->where('type', 'attendance_marked'), 'one attendance notice was sent');

        // a manager corrects the confirmed sheet: the person was absent after all
        Sanctum::actingAs($manager);
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $person->id, 'status' => 'absent']]])->assertOk();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($person);

        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertOk()
            ->assertJsonPath('state', 'not_eligible')->assertJsonPath('code', 'NOT_ELIGIBLE')->assertJsonPath('questions', []);
        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => ['overall_rating' => 5]])
            ->assertStatus(403)->assertJsonPath('code', 'NOT_ELIGIBLE')->assertJsonPath('state', 'not_eligible');
        $this->assertSame(0, ProgramEvaluationResponse::query()->count());
        $this->assertNull(ProgramEvaluationInvitation::query()->value('answered_at'));

        // the earlier notice is history: still there, unchanged, and the correction sent nothing new
        $this->assertSame($before, $notices());
    }

    /**
     * r5 (1): an accepted EMC join upgrades an earlier absent row to present / emc and the previous state is kept in the audit log (the
     * row's notes untouched); the upgraded participant of the LIVE workshop is invited once after end + 30; an ended old workshop with
     * absent rows and no new join is never evaluated.
     */
    public function test_a_join_upgrade_keeps_the_previous_state_and_only_the_live_workshop_is_evaluated_once(): void
    {
        Mail::fake();
        $manager = $this->person('programs_manager');

        // an old workshop that ended live yesterday, its participant marked absent by hand, nobody joined through EMC
        $this->at('2026-12-09 07:00:00');
        $old = $this->program('workshop');
        $oldOcc = $this->meeting($old, '2026-12-09 08:00:00', '2026-12-09 09:00:00');
        $oldPerson = $this->person();
        $this->enroll($oldPerson, $old);
        ProgramAttendance::query()->create(['occurrence_id' => $oldOcc->id, 'user_id' => $oldPerson->id, 'status' => 'absent', 'source' => 'sheet', 'confirmed_by' => $manager->id, 'confirmed_at' => now()]);
        $this->at('2026-12-09 09:30:00');
        $this->sendEvaluations();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());

        // today's workshop: the participant was marked absent (with a note) before his accepted join
        $this->at('2026-12-10 09:00:00');
        $workshop = $this->program('workshop');
        $occ = $this->meeting($workshop, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        $person = $this->person();
        $this->enroll($person, $workshop);
        $row = ProgramAttendance::query()->create([
            'occurrence_id' => $occ->id, 'user_id' => $person->id, 'status' => 'absent', 'source' => 'sheet',
            'confirmed_by' => $manager->id, 'confirmed_at' => '2026-12-10 08:30:00', 'notes' => 'ملاحظة سابقة',
        ]);

        $this->at('2026-12-10 10:05:00');
        $this->join($person, $workshop)->assertOk();
        $row->refresh();
        $this->assertSame(['present', 'emc', null, '2026-12-10 10:05:00', 'ملاحظة سابقة'],
            [$row->status, $row->source, $row->confirmed_by, $row->confirmed_at->clone()->utc()->format('Y-m-d H:i:s'), $row->notes]);

        $audit = \App\Models\AuditLog::query()->where('entity_type', 'ProgramAttendance')->where('entity_id', $row->id)->get();
        $this->assertCount(1, $audit, 'one history entry for the upgrade');
        $entry = $audit->first();
        $this->assertSame('UPDATE', $entry->action);
        $this->assertSame($person->id, (int) $entry->user_id, 'changed by the participant\'s own join');
        $old_values = $entry->old_values;
        $this->assertSame(['absent', 'sheet', $manager->id, '2026-12-10 08:30:00', 'ملاحظة سابقة'],
            [$old_values['status'], $old_values['source'], $old_values['confirmed_by'], $old_values['confirmed_at'], $old_values['notes']]);
        $this->assertSame(['present', 'emc'], [$entry->new_values['status'], $entry->new_values['source']]);
        $this->assertSame('emc_join_upgrade', $entry->metadata['reason']);
        $this->assertSame($occ->id, $entry->metadata['occurrence_id']);

        // a second join changes nothing and writes no second history entry
        $this->join($person, $workshop)->assertOk();
        $this->assertSame(1, \App\Models\AuditLog::query()->where('entity_type', 'ProgramAttendance')->count());

        // the evaluation: nothing before end + 30, then the upgraded participant once; never the old workshop
        $this->at('2026-12-10 12:29:00');
        $this->sendEvaluations();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->at('2026-12-10 12:30:00');
        $this->sendEvaluations();
        $this->sendEvaluations();
        $this->assertSame([[$workshop->id, $person->id]], ProgramEvaluationInvitation::query()->get(['course_id', 'user_id'])->map(fn ($i) => [(int) $i->course_id, (int) $i->user_id])->all());
        $this->assertSame(0, ProgramEvaluationInvitation::query()->where('course_id', $old->id)->count(), 'the ended old workshop is never evaluated');
    }

    /** r5 review: a hand-set absent row only in the LEGACY table: the join's history entry carries it, and the legacy notes stay. */
    public function test_a_join_over_a_legacy_only_absent_row_audits_the_legacy_state_and_keeps_the_legacy_notes(): void
    {
        $workshop = $this->program('workshop');
        [$session, $occ] = $this->linkedMeeting($workshop, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        $person = $this->person();
        $this->enroll($person, $workshop);
        $legacy = Attendance::query()->create(['course_session_id' => $session->id, 'user_id' => $person->id, 'status' => 'excused', 'notes' => 'ملاحظة المدرب']);
        $this->assertSame(0, ProgramAttendance::query()->count());

        $this->at('2026-12-10 10:05:00');
        $this->join($person, $workshop)->assertOk();
        $this->at('2026-12-10 10:07:00');
        $this->join($person, $workshop)->assertOk();   // a second join changes nothing

        $row = ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('user_id', $person->id)->firstOrFail();
        $this->assertSame(['present', 'emc'], [$row->status, $row->source]);

        $audit = \App\Models\AuditLog::query()->where('entity_type', 'ProgramAttendance')->get();
        $this->assertCount(1, $audit);
        $entry = $audit->first();
        $this->assertSame($row->id, (int) $entry->entity_id);
        $this->assertSame(['excused', 'legacy', null, 'ملاحظة المدرب'],
            [$entry->old_values['status'], $entry->old_values['source'], $entry->old_values['confirmed_by'], $entry->old_values['notes']]);
        $this->assertSame('emc_join_upgrade', $entry->metadata['reason']);
        $this->assertSame(['excused', 'ملاحظة المدرب'], [$entry->metadata['legacy_before']['status'], $entry->metadata['legacy_before']['notes']]);

        // the legacy row: present, its notes untouched, checked in at the FIRST accepted join
        $legacy->refresh();
        $this->assertSame('present', $legacy->status);
        $this->assertSame('ملاحظة المدرب', $legacy->notes);
        $this->assertSame('2026-12-10 10:05:00', \Carbon\Carbon::parse($legacy->checked_in_at)->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, Attendance::query()->where('course_session_id', $session->id)->count());
    }

    public function test_a_backfilled_past_workshop_sends_no_invitation(): void
    {
        $this->at('2026-12-12 09:00:00');
        $workshop = $this->program('workshop');
        // recorded after it ended (a backfill), with somebody present
        $occ = $this->meeting($workshop, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        $person = $this->person();
        $this->enroll($person, $workshop);
        ProgramAttendance::query()->create(['occurrence_id' => $occ->id, 'user_id' => $person->id, 'status' => 'present', 'source' => 'emc', 'confirmed_at' => '2026-12-10 10:01:00']);

        $this->sendEvaluations();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'no retroactive invitation');
    }

    // ── r4 review fixes ──────────────────────────────────────────────────────

    /** A course meeting linked to a curriculum session (the legacy screen / legacy rows reach it through course_session_id). */
    private function linkedMeeting(Course $course, string $starts, string $ends, ?int $classGroupId = null): array
    {
        $session = CourseSession::query()->create([
            'course_id' => $course->id, 'title' => 'لقاء المنهج', 'status' => 'scheduled', 'start_at' => $starts, 'end_at' => $ends,
            'class_group_id' => $classGroupId,
        ]);
        $occ = $this->meeting($course, $starts, $ends);
        $occ->forceFill(['course_session_id' => $session->id])->save();

        return [$session, $occ->refresh()];
    }

    /** M1: an administrator previewing a participant (impersonation token) never joins on his behalf: 403, no attempt, no presence. */
    public function test_a_join_during_impersonation_is_refused_and_records_nothing(): void
    {
        $workshop = $this->program('workshop');
        $occ = $this->meeting($workshop, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        $participant = $this->person();
        $this->enroll($participant, $workshop);
        $admin = $this->person('super_admin');
        $this->at('2026-12-10 10:05:00');

        // the impersonation TOKEN (via-impersonation ability + its impersonation_started log)
        $token = $participant->createToken('impersonation-by-'.$admin->id, ['via-impersonation'], now()->addMinutes(30));
        SecurityLog::query()->create([
            'actor_id' => $admin->id, 'event' => 'impersonation_started', 'target_user_id' => $participant->id,
            'sanctum_token_id' => $token->accessToken->id, 'metadata' => [], 'ip_address' => '127.0.0.1', 'user_agent' => 'test',
        ]);
        $this->withToken($token->plainTextToken)->postJson("/api/programs/{$workshop->slug}/join")
            ->assertForbidden()->assertJsonPath('code', 'IMPERSONATION_READ_ONLY')->assertJsonMissingPath('url');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
        $this->assertSame(0, ProgramAttendance::query()->count());

        // an impersonation-ability token WITHOUT its impersonation_started log row is refused all the same
        $bare = $participant->createToken('impersonation-no-log', ['via-impersonation'], now()->addMinutes(30));
        $this->app['auth']->forgetGuards();
        $this->withToken($bare->plainTextToken)->postJson("/api/programs/{$workshop->slug}/join")
            ->assertForbidden()->assertJsonPath('code', 'IMPERSONATION_READ_ONLY');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
        $this->assertSame(0, ProgramAttendance::query()->count());

        // the impersonation SESSION (emc_impersonator_id in the stateful session)
        $this->withoutToken();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($participant);
        $this->withSession(['emc_impersonator_id' => $admin->id, 'emc_impersonation_expires_at' => now()->addMinutes(30)->timestamp])
            ->withHeaders(['Referer' => 'http://localhost/', 'Origin' => 'http://localhost'])
            ->postJson("/api/programs/{$workshop->slug}/sessions/{$occ->code}/join")
            ->assertForbidden()->assertJsonPath('code', 'IMPERSONATION_READ_ONLY');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
        $this->assertSame(0, ProgramAttendance::query()->count());

        // the participant himself still joins
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->join($participant, $workshop)->assertOk()->assertJsonPath('url', self::LINK);
        $this->assertSame('emc', ProgramAttendance::query()->where('user_id', $participant->id)->value('source'));
    }

    /** L4: a row the accepted join recorded (source emc) is final: a sheet save that touches it is 409 ATTENDANCE_FROM_EMC, nothing written. */
    public function test_a_sheet_save_never_overwrites_an_emc_row(): void
    {
        $course = $this->program('course');
        $occ = $this->meeting($course, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        [$joined, $other] = [$this->person(), $this->person()];
        $this->enroll($joined, $course);
        $this->enroll($other, $course);
        ProgramAttendance::query()->create(['occurrence_id' => $occ->id, 'user_id' => $joined->id, 'status' => 'present', 'source' => 'emc', 'confirmed_at' => now()]);

        Sanctum::actingAs($this->person('programs_manager'));
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $joined->id, 'status' => 'absent'], ['user_id' => $other->id, 'status' => 'absent']]])
            ->assertStatus(409)->assertJsonPath('code', 'ATTENDANCE_FROM_EMC')->assertJsonPath('user_ids', [$joined->id]);
        $this->assertSame('present', ProgramAttendance::query()->where('user_id', $joined->id)->value('status'));
        $this->assertNull(ProgramAttendance::query()->where('user_id', $other->id)->first(), 'the whole save is refused');

        // a save that leaves the EMC row alone goes through
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $other->id, 'status' => 'absent']]])->assertOk();
    }

    /** L5: a class-scoped meeting marks / requires only the active members of that class who are registered. */
    public function test_a_class_scoped_meeting_marks_and_requires_only_its_active_class_members(): void
    {
        $course = $this->program('course');
        $teacher = $this->teacherOf($course);
        [$a, $b, $outsider, $removed] = [$this->person(), $this->person(), $this->person(), $this->person()];
        foreach ([$a, $b, $outsider, $removed] as $u) {
            $this->enroll($u, $course);
        }
        $group = ClassGroup::create(['course_id' => $course->id, 'instructor_id' => $course->refresh()->instructor_id, 'level_code' => 'B1', 'name' => 'B1', 'capacity' => 10, 'status' => 'active']);
        ClassGroupStudent::create(['class_group_id' => $group->id, 'user_id' => $a->id, 'status' => 'assigned', 'assigned_at' => now()]);
        ClassGroupStudent::create(['class_group_id' => $group->id, 'user_id' => $b->id, 'status' => 'assigned', 'assigned_at' => now()]);
        ClassGroupStudent::create(['class_group_id' => $group->id, 'user_id' => $removed->id, 'status' => 'removed', 'assigned_at' => now()]);
        [, $occ] = $this->linkedMeeting($course, '2026-12-10 10:00:00', '2026-12-10 12:00:00', $group->id);

        $this->at('2026-12-10 10:30:00');
        Sanctum::actingAs($this->person('programs_manager'));
        $this->getJson($this->sheet('admin', $course, $occ))->assertOk()->assertJsonPath('summary.unmarked', 2);

        // somebody outside the class (registered in the course, or a removed member) cannot be marked on this meeting
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $a->id, 'status' => 'present'], ['user_id' => $outsider->id, 'status' => 'absent']]])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_REGISTERED')->assertJsonPath('invalid_user_ids', [$outsider->id]);
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $removed->id, 'status' => 'absent']]])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_REGISTERED');

        // the class's two active members are the complete sheet
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $a->id, 'status' => 'present']]])
            ->assertStatus(422)->assertJsonPath('code', 'INCOMPLETE_SHEET')->assertJsonPath('missing_user_ids', [$b->id]);
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $a->id, 'status' => 'present'], ['user_id' => $b->id, 'status' => 'absent']]])
            ->assertOk()->assertJsonPath('sheet.confirmed', true)->assertJsonPath('summary.unmarked', 0);
    }

    /** B1: a meeting that only has legacy rows: the first new-path write copies them (source legacy), so a one-row save keeps the others. */
    public function test_a_one_row_save_on_a_legacy_only_meeting_keeps_the_other_legacy_rows(): void
    {
        $course = $this->program('course');
        [$x, $y, $z, $stranger] = [$this->person(), $this->person(), $this->person(), $this->person()];
        foreach ([$x, $y, $z] as $u) {
            $this->enroll($u, $course);
        }
        [$session, $occ] = $this->linkedMeeting($course, '2026-12-10 10:00:00', '2026-12-10 12:00:00');
        // $stranger is NOT registered: his legacy row must never become a program row
        foreach ([[$x, 'present'], [$y, 'absent'], [$z, 'present'], [$stranger, 'present']] as [$u, $status]) {
            Attendance::query()->create(['course_session_id' => $session->id, 'user_id' => $u->id, 'status' => $status, 'checked_in_at' => '2026-12-10 10:05:00']);
        }
        $this->assertSame(0, ProgramAttendance::query()->count());
        Sanctum::actingAs($this->person('programs_manager'));
        $before = $this->getJson($this->sheet('admin', $course, $occ))->assertOk()->json();
        $this->assertTrue($this->rowsOf($before)[$x->id]['markable']);
        $this->assertFalse($this->rowsOf($before)[$stranger->id]['markable'], 'shown (legacy read) but not markable');
        $this->assertTrue($this->rowsOf($before)[$stranger->id]['is_registered'] === false);

        $this->at('2026-12-10 13:00:00');
        $manager = $this->person('programs_manager');
        Sanctum::actingAs($manager);
        $this->putJson($this->sheet('admin', $course, $occ), ['rows' => [['user_id' => $y->id, 'status' => 'present']]])
            ->assertOk()->assertJsonPath('sheet.confirmed', true)->assertJsonPath('summary.present', 3)->assertJsonPath('summary.unmarked', 0);

        $rows = ProgramAttendance::query()->where('occurrence_id', $occ->id)->get()->keyBy('user_id');
        $this->assertCount(3, $rows);
        $this->assertSame(['present', 'legacy'], [$rows[$x->id]->status, $rows[$x->id]->source]);
        $this->assertSame(['present', 'legacy'], [$rows[$z->id]->status, $rows[$z->id]->source]);
        $this->assertNull($rows[$x->id]->confirmed_by);
        $this->assertSame(['present', 'sheet', $manager->id], [$rows[$y->id]->status, $rows[$y->id]->source, (int) $rows[$y->id]->confirmed_by]);
        $this->assertFalse($rows->has($stranger->id), 'a legacy row of somebody not registered is never imported');
        $this->assertSame(4, Attendance::query()->where('course_session_id', $session->id)->count(), 'the legacy rows stay in place');
        $this->assertSame('present', Attendance::query()->where('course_session_id', $session->id)->where('user_id', $y->id)->value('status'));

        // the meeting ended and its sheet is confirmed: the evaluation goes to the registered participants present, never to $stranger
        $this->sendEvaluations();
        $invited = ProgramEvaluationInvitation::query()->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertNotContains($stranger->id, $invited);
        $this->assertSame(collect([$x->id, $y->id, $z->id])->sort()->values()->all(), $invited);
    }

    /** M3: the old attendance screen on a journey COURSE meeting follows the new sheet: present | absent, complete after the start. */
    public function test_the_old_screen_on_a_journey_course_meeting_requires_a_complete_present_or_absent_save_after_the_start(): void
    {
        $course = $this->program('course');
        [$p, $q] = [$this->person(), $this->person()];
        $this->enroll($p, $course);
        $this->enroll($q, $course);
        [$session, $occ] = $this->linkedMeeting($course, '2026-12-10 10:00:00', '2026-12-10 12:00:00');

        $this->at('2026-12-10 10:30:00');
        Sanctum::actingAs($this->person('admin'));
        $this->putJson("/api/admin/attendance/{$session->id}", ['attendances' => [['user_id' => $p->id, 'status' => 'late'], ['user_id' => $q->id, 'status' => 'absent']]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATUS');
        $this->putJson("/api/admin/attendance/{$session->id}", ['attendances' => [['user_id' => $p->id, 'status' => 'present']]])
            ->assertStatus(422)->assertJsonPath('code', 'INCOMPLETE_SHEET')->assertJsonPath('missing_user_ids', [$q->id]);
        $this->assertSame(0, AttendanceLock::query()->where('course_session_id', $session->id)->count(), 'a refused save creates no lock');
        $this->assertSame(0, ProgramAttendance::query()->count());
        $this->assertSame(0, Attendance::query()->where('course_session_id', $session->id)->count());

        $this->putJson("/api/admin/attendance/{$session->id}", ['attendances' => [['user_id' => $p->id, 'status' => 'present'], ['user_id' => $q->id, 'status' => 'absent']]])
            ->assertOk();
        $this->assertSame(ProgramAttendanceSheet::APPROVED, ProgramAttendanceSheet::query()->where('occurrence_id', $occ->id)->value('status'));
        $this->assertSame(1, AttendanceLock::query()->where('course_session_id', $session->id)->count());
    }
}
