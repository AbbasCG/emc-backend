<?php

namespace Tests\Feature;

use App\Mail\ProgramEvaluationInviteMail;
use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationResponse;
use App\Models\ProgramEvaluationTemplate;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\User;
use App\Services\ProgramEvaluationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The post-program evaluation: WHEN the invitation goes out (re-evaluated from the current data), WHO gets it, that it is sent once,
 * and the public form (inspect / submit) that answers it.
 */
class ProgramEvaluationTest extends TestCase
{
    use RefreshDatabase;

    private const END = '2026-12-10 12:00:00';   // UTC

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Carbon::setTestNow(Carbon::parse(self::END, 'UTC')->addHour());   // default: long after the meeting
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function workshop(array $over = []): Course
    {
        return Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'workshop', 'session_format' => 'ورشة / لقاء واحد', 'title' => 'ورشة التقييم',
        ], $over));
    }

    private function course(array $over = []): Course
    {
        return Course::factory()->create(array_merge(['status' => 'published', 'program_type' => 'course', 'title' => 'دورة التقييم'], $over));
    }

    private function meeting(Course $course, int $sequence, string $endsAt = self::END, string $status = 'scheduled'): ProgramOccurrence
    {
        $end = Carbon::parse($endsAt, 'UTC');

        return ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => Str::lower(Str::random(10)), 'sequence' => $sequence,
            'starts_at' => $end->clone()->subHours(2), 'ends_at' => $end, 'schedule_timezone' => 'Europe/Amsterdam',
            'status' => $status, 'revision' => 0,
        ]);
    }

    private function attend(ProgramOccurrence $occurrence, User $user, string $status = 'present'): void
    {
        ProgramAttendance::query()->create([
            'occurrence_id' => $occurrence->id, 'user_id' => $user->id, 'status' => $status,
            'source' => 'sheet', 'confirmed_at' => now(),
        ]);
    }

    private function approve(ProgramOccurrence $occurrence): void
    {
        ProgramAttendanceSheet::query()->updateOrCreate(
            ['occurrence_id' => $occurrence->id],
            ['status' => 'approved', 'approved_at' => now()],
        );
    }

    private function user(): User
    {
        return User::factory()->create(['email_verified_at' => now()->subDay(), 'is_active' => true]);
    }

    private function evalMails(): int
    {
        return ProgramNotification::query()->where('type', 'program_evaluation_invite')->count();
    }

    private function sweep(): array
    {
        return app(ProgramEvaluationService::class)->run();
    }

    /** A finished, approved workshop with one present participant. @return array{0: Course, 1: ProgramOccurrence, 2: User} */
    private function readyWorkshop(): array
    {
        $course = $this->workshop();
        $o      = $this->meeting($course, 1);
        $u      = $this->user();
        $this->attend($o, $u);
        $this->approve($o);

        return [$course, $o, $u];
    }

    // ── workshop timing ──────────────────────────────────────────────────────

    public function test_nothing_is_sent_29_minutes_after_the_workshop_ends_and_the_invitation_goes_out_at_30(): void
    {
        [$course, , $u] = $this->readyWorkshop();

        Carbon::setTestNow(Carbon::parse(self::END, 'UTC')->addMinutes(29));
        $this->sweep();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->assertSame(0, $this->evalMails());

        Carbon::setTestNow(Carbon::parse(self::END, 'UTC')->addMinutes(30));
        $this->sweep();
        $this->assertSame(1, ProgramEvaluationInvitation::query()->where(['course_id' => $course->id, 'user_id' => $u->id])->count());
        $this->assertSame(1, $this->evalMails());
        $this->assertSame(1, NotificationLog::query()->where('type', 'program_evaluation_invite')->where('recipient', $u->email)->count());
    }

    public function test_an_approval_that_arrives_late_sends_the_invitation_when_it_completes(): void
    {
        $course = $this->workshop();
        $o      = $this->meeting($course, 1);
        $u      = $this->user();
        $this->attend($o, $u);

        Carbon::setTestNow(Carbon::parse(self::END, 'UTC')->addHours(5));
        $this->sweep();
        $this->assertSame(0, $this->evalMails(), 'sheet still a draft');

        ProgramAttendanceSheet::query()->create(['occurrence_id' => $o->id, 'status' => 'draft']);
        $this->sweep();
        $this->assertSame(0, $this->evalMails(), 'a draft sheet is not an approval');

        $this->approve($o);
        $this->sweep();
        $this->assertSame(1, $this->evalMails());
        $this->assertSame($u->id, ProgramNotification::query()->where('type', 'program_evaluation_invite')->value('recipient_user_id'));
    }

    public function test_a_workshop_postponed_after_its_sheet_was_approved_sends_nothing_until_the_new_time_has_passed(): void
    {
        [, $o] = $this->readyWorkshop();

        // the schedule moved to the future AFTER the approval: the eligibility is re-read from the current schedule
        $o->forceFill(['starts_at' => now()->addDays(7), 'ends_at' => now()->addDays(7)->addHours(2), 'revision' => 1])->save();
        $this->sweep();
        $this->assertSame(0, $this->evalMails());

        Carbon::setTestNow(now()->addDays(7)->addHours(3));
        $this->sweep();
        $this->assertSame(1, $this->evalMails());
    }

    public function test_cancelled_unpublished_archived_and_deleted_programs_get_nothing(): void
    {
        [$course, $o] = $this->readyWorkshop();

        $o->forceFill(['status' => 'cancelled'])->save();
        $this->sweep();
        $this->assertSame(0, $this->evalMails(), 'cancelled meeting');
        $o->forceFill(['status' => 'scheduled'])->save();

        foreach (['draft', 'archived'] as $status) {
            $course->forceFill(['status' => $status])->save();
            $this->sweep();
            $this->assertSame(0, $this->evalMails(), "status {$status}");
        }

        $course->forceFill(['status' => 'published'])->save();
        $course->delete();
        $this->sweep();
        $this->assertSame(0, $this->evalMails(), 'deleted program');
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
    }

    // ── who is invited ───────────────────────────────────────────────────────

    public function test_a_workshop_invites_only_participants_confirmed_present_or_late(): void
    {
        $course = $this->workshop();
        $o      = $this->meeting($course, 1);
        [$present, $late, $absent, $excused, $triedOnly, $stranger] = [$this->user(), $this->user(), $this->user(), $this->user(), $this->user(), $this->user()];
        $this->attend($o, $present, 'present');
        $this->attend($o, $late, 'late');
        $this->attend($o, $absent, 'absent');
        $this->attend($o, $excused, 'excused');
        ProgramJoinAttempt::query()->create(['occurrence_id' => $o->id, 'user_id' => $triedOnly->id, 'first_attempt_at' => now(), 'last_attempt_at' => now(), 'attempts_count' => 3]);
        $this->approve($o);

        $this->sweep();

        $invited = ProgramEvaluationInvitation::query()->pluck('user_id')->sort()->values()->all();
        $this->assertSame(collect([$present->id, $late->id])->sort()->values()->all(), $invited);
        $this->assertNotContains($absent->id, $invited);
        $this->assertNotContains($excused->id, $invited);
        $this->assertNotContains($triedOnly->id, $invited);
        $this->assertNotContains($stranger->id, $invited);
        $this->assertSame(2, $this->evalMails());
    }

    // ── course ───────────────────────────────────────────────────────────────

    public function test_a_course_waits_for_its_last_meeting_and_for_every_sheet_then_sends_once_to_anyone_present_in_one_meeting(): void
    {
        $course = $this->course();
        $m1 = $this->meeting($course, 1, '2026-12-01 12:00:00');
        $m2 = $this->meeting($course, 2, '2026-12-08 12:00:00');
        $m3 = $this->meeting($course, 3, '2026-12-15 12:00:00');
        [$a, $b, $c, $d] = [$this->user(), $this->user(), $this->user(), $this->user()];
        $this->attend($m1, $a);            // only the first meeting
        $this->attend($m2, $b, 'late');    // only the second
        $this->attend($m3, $c);            // only the last
        $this->attend($m1, $d, 'absent');  // never present
        $this->attend($m2, $d, 'excused');
        $this->approve($m1);
        $this->approve($m2);

        // between meetings: the first two sheets are approved and ended long ago, the last meeting has not happened
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->sweep();
        $this->assertSame(0, $this->evalMails(), 'never between meetings of a course');

        // after the last meeting, but its sheet is not approved yet
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:30:00', 'UTC'));
        $this->sweep();
        $this->assertSame(0, $this->evalMails(), 'the last sheet is not approved');

        $this->approve($m3);
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:29:00', 'UTC'));
        $this->sweep();
        $this->assertSame(0, $this->evalMails(), '29 minutes after the LAST meeting');

        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00:00', 'UTC'));
        $this->sweep();
        $this->sweep();
        $invited = ProgramEvaluationInvitation::query()->pluck('user_id')->sort()->values()->all();
        $this->assertSame(collect([$a->id, $b->id, $c->id])->sort()->values()->all(), $invited, 'present in at least one meeting');
        $this->assertSame(3, $this->evalMails(), 'once per participant');
    }

    public function test_a_cancelled_meeting_does_not_hold_back_a_course_and_its_attendance_does_not_count(): void
    {
        $course = $this->course();
        $m1 = $this->meeting($course, 1, '2026-12-01 12:00:00');
        $m2 = $this->meeting($course, 2, '2026-12-08 12:00:00', 'cancelled');
        $a = $this->user();
        $ghost = $this->user();
        $this->attend($m1, $a);
        $this->attend($m2, $ghost);   // a row left on a cancelled meeting
        $this->approve($m1);          // no sheet for the cancelled one

        $this->sweep();

        $this->assertSame([$a->id], ProgramEvaluationInvitation::query()->pluck('user_id')->all());
    }

    // ── exactly once ─────────────────────────────────────────────────────────

    public function test_running_twice_or_issuing_again_creates_one_invitation_and_one_mail_per_participant(): void
    {
        [$course, , $u] = $this->readyWorkshop();

        $first  = $this->sweep();
        $second = $this->sweep();

        $this->assertSame(1, $first['sent']);
        $this->assertSame(0, $second['sent']);
        $this->assertSame(1, ProgramEvaluationInvitation::query()->count());
        $this->assertSame(1, $this->evalMails());
        $this->assertSame(1, NotificationLog::query()->where('type', 'program_evaluation_invite')->count());

        // a second worker that still holds the participant from before the first one finished: it loses, and sends nothing
        $this->assertFalse(app(ProgramEvaluationService::class)->issue($course, $u));
        $this->assertSame(1, $this->evalMails());
        $this->assertSame('evaluation:'.$course->id.':'.$u->id, ProgramNotification::query()->where('type', 'program_evaluation_invite')->value('dedupe_key'));
    }

    public function test_losing_the_unique_key_race_sends_nothing(): void
    {
        [$course, , $u] = $this->readyWorkshop();

        // a concurrent run inserts the same participant's invitation between our existence check and our own insert
        ProgramEvaluationInvitation::creating(function (ProgramEvaluationInvitation $inv) {
            \Illuminate\Support\Facades\DB::table('program_evaluation_invitations')->insert([
                'course_id' => $inv->course_id, 'user_id' => $inv->user_id, 'questions_snapshot' => '[]',
                'token_hash' => hash('sha256', 'the-other-run'), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->assertFalse(app(ProgramEvaluationService::class)->issue($course, $u));
        $this->assertSame(0, $this->evalMails(), 'the loser sends nothing');
        $this->assertSame(0, NotificationLog::query()->where('type', 'program_evaluation_invite')->count());
    }

    public function test_a_ledger_row_that_already_exists_blocks_the_mail_and_leaves_no_orphan_invitation(): void
    {
        [$course, , $u] = $this->readyWorkshop();
        ProgramNotification::query()->create([
            'course_id' => $course->id, 'type' => 'program_evaluation_invite', 'recipient_user_id' => $u->id, 'recipient_email' => $u->email,
            'dedupe_key' => 'evaluation:'.$course->id.':'.$u->id, 'status' => 'sent',
        ]);

        $this->assertFalse(app(ProgramEvaluationService::class)->issue($course, $u));
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'no invitation whose link was never mailed');
        $this->assertSame(0, NotificationLog::query()->where('type', 'program_evaluation_invite')->count());
    }

    public function test_the_command_dry_run_writes_nothing_and_the_course_option_limits_it(): void
    {
        [$course] = $this->readyWorkshop();
        [$other] = $this->readyWorkshop();

        $this->artisan('programs:send-evaluations', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->assertSame(0, $this->evalMails());

        $this->artisan('programs:send-evaluations', ['--course' => $course->id])->assertSuccessful();
        $this->assertSame([$course->id], ProgramEvaluationInvitation::query()->pluck('course_id')->unique()->values()->all());

        $this->artisan('programs:send-evaluations')->assertSuccessful();
        $this->assertSame(2, ProgramEvaluationInvitation::query()->count());
        $this->assertNotSame($course->id, $other->id);

        $this->artisan('programs:send-evaluations', ['--course' => 'abc'])->assertFailed();
    }

    // ── snapshot + token ─────────────────────────────────────────────────────

    public function test_the_questions_are_frozen_per_invitation_when_the_template_changes_later(): void
    {
        [$course, $o, $early] = $this->readyWorkshop();
        $this->sweep();
        $v1Keys = array_column(ProgramEvaluationInvitation::query()->first()->questions_snapshot, 'key');
        $this->assertCount(9, $v1Keys);

        // a new template version, v1 retired
        ProgramEvaluationTemplate::query()->where('kind', 'workshop')->update(['is_active' => false]);
        ProgramEvaluationTemplate::query()->create([
            'version' => 2, 'kind' => 'workshop', 'is_active' => true, 'source' => 'test',
            'questions' => [['key' => 'only_one', 'type' => 'text', 'label_ar' => 'سؤال جديد', 'required' => true]],
        ]);

        // the participant who was already invited keeps the v1 questions
        $this->assertSame($v1Keys, array_column(ProgramEvaluationInvitation::query()->where('user_id', $early->id)->first()->questions_snapshot, 'key'));

        // someone confirmed later is asked the new set
        $late = $this->user();
        $this->attend($o, $late);
        $this->sweep();
        $this->assertSame(['only_one'], array_column(ProgramEvaluationInvitation::query()->where('user_id', $late->id)->first()->questions_snapshot, 'key'));
        $this->assertSame(2, ProgramEvaluationInvitation::query()->where('course_id', $course->id)->count());
    }

    public function test_the_token_is_mailed_but_only_its_hash_is_stored(): void
    {
        Mail::fake();
        [$course, , $u] = $this->readyWorkshop();
        $this->sweep();

        $sent = Mail::sent(ProgramEvaluationInviteMail::class);
        $this->assertCount(1, $sent);
        /** @var ProgramEvaluationInviteMail $mail */
        $mail = $sent->first();

        $this->assertMatchesRegularExpression('#/evaluate\#t=([A-Za-z0-9]{48})$#', $mail->evaluateUrl);
        preg_match('#\#t=([A-Za-z0-9]{48})$#', $mail->evaluateUrl, $m);
        $token = $m[1];

        $inv = ProgramEvaluationInvitation::query()->where('user_id', $u->id)->firstOrFail();
        $this->assertSame(hash('sha256', $token), $inv->token_hash);
        $this->assertNotSame($token, $inv->token_hash);
        $this->assertSame(64, strlen($inv->token_hash));

        // nowhere in the database: invitation columns, the ledger or the mail log
        $this->assertStringNotContainsString($token, json_encode($inv->getAttributes()));
        $this->assertStringNotContainsString($token, json_encode(ProgramNotification::query()->get()->toArray()));
        $this->assertStringNotContainsString($token, json_encode(NotificationLog::query()->get()->toArray()));

        $this->assertTrue($inv->expires_at->greaterThan(now()->addDays(29)));
        $this->assertTrue($inv->sent_at->isSameSecond(now()));
        $this->assertNotNull($course->id);
    }

    public function test_the_mail_renders_in_arabic_with_one_button_and_no_meeting_link(): void
    {
        $url  = 'https://emc.test/evaluate#t='.str_repeat('a', 48);
        $html = (new ProgramEvaluationInviteMail('ورشة التقييم', 'workshop', $url, 30, 'سارة', null, null, 'نبذة قصيرة'))->render();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('تقييم الورشة', $html);
        $this->assertStringContainsString('ورشة التقييم', $html);
        $this->assertStringContainsString('مركز EMC', $html);
        $this->assertStringContainsString($url, $html);
        $this->assertStringNotContainsString('meet.', $html);
        $this->assertSame('قيّم الدورة «س» — مركز EMC', ProgramEvaluationInviteMail::subjectFor('س', 'course'));
        $this->assertStringContainsString('تقييم الدورة', (new ProgramEvaluationInviteMail('دورة', 'course', $url, 30))->render());
    }

    // ── public API ───────────────────────────────────────────────────────────

    /** @return array{0: string, 1: ProgramEvaluationInvitation} */
    private function issued(string $kind = 'workshop'): array
    {
        Mail::fake();
        $this->runReady($kind);
        $mail = Mail::sent(ProgramEvaluationInviteMail::class)->first();
        preg_match('#\#t=([A-Za-z0-9]{48})$#', $mail->evaluateUrl, $m);

        return [$m[1], ProgramEvaluationInvitation::query()->latest('id')->firstOrFail()];
    }

    private function runReady(string $kind): void
    {
        if ($kind === 'workshop') {
            $this->readyWorkshop();
        } else {
            $course = $this->course();
            $o      = $this->meeting($course, 1);
            $this->attend($o, $this->user());
            $this->approve($o);
        }
        $this->sweep();
    }

    private function validAnswers(): array
    {
        return [
            'overall_rating' => 5, 'course_content_rating' => 4, 'instructor_rating' => 5, 'organization_rating' => 3,
            'difficulty_level' => 'متوسط', 'what_did_you_like' => 'التطبيق العملي', 'what_can_be_improved' => 'وقت أطول',
            'would_recommend' => true,
        ];
    }

    public function test_inspect_returns_the_open_form_from_the_snapshot_and_nothing_about_anyone_else(): void
    {
        [$token] = $this->issued('course');

        $res = $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertOk();
        $res->assertJsonPath('state', 'open')->assertJsonPath('program.title', 'دورة التقييم')->assertJsonPath('program.kind', 'course');
        $keys = array_column($res->json('questions'), 'key');
        $this->assertSame(['overall_rating', 'course_content_rating', 'instructor_rating', 'organization_rating', 'difficulty_level', 'what_did_you_like', 'what_can_be_improved', 'would_recommend', 'additional_notes'], $keys);
        $byKey = array_column($res->json('questions'), null, 'key');
        $this->assertSame('rating', $byKey['overall_rating']['type']);
        $this->assertSame(['سهل', 'متوسط', 'صعب'], $byKey['difficulty_level']['options']);
        $this->assertTrue($byKey['what_did_you_like']['required']);
        $this->assertFalse($byKey['additional_notes']['required']);

        $body = $res->getContent();
        foreach (['user_id', 'email', 'token_hash', 'course_id'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_inspect_reports_invalid_answered_and_expired_states(): void
    {
        [$token, $inv] = $this->issued();

        $this->postJson('/api/program-evaluations/inspect', ['token' => 'nope'.str_repeat('x', 44)])->assertOk()
            ->assertJsonPath('state', 'invalid')->assertJsonPath('code', 'INVALID')->assertJsonPath('questions', []);
        $this->postJson('/api/program-evaluations/inspect', [])->assertStatus(422);

        $inv->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertOk()->assertJsonPath('state', 'expired')->assertJsonPath('questions', []);

        $inv->forceFill(['expires_at' => now()->addDay(), 'answered_at' => now()])->save();
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertOk()->assertJsonPath('state', 'answered')->assertJsonPath('questions', []);
    }

    public function test_a_valid_submit_stores_the_response_and_marks_the_invitation_answered(): void
    {
        [$token, $inv] = $this->issued();

        $answers = $this->validAnswers() + ['additional_notes' => '  شكرًا  ', 'not_a_question' => 'ignored'];
        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $answers])->assertCreated();

        $inv->refresh();
        $this->assertNotNull($inv->answered_at);
        $response = ProgramEvaluationResponse::query()->where('invitation_id', $inv->id)->firstOrFail();
        $this->assertSame(5, $response->answers['overall_rating']);
        $this->assertSame(true, $response->answers['would_recommend']);
        $this->assertSame('شكرًا', $response->answers['additional_notes']);
        $this->assertArrayNotHasKey('not_a_question', $response->answers);
        $this->assertNotNull($response->submitted_at);
    }

    public function test_a_second_submit_is_409_answered_and_an_expired_or_unknown_link_is_410_or_404(): void
    {
        [$token, $inv] = $this->issued();
        $payload = ['token' => $token, 'answers' => $this->validAnswers()];

        $this->postJson('/api/program-evaluations/submit', $payload)->assertCreated();
        $this->postJson('/api/program-evaluations/submit', $payload)->assertStatus(409)->assertJsonPath('code', 'ANSWERED')->assertJsonPath('state', 'answered');
        $this->assertSame(1, ProgramEvaluationResponse::query()->count());

        $this->postJson('/api/program-evaluations/submit', ['token' => str_repeat('z', 48), 'answers' => $this->validAnswers()])
            ->assertStatus(404)->assertJsonPath('code', 'INVALID');

        // an expired, still unanswered link
        $inv->refresh()->forceFill(['answered_at' => null, 'expires_at' => now()->subSecond()])->save();
        ProgramEvaluationResponse::query()->delete();
        $this->postJson('/api/program-evaluations/submit', $payload)->assertStatus(410)->assertJsonPath('code', 'EXPIRED')->assertJsonPath('state', 'expired');
        $this->assertSame(0, ProgramEvaluationResponse::query()->count());
    }

    public function test_two_racing_submits_leave_one_response(): void
    {
        [$token, $inv] = $this->issued();

        // the other submit committed its response between our check and our insert: the UNIQUE invitation_id turns this one away
        ProgramEvaluationResponse::query()->create(['invitation_id' => $inv->id, 'answers' => ['overall_rating' => 1], 'submitted_at' => now()]);

        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])
            ->assertStatus(409)->assertJsonPath('code', 'ANSWERED');
        $this->assertSame(1, ProgramEvaluationResponse::query()->count());
    }

    #[DataProvider('badAnswers')]
    public function test_answers_are_validated_against_the_snapshot_questions(array $override, string $field): void
    {
        [$token, $inv] = $this->issued();
        $answers = array_merge($this->validAnswers(), $override);
        foreach ($override as $k => $v) {
            if ($v === '__remove__') {
                unset($answers[$k]);
            }
        }

        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $answers])
            ->assertStatus(422)->assertJsonValidationErrorFor($field, 'errors');

        // a rejected answer does not use up the link
        $this->assertNull($inv->fresh()->answered_at);
        $this->assertSame(0, ProgramEvaluationResponse::query()->count());
        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])->assertCreated();
    }

    public static function badAnswers(): array
    {
        return [
            'rating above 5'          => [['overall_rating' => 6], 'overall_rating'],
            'rating zero'             => [['instructor_rating' => 0], 'instructor_rating'],
            'rating fractional'       => [['organization_rating' => 3.5], 'organization_rating'],
            'rating not a number'     => [['course_content_rating' => 'ممتاز'], 'course_content_rating'],
            'rating missing'          => [['overall_rating' => '__remove__'], 'overall_rating'],
            'choice outside options'  => [['difficulty_level' => 'مستحيل'], 'difficulty_level'],
            'required text empty'     => [['what_did_you_like' => '   '], 'what_did_you_like'],
            'required text missing'   => [['what_can_be_improved' => '__remove__'], 'what_can_be_improved'],
            'text too long'           => [['additional_notes' => str_repeat('ا', 2001)], 'additional_notes'],
            'text not a string'       => [['what_did_you_like' => ['x']], 'what_did_you_like'],
            'boolean invalid'         => [['would_recommend' => 'ربما'], 'would_recommend'],
            'boolean missing'         => [['would_recommend' => '__remove__'], 'would_recommend'],
        ];
    }

    public function test_the_optional_notes_may_be_left_out_and_a_boolean_may_be_false(): void
    {
        [$token, $inv] = $this->issued();
        $answers = ['would_recommend' => false] + $this->validAnswers();

        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $answers])->assertCreated();
        $stored = $inv->response()->firstOrFail()->answers;
        $this->assertFalse($stored['would_recommend']);
        $this->assertArrayNotHasKey('additional_notes', $stored);
    }
}
