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
use App\Models\Registration;
use App\Models\NotificationPreference;
use App\Models\EmailSetting;
use App\Models\User;
use App\Services\ProgramEvaluationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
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
        // round 8: evaluation sending is off by default (program_journey.evaluations_auto_send); these tests run the real command on purpose
        config(['program_journey.evaluations_auto_send' => true]);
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

    /**
     * A meeting known to the journey BEFORE it ended (created a day before it started), which is what a live program looks like.
     * Pass $createdAt to build a backfilled one (recorded after it ended).
     */
    private function meeting(Course $course, int $sequence, string $endsAt = self::END, string $status = 'scheduled', ?string $createdAt = null): ProgramOccurrence
    {
        $end = Carbon::parse($endsAt, 'UTC');
        $at  = $createdAt !== null ? Carbon::parse($createdAt, 'UTC') : $end->clone()->subHours(2)->subDay();

        $occurrence = new ProgramOccurrence();
        $occurrence->forceFill([
            'course_id' => $course->id, 'code' => Str::lower(Str::random(10)), 'sequence' => $sequence,
            'starts_at' => $end->clone()->subHours(2), 'ends_at' => $end, 'schedule_timezone' => 'Europe/Amsterdam',
            'status' => $status, 'revision' => 0, 'created_at' => $at, 'updated_at' => $at,
        ])->save();

        return $occurrence;
    }

    /** A workshop's presence comes from an accepted EMC join (r4), a course's from its sheet; `$source` overrides that. */
    private function attend(ProgramOccurrence $occurrence, User $user, string $status = 'present', ?string $source = null): void
    {
        $source ??= \App\Support\ProgramAccess::isOneSession(Course::query()->findOrFail($occurrence->course_id)) ? 'emc' : 'sheet';
        ProgramAttendance::query()->create([
            'occurrence_id' => $occurrence->id, 'user_id' => $user->id, 'status' => $status,
            'source' => $source, 'confirmed_at' => now(),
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
        // round 4: only a COURSE waits for its confirmed sheets (a workshop has no sheet approval, see ProgramAttendanceRound4Test)
        $course = $this->course();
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

    /** r4 review (M2): a workshop invites ONLY participants present through an accepted EMC join; a manual / legacy row never counts. */
    public function test_a_workshop_invites_only_participants_present_through_emc(): void
    {
        $course = $this->workshop();
        $o      = $this->meeting($course, 1);
        [$present, $late, $absent, $excused, $triedOnly, $stranger, $manual] = [$this->user(), $this->user(), $this->user(), $this->user(), $this->user(), $this->user(), $this->user()];
        $this->attend($o, $present, 'present');
        $this->attend($o, $late, 'late');
        $this->attend($o, $absent, 'absent');
        $this->attend($o, $excused, 'excused');
        $this->attend($o, $manual, 'present', 'sheet');   // a manual «present» row (old screen / import): not an EMC join
        ProgramJoinAttempt::query()->create(['occurrence_id' => $o->id, 'user_id' => $triedOnly->id, 'first_attempt_at' => now(), 'last_attempt_at' => now(), 'attempts_count' => 3]);

        $this->sweep();

        $invited = ProgramEvaluationInvitation::query()->pluck('user_id')->sort()->values()->all();
        $this->assertSame([$present->id], $invited);
        $this->assertSame([], app(ProgramEvaluationService::class)->pendingRecipients($course)->pluck('id')->all());
        $this->assertSame(1, $this->evalMails());
    }

    /** r4 review (M2): manual present rows and a DRAFT sheet on a workshop invite nobody; an EMC-present participant is invited. */
    public function test_a_workshop_with_manual_present_rows_and_a_draft_sheet_invites_only_the_emc_participant(): void
    {
        $course = $this->workshop();
        $o      = $this->meeting($course, 1);
        [$a, $b, $joined] = [$this->user(), $this->user(), $this->user()];
        $this->attend($o, $a, 'present', 'sheet');
        $this->attend($o, $b, 'present', 'sheet');
        ProgramAttendanceSheet::query()->create(['occurrence_id' => $o->id, 'status' => 'draft']);

        $this->sweep();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'manual rows on a workshop invite nobody');

        $this->attend($o, $joined, 'present', 'emc');
        $this->sweep();
        $this->assertSame([$joined->id], ProgramEvaluationInvitation::query()->pluck('user_id')->all());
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

    // ── round 8: the sending switch ──────────────────────────────────────────

    /** The scheduler entry of programs:send-evaluations (routes/console.php). */
    private function evaluationScheduleEvent(): \Illuminate\Console\Scheduling\Event
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();   // loads routes/console.php (the schedule)
        $events = array_values(array_filter(app(\Illuminate\Console\Scheduling\Schedule::class)->events(),
            fn ($e) => str_contains((string) $e->command, 'programs:send-evaluations')));
        $this->assertCount(1, $events);

        return $events[0];
    }

    public function test_round8_with_the_switch_off_the_scheduler_skips_and_a_real_run_refuses_while_dry_run_and_force_still_work(): void
    {
        config(['program_journey.evaluations_auto_send' => false]);   // the default, set explicitly here
        [$course] = $this->readyWorkshop();

        // the scheduler entry exists, every five minutes, but its `when` gate is closed
        $event = $this->evaluationScheduleEvent();
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertFalse($event->filtersPass($this->app));

        // a real run refuses: non-zero exit, nothing issued, nothing sent
        $this->artisan('programs:send-evaluations')->expectsOutputToContain('switched off')->assertFailed();
        $this->artisan('programs:send-evaluations', ['--course' => $course->id])->assertFailed();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->assertSame(0, $this->evalMails());
        $this->assertSame(0, NotificationLog::query()->where('type', 'program_evaluation_invite')->count());

        // the dry run always lists what would go out, and writes nothing
        $this->artisan('programs:send-evaluations', ['--dry-run' => true])->expectsOutputToContain('[dry-run] programs checked: 1, ready: 1, would invite: 1')
            ->assertSuccessful();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());

        // a deliberate manual run after review
        $this->artisan('programs:send-evaluations', ['--force' => true])->expectsOutputToContain('invited: 1')->assertSuccessful();
        $this->assertSame(1, ProgramEvaluationInvitation::query()->count());
        $this->assertSame(1, $this->evalMails());
    }

    public function test_round8_with_the_switch_on_the_scheduler_runs_the_command_and_it_sends_as_before(): void
    {
        config(['program_journey.evaluations_auto_send' => true]);
        $this->readyWorkshop();

        $this->assertTrue($this->evaluationScheduleEvent()->filtersPass($this->app));
        $this->artisan('programs:send-evaluations')->expectsOutputToContain('invited: 1')->assertSuccessful();
        $this->assertSame(1, ProgramEvaluationInvitation::query()->count());
        $this->artisan('programs:send-evaluations')->expectsOutputToContain('invited: 0')->assertSuccessful();
        $this->assertSame(1, $this->evalMails());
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
        // round 6: the validity line is the program's real end in Amsterdam time (13:30 in January = 12:30 UTC), or «no end»
        $html = (new ProgramEvaluationInviteMail('ورشة التقييم', 'workshop', $url, Carbon::parse('2027-01-10 12:30:00', 'UTC'), 'سارة', null, null, 'نبذة قصيرة'))->render();
        $this->assertStringContainsString('10/01/2027 13:30', $html);
        $this->assertStringContainsString('بتوقيت هولندا', $html);
        $this->assertStringNotContainsString('يومًا', $html);
        $this->assertStringContainsString('بدون موعد انتهاء', (new ProgramEvaluationInviteMail('ورشة', 'workshop', $url, null))->render());

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('تقييم الورشة', $html);
        $this->assertStringContainsString('ورشة التقييم', $html);
        $this->assertStringContainsString('مركز EMC', $html);
        $this->assertStringContainsString($url, $html);
        $this->assertStringNotContainsString('meet.', $html);
        $this->assertSame('قيّم الدورة «س» — مركز EMC', ProgramEvaluationInviteMail::subjectFor('س', 'course'));
        $this->assertStringContainsString('تقييم الدورة', (new ProgramEvaluationInviteMail('دورة', 'course', $url, now()->addDays(30)))->render());
    }

    // ── public API ───────────────────────────────────────────────────────────

    /**
     * Round 6 (on purpose): inspect / submit require the INVITEE's sign-in, so the issued invitation's own user is signed in here.
     *
     * @return array{0: string, 1: ProgramEvaluationInvitation}
     */
    private function issued(string $kind = 'workshop'): array
    {
        Mail::fake();
        $this->runReady($kind);
        $mail = Mail::sent(ProgramEvaluationInviteMail::class)->first();
        preg_match('#\#t=([A-Za-z0-9]{48})$#', $mail->evaluateUrl, $m);

        $invitation = ProgramEvaluationInvitation::query()->latest('id')->firstOrFail();
        Sanctum::actingAs(User::query()->findOrFail($invitation->user_id));

        return [$m[1], $invitation];
    }

    /** Round 6: expiry is the PROGRAM's (its evaluation control), not the invitation's own expires_at column. */
    private function expireProgram(int $courseId, ?Carbon $at = null): void
    {
        \App\Models\ProgramEvaluationControl::query()->where('course_id', $courseId)
            ->update(['validity_mode' => 'custom', 'custom_expires_at' => $at ?? now()->subMinute(), 'expires_at' => $at ?? now()->subMinute()]);
    }

    private function unexpireProgram(int $courseId): void
    {
        \App\Models\ProgramEvaluationControl::query()->where('course_id', $courseId)
            ->update(['validity_mode' => 'none', 'custom_expires_at' => null, 'expires_at' => null]);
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

        $this->expireProgram($inv->course_id);
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertOk()->assertJsonPath('state', 'expired')->assertJsonPath('questions', []);

        $this->unexpireProgram($inv->course_id);
        $inv->forceFill(['answered_at' => now()])->save();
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
        $inv->refresh()->forceFill(['answered_at' => null])->save();
        $this->expireProgram($inv->course_id, now()->subSecond());
        ProgramEvaluationResponse::query()->delete();
        // round 6: the code is EVALUATION_EXPIRED (the program's evaluation ended), still 410
        $this->postJson('/api/program-evaluations/submit', $payload)->assertStatus(410)->assertJsonPath('code', 'EVALUATION_EXPIRED')->assertJsonPath('state', 'expired');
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

    // ── publication statuses (published | active) ───────────────────────────

    #[DataProvider('publishedStatuses')]
    public function test_a_program_published_under_either_status_is_evaluated(string $status): void
    {
        $course = $this->workshop(['status' => $status]);
        $o      = $this->meeting($course, 1);
        $this->attend($o, $this->user());
        $this->approve($o);

        $this->assertTrue(app(ProgramEvaluationService::class)->eligibility($course)['eligible']);
        $this->assertSame([$course->id], app(ProgramEvaluationService::class)->candidateCourseIds());
        $this->sweep();
        $this->assertSame(1, $this->evalMails());
    }

    public static function publishedStatuses(): array
    {
        return ['published' => ['published'], 'active (legacy route)' => ['active'], 'upper case' => ['Active']];
    }

    // ── cancelled meetings and cancelled programs ───────────────────────────

    public function test_a_cancelled_last_meeting_moves_the_evaluation_back_to_the_previous_meeting_and_a_cancelled_draft_sheet_does_not_block(): void
    {
        $course = $this->course();
        $m1 = $this->meeting($course, 1, '2026-12-01 12:00:00');
        $m2 = $this->meeting($course, 2, '2026-12-08 12:00:00', 'cancelled');
        $u  = $this->user();
        $this->attend($m1, $u);
        $this->approve($m1);
        ProgramAttendanceSheet::query()->create(['occurrence_id' => $m2->id, 'status' => 'draft']);   // left on the cancelled meeting

        $service = app(ProgramEvaluationService::class);
        $this->assertSame('2026-12-01 12:00:00', $service->eligibility($course, Carbon::parse('2026-12-20', 'UTC'))['last_end']->format('Y-m-d H:i:s'));

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:29:00', 'UTC'));
        $this->assertSame([], $service->candidateCourseIds(), 'the pre-filter reads the previous meeting too: 29 minutes');
        $this->sweep();
        $this->assertSame(0, $this->evalMails());

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:30:00', 'UTC'));
        $this->assertSame([$course->id], $service->candidateCourseIds());
        $this->sweep();
        $this->assertSame([$u->id], ProgramEvaluationInvitation::query()->pluck('user_id')->all());
    }

    public function test_a_program_cancelled_by_status_or_by_every_meeting_gets_nothing_and_says_cancelled(): void
    {
        [$course, $o] = $this->readyWorkshop();
        $service = app(ProgramEvaluationService::class);

        $course->forceFill(['status' => 'cancelled'])->save();
        $this->assertSame('cancelled', $service->eligibility($course)['reason']);
        $this->sweep();
        $this->assertSame(0, $this->evalMails());

        $course->forceFill(['status' => 'published'])->save();
        $o->forceFill(['status' => 'cancelled'])->save();
        $this->assertSame('cancelled', $service->eligibility($course)['reason']);
        $this->sweep();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
    }

    public function test_an_invitation_already_issued_stops_working_when_the_program_is_cancelled_and_works_again_when_it_is_back(): void
    {
        [$token, $inv] = $this->issued();
        $course = Course::query()->findOrFail($inv->course_id);
        $o      = ProgramOccurrence::query()->where('course_id', $course->id)->firstOrFail();

        foreach (['cancelled', 'draft', 'archived'] as $status) {
            $course->forceFill(['status' => $status])->save();
            $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertOk()
                ->assertJsonPath('state', 'unavailable')->assertJsonPath('code', 'UNAVAILABLE')->assertJsonPath('questions', [])
                ->assertJsonPath('program.title', 'ورشة التقييم')->assertJsonStructure(['message_ar']);
            $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])
                ->assertStatus(409)->assertJsonPath('code', 'UNAVAILABLE')->assertJsonPath('state', 'unavailable')->assertJsonStructure(['message']);
            $this->assertSame(0, ProgramEvaluationResponse::query()->count(), "nothing written while {$status}");
        }

        // every meeting cancelled, and a deleted program
        $course->forceFill(['status' => 'published'])->save();
        $o->forceFill(['status' => 'cancelled'])->save();
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertJsonPath('state', 'unavailable');
        $o->forceFill(['status' => 'scheduled'])->save();
        $course->delete();
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertJsonPath('state', 'unavailable');
        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])->assertStatus(409);
        $this->assertSame(0, ProgramEvaluationResponse::query()->count());

        // nothing was deleted: back to published, the same link is open and accepts the answer
        $course->restore();
        ProgramOccurrence::query()->where('course_id', $course->id)->update(['status' => 'scheduled']);   // deleting a program cancels its meetings
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertJsonPath('state', 'open');
        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])->assertCreated();
    }

    public function test_an_answered_response_survives_a_later_cancellation_and_still_reads_answered(): void
    {
        [$token, $inv] = $this->issued();
        $this->postJson('/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])->assertCreated();

        Course::query()->whereKey($inv->course_id)->update(['status' => 'cancelled']);

        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertJsonPath('state', 'answered');
        $this->assertSame(1, ProgramEvaluationResponse::query()->count());
    }

    public function test_an_ended_program_stays_open_for_its_evaluation_until_the_link_expires(): void
    {
        [$token, $inv] = $this->issued();   // the program ended an hour ago and stays published

        Carbon::setTestNow(now()->addDays(10));
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertJsonPath('state', 'open');
        Carbon::setTestNow($inv->expires_at->clone()->addMinute());
        $this->postJson('/api/program-evaluations/inspect', ['token' => $token])->assertJsonPath('state', 'expired');
    }

    // ── re-check right before an invitation is issued ───────────────────────

    public function test_a_program_cancelled_between_candidate_selection_and_issue_issues_nothing(): void
    {
        [$course, , $u] = $this->readyWorkshop();
        $service = app(ProgramEvaluationService::class);
        $this->assertSame([$course->id], $service->candidateCourseIds());
        $stale = Course::query()->findOrFail($course->id);   // what the run loop holds while it works through the recipients

        Course::query()->whereKey($course->id)->update(['status' => 'cancelled']);

        $this->assertSame(ProgramEvaluationService::NOT_ELIGIBLE, $service->issueOutcome($stale, $u));
        $this->assertFalse($service->issue($stale, $u));
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->assertSame(0, ProgramNotification::query()->count());
        $this->assertSame(0, NotificationLog::query()->where('type', 'program_evaluation_invite')->count());
    }

    public function test_a_participant_who_stopped_qualifying_is_not_invited(): void
    {
        [$course, $o, $u] = $this->readyWorkshop();
        $service = app(ProgramEvaluationService::class);

        // attendance corrected to absent after the candidate query
        ProgramAttendance::query()->where('occurrence_id', $o->id)->where('user_id', $u->id)->update(['status' => 'absent']);
        $this->assertSame(ProgramEvaluationService::NOT_QUALIFIED, $service->issueOutcome($course, $u));
        ProgramAttendance::query()->where('occurrence_id', $o->id)->where('user_id', $u->id)->update(['status' => 'present']);

        // registration ended (refunded / cancelled)
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $u->id, 'course_id' => $course->id, 'full_name' => $u->name, 'email' => $u->email, 'phone' => '0500000000', 'status' => 'cancelled',
        ]));
        $this->assertSame([], $service->pendingRecipients($course)->pluck('id')->all());
        $this->assertSame(ProgramEvaluationService::NOT_QUALIFIED, $service->issueOutcome($course, $u));
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());

        // an active registration qualifies
        Registration::query()->where('user_id', $u->id)->update(['status' => 'registered']);
        $this->assertSame(ProgramEvaluationService::ISSUED, $service->issueOutcome($course, $u));
    }

    public function test_the_central_pause_only_delays_and_the_invitation_goes_out_once_it_is_lifted(): void
    {
        [$course, , $u] = $this->readyWorkshop();
        EmailSetting::query()->updateOrCreate(['key' => 'program_evaluation_invite'], ['enabled' => true, 'paused' => true]);

        $first = $this->sweep();
        $this->sweep();
        $this->assertSame(1, $first['delayed']);
        $this->assertSame(0, $first['sent']);
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'no invitation row consumed');
        $this->assertSame(0, ProgramNotification::query()->count(), 'no ledger row consumed');
        $this->assertSame(0, NotificationLog::query()->where('type', 'program_evaluation_invite')->count());

        EmailSetting::query()->where('key', 'program_evaluation_invite')->update(['paused' => false]);
        $after = $this->sweep();
        $this->assertSame(1, $after['sent']);
        $this->assertSame([$u->id], ProgramEvaluationInvitation::query()->pluck('user_id')->all());
        $this->assertSame(1, NotificationLog::query()->where('type', 'program_evaluation_invite')->where('recipient', $u->email)->count());
        $this->assertNotNull($course->id);
    }

    public function test_a_personal_opt_out_is_recorded_once_as_skipped_and_never_retried(): void
    {
        [$course, $o, $optedOut] = $this->readyWorkshop();
        $other = $this->user();
        $this->attend($o, $other);
        NotificationPreference::query()->create(['user_id' => $optedOut->id, 'channel' => 'email', 'type' => 'program_evaluation_invite', 'enabled' => false, 'source' => 'user']);

        $first = $this->sweep();
        $this->assertSame(1, $first['opted_out']);
        $this->assertSame(1, $first['sent']);
        $this->assertSame([$other->id], ProgramEvaluationInvitation::query()->pluck('user_id')->all(), 'no invitation for the opted-out person');
        $ledger = ProgramNotification::query()->where('type', 'program_evaluation_invite')->where('recipient_user_id', $optedOut->id)->get();
        $this->assertCount(1, $ledger);
        $this->assertSame('skipped', $ledger[0]->status);
        $this->assertSame('user_disabled', $ledger[0]->error);

        // later runs do not look at them again: not a recipient, and the program is no longer a candidate
        $this->assertSame([], app(ProgramEvaluationService::class)->pendingRecipients($course)->pluck('id')->all());
        $this->assertSame([], app(ProgramEvaluationService::class)->candidateCourseIds());
        $second = $this->sweep();
        $this->assertSame(0, $second['opted_out']);
        $this->assertSame(1, ProgramNotification::query()->where('recipient_user_id', $optedOut->id)->count());
    }

    // ── no retroactive invitations ──────────────────────────────────────────

    public function test_a_backfilled_past_program_is_never_evaluated_but_a_live_one_that_ends_normally_is(): void
    {
        $old = $this->workshop(['title' => 'برنامج قديم']);
        $oldMeeting = $this->meeting($old, 1, self::END, 'scheduled', '2026-12-10 12:20:00');   // recorded 20 minutes AFTER it ended
        $this->attend($oldMeeting, $this->user());
        $this->approve($oldMeeting);

        $live = $this->workshop(['title' => 'برنامج حيّ']);
        $liveMeeting = $this->meeting($live, 1, self::END);   // known a day before it started
        $liveUser = $this->user();
        $this->attend($liveMeeting, $liveUser);
        $this->approve($liveMeeting);

        $service = app(ProgramEvaluationService::class);
        $this->assertSame([$live->id], $service->candidateCourseIds());
        $this->assertSame(1, $service->retroactiveCourseCount());
        $this->assertSame('retroactive', $service->issuability($old)['reason']);
        $this->assertTrue($service->issuability($live)['eligible']);

        $stats = $this->sweep();
        $this->assertSame(1, $stats['retroactive']);
        $this->assertSame([$live->id], ProgramEvaluationInvitation::query()->pluck('course_id')->all());
        $this->assertSame(1, $this->evalMails());

        // the command says how many programs it left out
        $this->artisan('programs:send-evaluations')->expectsOutputToContain('no retroactive invitations): 1')->assertSuccessful();
        $this->artisan('programs:send-evaluations', ['--course' => $old->id])->assertSuccessful();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->where('course_id', $old->id)->count());
    }

    public function test_only_the_last_meeting_decides_whether_a_course_is_retroactive(): void
    {
        $course = $this->course();
        $m1 = $this->meeting($course, 1, '2026-12-01 12:00:00', 'scheduled', '2026-12-05 09:00:00');   // an older meeting recorded late
        $m2 = $this->meeting($course, 2, '2026-12-08 12:00:00');                                       // the last one: known in advance
        $u = $this->user();
        $this->attend($m1, $u);
        $this->approve($m1);
        $this->approve($m2);

        Carbon::setTestNow(Carbon::parse('2026-12-09 00:00:00', 'UTC'));
        $this->assertTrue(app(ProgramEvaluationService::class)->issuability($course)['eligible']);
        $this->sweep();
        $this->assertSame([$u->id], ProgramEvaluationInvitation::query()->pluck('user_id')->all());

        // ... and a program whose LAST meeting was recorded after it ended is out, even if an earlier meeting was live
        $late = $this->course();
        $l1 = $this->meeting($late, 1, '2026-12-01 12:00:00');
        $l2 = $this->meeting($late, 2, '2026-12-08 12:00:00', 'scheduled', '2026-12-08 13:00:00');
        $this->attend($l1, $this->user());
        $this->approve($l1);
        $this->approve($l2);
        $this->assertSame('retroactive', app(ProgramEvaluationService::class)->issuability($late)['reason']);
    }

    public function test_a_program_whose_attendance_only_exists_in_the_legacy_table_is_not_a_candidate(): void
    {
        $course = $this->course();
        $session = \App\Models\CourseSession::query()->create(['course_id' => $course->id, 'title' => 'قديم', 'status' => 'scheduled', 'start_at' => now()->subDays(2), 'end_at' => now()->subDays(2)->addHour()]);
        $o = $this->meeting($course, 1, '2026-12-10 11:00:00');
        $o->forceFill(['course_session_id' => $session->id])->save();
        $this->approve($o);
        \App\Models\Attendance::query()->create(['course_session_id' => $session->id, 'user_id' => $this->user()->id, 'status' => 'present']);

        $this->assertSame([], app(ProgramEvaluationService::class)->candidateCourseIds());
        $this->sweep();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
    }
}
