<?php

namespace Tests\Feature;

use App\Jobs\AnnounceProgramScheduleJob;
use App\Jobs\DeliverProgramNotificationsJob;
use App\Jobs\SendLoggedEmailJob;
use App\Mail\ProgramMailBase;
use App\Mail\ProgramRegistrationConfirmedMail;
use App\Mail\ProgramScheduleConfirmedMail;
use App\Mail\ProgramScheduleUpdatedMail;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\NotificationLog;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Models\Registration;
use App\Models\User;
use App\Services\ProgramLifecycle;
use App\Services\ProgramOccurrenceService;
use App\Support\RecipientLocalTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The program mail PIPELINE: queued fan-out, the ledger that never loses a recipient, versioned dedupe keys, the schedule people were
 * last told, registrants, the silent backfill and the reconcile command. (WHAT a message says is ProgramScheduleMailTest.)
 */
class ProgramNotificationPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendLoggedEmailJob::class]);
        config(['program_journey.frontend_url' => 'https://app.emc.test']);
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function user(string $role = 'student', array $over = []): User
    {
        static $n = 0;

        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay(), 'email' => 'p'.(++$n).'@example.test'], $over));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(string $name = 'منى الخالدي'): array
    {
        $user = $this->user('instructor', ['name' => $name, 'timezone' => 'Asia/Riyadh']);

        return [$user, Instructor::query()->create(['user_id' => $user->id, 'name' => $name, 'title' => 'مدرّبة', 'bio' => 'خبرة.'])];
    }

    /** A free one-session workshop: Wednesday 2027-03-10, 18:00-20:00 Netherlands time. */
    private function workshop(array $over = []): Course
    {
        return Course::factory()->create(array_merge([
            'status' => 'draft', 'title' => 'ورشة المسار', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'start_date' => '2027-03-10', 'end_date' => '2027-03-10', 'start_time' => '18:00', 'end_time' => '20:00',
            'location_type' => 'online', 'meeting_link' => 'https://meet.example.test/secret-room', 'instructor_id' => null,
        ], $over));
    }

    private function register(Course $course, string $status = 'registered', ?User $user = null): Registration
    {
        $user ??= $this->user('student', ['timezone' => 'Asia/Riyadh']);

        return Registration::factory()->create(['course_id' => $course->id, 'user_id' => $user->id, 'email' => $user->email, 'full_name' => $user->name, 'status' => $status]);
    }

    /** @return Collection<int, ProgramMailBase> */
    private function mails(?string $class = null): Collection
    {
        return Queue::pushed(SendLoggedEmailJob::class)->map(fn ($job) => $job->mailable)
            ->when($class !== null, fn (Collection $c) => $c->filter(fn ($m) => $m instanceof $class))->values();
    }

    private function toOf(ProgramMailBase $mail): string
    {
        return (string) Queue::pushed(SendLoggedEmailJob::class)->first(fn ($job) => $job->mailable === $mail)->toEmail;
    }

    private function recipients(string $class): array
    {
        return $this->mails($class)->map(fn ($m) => $this->toOf($m))->sort()->values()->all();
    }

    private function ledger(string $type): Collection
    {
        return ProgramNotification::query()->where('type', $type)->orderBy('id')->get();
    }

    /** Both jobs are captured instead of run: «the queue worker has not picked them up yet». */
    private function holdTheQueue(): void
    {
        Queue::fake([AnnounceProgramScheduleJob::class, DeliverProgramNotificationsJob::class, SendLoggedEmailJob::class]);
    }

    // ── H2: nothing is sent inside the request ───────────────────────────────

    public function test_a_save_only_records_the_state_and_queues_one_job_the_mail_is_built_and_sent_by_the_queue(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $this->register($c);
        $this->holdTheQueue();

        $c->update(['status' => 'published']);

        $this->assertNotNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'), 'the state is recorded in the request');
        Queue::assertPushedOn('emails', AnnounceProgramScheduleJob::class);
        $this->assertSame(0, ProgramNotification::query()->count(), 'no ledger row, no mail, in the request');
        $this->assertSame(0, $this->mails()->count());

        // the worker runs the announcement: ledger rows are written and queued for delivery in chunks
        app(ProgramLifecycle::class)->announce($c->id);
        $this->assertSame(2, ProgramNotification::query()->where('status', 'pending')->count(), 'instructor + the registrant');
        Queue::assertPushedOn('emails', DeliverProgramNotificationsJob::class);
        $this->assertSame(0, $this->mails()->count());

        $ids = ProgramNotification::query()->pluck('id')->all();
        $result = app(ProgramLifecycle::class)->deliverRows($ids);
        $this->assertSame(2, $result['delivered']);
        $this->assertCount(1, $this->mails(ProgramScheduleConfirmedMail::class));
        $this->assertCount(1, $this->mails(ProgramRegistrationConfirmedMail::class));
        $this->assertSame(0, ProgramNotification::query()->where('status', 'pending')->count());

        // a duplicate job / a second delivery of the same rows sends nothing more
        app(ProgramLifecycle::class)->announce($c->id);
        $result = app(ProgramLifecycle::class)->deliverRows($ids);
        $this->assertSame(2, $result['busy']);
        $this->assertCount(2, $this->mails());
    }

    public function test_the_announcement_is_queued_with_the_configured_delay(): void
    {
        config(['program_journey.announce_delay_minutes' => 3]);
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $this->holdTheQueue();

        $c->update(['status' => 'published']);

        Queue::assertPushed(AnnounceProgramScheduleJob::class, fn ($job) => $job->delay !== null && now()->addMinutes(3)->diffInSeconds($job->delay, true) < 5);
    }

    public function test_the_announcement_job_waits_while_the_program_is_still_being_edited_and_announces_once_it_is_quiet(): void
    {
        config(['program_journey.announce_delay_minutes' => 2]);
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $this->holdTheQueue();
        $c->update(['status' => 'published']);   // the state changed just now

        $queueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('release')->once();
        $job = new AnnounceProgramScheduleJob($c->id);
        $job->setJob($queueJob);
        $job->handle(app(ProgramLifecycle::class));
        $this->assertSame(0, ProgramNotification::query()->count(), 'still being edited: not announced yet');

        $this->travel(3)->minutes();
        $quiet = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $quiet->shouldReceive('attempts')->andReturn(2);
        $quiet->shouldNotReceive('release');
        $job = new AnnounceProgramScheduleJob($c->id);
        $job->setJob($quiet);
        $job->handle(app(ProgramLifecycle::class));
        $this->assertSame(1, ProgramNotification::query()->where('type', 'program_schedule_confirmed')->count());
    }

    public function test_deliveries_are_chunked(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        for ($i = 0; $i < 30; $i++) {
            $this->register($c);
        }
        $this->holdTheQueue();
        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);

        app(ProgramLifecycle::class)->announce($c->id);

        // instructor + 30 registrants = 31 rows -> 2 delivery jobs of at most 25
        Queue::assertPushed(DeliverProgramNotificationsJob::class, 2);
        Queue::assertPushed(DeliverProgramNotificationsJob::class, fn ($job) => count($job->notificationIds) <= 25);
    }

    // ── H3: a failed dispatch is not a consumed message ──────────────────────

    public function test_a_dispatch_failure_leaves_a_retryable_failed_row_and_the_reconcile_command_delivers_it(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);

        $broken = true;
        NotificationLog::creating(function () use (&$broken) {
            if ($broken) {
                throw new \RuntimeException('database hiccup');
            }
        });

        $c->update(['status' => 'published']);

        $row = ProgramNotification::query()->where('type', 'program_schedule_confirmed')->firstOrFail();
        $this->assertSame('failed', $row->status, 'not pending forever, not silently consumed');
        $this->assertSame('dispatch_failed', $row->error);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame(0, $this->mails()->count());

        // the same message is not lost: once the problem is gone the reconcile command sends it
        $broken = false;
        $this->travel(11)->minutes();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();

        $row = $row->fresh();
        $this->assertSame('queued', $row->status);
        $this->assertNotNull($row->notification_log_id);
        $this->assertSame(2, (int) $row->attempts);
        $this->assertCount(1, $this->mails(ProgramScheduleConfirmedMail::class));

        // and a second run finds nothing to do
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        $this->assertCount(1, $this->mails(ProgramScheduleConfirmedMail::class));
    }

    public function test_an_invalid_address_is_a_final_skip_not_a_failure(): void
    {
        [$instUser, $inst] = $this->instructor();
        User::query()->where('id', $instUser->id)->update(['email' => 'not-an-address']);
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $c->update(['status' => 'published']);

        $row = ProgramNotification::query()->where('type', 'program_schedule_confirmed')->firstOrFail();
        $this->assertSame('skipped', $row->status);
        $this->assertSame('no_valid_recipient', $row->error);

        $this->travel(30)->minutes();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        $this->assertSame('skipped', $row->fresh()->status, 'final: never retried');
    }

    public function test_the_reconcile_command_delivers_rows_a_dead_worker_left_pending_and_makes_announcements_that_never_happened(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $reg = $this->register($c);
        $this->holdTheQueue();

        $c->update(['status' => 'published']);   // the announce job is captured and never runs
        $this->assertSame(0, ProgramNotification::query()->count());

        $this->artisan('programs:reconcile-notifications', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ProgramNotification::query()->count(), 'dry run changes nothing');

        $this->travel(15)->minutes();
        // the announcement is made, its delivery jobs are lost too (captured), so its rows stay pending ...
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        $this->assertSame(2, ProgramNotification::query()->count());

        // ... and the next sweep delivers them
        $this->travel(15)->minutes();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        $this->assertSame(0, ProgramNotification::query()->where('status', 'pending')->count());
        $this->assertSame(['queued'], ProgramNotification::query()->pluck('status')->unique()->values()->all());
        $this->assertContains($reg->email, $this->recipients(ProgramRegistrationConfirmedMail::class));
    }

    // ── H5: versioned keys ───────────────────────────────────────────────────

    public function test_a_to_b_to_a_to_b_all_send_and_a_reassigned_instructor_gets_the_confirmation_again(): void
    {
        [$u1, $i1] = $this->instructor('المدرب الأول');
        [$u2, $i2] = $this->instructor('المدرب الثاني');
        $c = $this->workshop(['instructor_id' => $i1->id, 'status' => 'published']);
        $student = $this->register($c);
        Queue::fake([SendLoggedEmailJob::class]);

        foreach ([['19:00', '21:00'], ['18:00', '20:00'], ['19:00', '21:00']] as [$from, $to]) {
            $c->update(['start_time' => $from, 'end_time' => $to]);
        }
        $this->assertCount(3, $this->mails(ProgramScheduleUpdatedMail::class)->filter(fn ($m) => $this->toOf($m) === $student->email), 'A -> B -> A -> B: every move is announced');
        $this->assertSame(['update:'.$c->id.':u'.$student->user_id.':v2', 'update:'.$c->id.':u'.$student->user_id.':v3', 'update:'.$c->id.':u'.$student->user_id.':v4'],
            ProgramNotification::query()->where('type', 'program_schedule_updated')->where('recipient_user_id', $student->user_id)->orderBy('id')->pluck('dedupe_key')->all());

        // the instructor changes while the schedule stays: each new holder gets the current schedule, even one who had it before
        $c->update(['instructor_id' => $i2->id]);
        $c->update(['instructor_id' => $i1->id]);
        $confirmedFor = fn (User $u) => $this->mails(ProgramScheduleConfirmedMail::class)->filter(fn ($m) => $this->toOf($m) === $u->email)->count();
        $this->assertSame(1, $confirmedFor($u2));
        $this->assertSame(1, $confirmedFor($u1), 'back to the first instructor with an unchanged schedule: the confirmation is not swallowed by the old key');
        $this->assertSame(['confirm:'.$c->id.':'.$u1->id.':v1', 'confirm:'.$c->id.':'.$u1->id.':v6'], ProgramNotification::query()->where('type', 'program_schedule_confirmed')->where('recipient_user_id', $u1->id)->orderBy('id')->pluck('dedupe_key')->all());
    }

    // ── H4: registrants + what people were last told ─────────────────────────

    public function test_registrants_who_signed_up_before_the_confirmation_hear_about_it_when_it_happens_and_not_before(): void
    {
        $c = $this->workshop(['status' => 'published']);   // published, but no instructor yet: the schedule is not confirmed
        $early1 = $this->register($c);
        $early2 = $this->register($c, 'payment_confirmed');
        $pending = $this->register($c, 'pending_payment');

        $this->assertSame(0, $this->mails()->count(), 'no schedule claim before the schedule is confirmed');
        $this->assertSame(0, ProgramNotification::query()->count());

        [$instUser, $inst] = $this->instructor();
        $c->update(['instructor_id' => $inst->id]);

        $this->assertSame([$instUser->email], $this->recipients(ProgramScheduleConfirmedMail::class));
        $this->assertSame(collect([$early1->email, $early2->email])->sort()->values()->all(), $this->recipients(ProgramRegistrationConfirmedMail::class), 'the pending-payment one is not told');
        $this->assertSame(['reg:'.$early1->id, 'reg:'.$early2->id], $this->ledger('program_registration_confirmed')->pluck('dedupe_key')->all());

        // and the registration hook finds them already told
        app(ProgramLifecycle::class)->registrationActivated($early1);
        $this->assertCount(2, $this->mails(ProgramRegistrationConfirmedMail::class));
    }

    public function test_a_registrant_who_already_holds_the_new_schedule_is_not_told_again_but_the_others_are(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $old = $this->register($c);
        Queue::fake([SendLoggedEmailJob::class]);

        // the schedule moves and the announcement is still waiting in the queue ...
        $this->holdTheQueue();
        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);
        $newcomer = $this->register($c);   // ... when somebody registers: their confirmation already shows the NEW schedule
        $this->assertSame([$newcomer->email], $this->recipients(ProgramRegistrationConfirmedMail::class));

        app(ProgramLifecycle::class)->announce($c->id);
        app(ProgramLifecycle::class)->deliverRows(ProgramNotification::query()->where('status', 'pending')->pluck('id')->all());

        $this->assertSame(collect([$old->email, $inst->user->email])->sort()->values()->all(), $this->recipients(ProgramScheduleUpdatedMail::class), 'the newcomer already holds this schedule');
    }

    public function test_unpublishing_keeps_what_people_were_told_so_a_republish_with_a_move_is_diffed_against_it(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $student = $this->register($c);
        $firstTold = ProgramScheduleState::query()->where('course_id', $c->id)->firstOrFail();
        $this->assertSame(1, (int) $firstTold->announced_version);
        Queue::fake([SendLoggedEmailJob::class]);

        $c->update(['status' => 'draft']);
        $state = ProgramScheduleState::query()->where('course_id', $c->id)->firstOrFail();
        $this->assertNull($state->confirmed_at);
        $this->assertSame($firstTold->announced_hash, $state->announced_hash, 'what was announced survives the unpublish');
        $this->assertNotEmpty($state->announced_snapshot);

        $c->update(['start_time' => '21:00', 'end_time' => '22:00', 'status' => 'published']);

        $update = $this->mails(ProgramScheduleUpdatedMail::class)->first(fn ($m) => $this->toOf($m) === $student->email);
        $this->assertNotNull($update, 'the registrant is told the republished schedule moved');
        $this->assertStringContainsString('كان:', $update->render());
        $this->assertSame(0, $this->mails(ProgramScheduleConfirmedMail::class)->count(), 'the same instructor does not get a fresh confirmation');
    }

    // ── M6: debounce + finished meetings ─────────────────────────────────────

    public function test_ten_quick_saves_send_one_update_and_a_there_and_back_sends_none(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $student = $this->register($c);
        Queue::fake([SendLoggedEmailJob::class]);

        $this->holdTheQueue();
        foreach (range(1, 10) as $i) {
            $c->update(['start_time' => sprintf('%02d:00', 8 + $i), 'end_time' => sprintf('%02d:30', 8 + $i)]);
        }
        $this->assertSame(0, $this->mails()->count(), 'nothing is sent while the saves keep coming');

        // the delayed jobs run: the first one announces the FINAL schedule, the rest find nothing left to say
        for ($i = 0; $i < 10; $i++) {
            app(ProgramLifecycle::class)->announce($c->id);
        }
        app(ProgramLifecycle::class)->deliverRows(ProgramNotification::query()->where('status', 'pending')->pluck('id')->all());

        $updates = $this->mails(ProgramScheduleUpdatedMail::class)->filter(fn ($m) => $this->toOf($m) === $student->email);
        $this->assertCount(1, $updates);
        $this->assertStringContainsString('من 20:00 إلى 20:30', $updates->first()->render(), 'the LAST saved time (18:00-18:30 in the Netherlands), read in the Riyadh zone');
    }

    public function test_a_change_that_is_undone_before_the_announcement_runs_sends_nothing(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $this->register($c);
        Queue::fake([SendLoggedEmailJob::class]);

        $this->holdTheQueue();
        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);
        $c->update(['start_time' => '18:00', 'end_time' => '20:00']);
        app(ProgramLifecycle::class)->announce($c->id);

        $this->assertSame(0, ProgramNotification::query()->where('type', 'program_schedule_updated')->count());
    }

    public function test_moving_only_a_meeting_that_is_already_over_sends_nothing(): void
    {
        [, $inst] = $this->instructor();
        $c = Course::factory()->create(['status' => 'draft', 'title' => 'دورة قديمة', 'program_type' => 'course', 'location_type' => 'online', 'instructor_id' => $inst->id]);
        $past   = CourseSession::query()->create(['course_id' => $c->id, 'title' => 'ماضٍ', 'start_at' => now()->subDays(20)->format('Y-m-d 10:00:00'), 'end_at' => now()->subDays(20)->format('Y-m-d 12:00:00'), 'status' => 'scheduled']);
        $future = CourseSession::query()->create(['course_id' => $c->id, 'title' => 'قادم', 'start_at' => now()->addDays(20)->format('Y-m-d 10:00:00'), 'end_at' => now()->addDays(20)->format('Y-m-d 12:00:00'), 'status' => 'scheduled']);
        $svc = app(ProgramOccurrenceService::class);
        $svc->syncFromCourseSession($past, false);
        $svc->syncFromCourseSession($future, false);
        $c->update(['status' => 'published']);
        $this->register($c);
        Queue::fake([SendLoggedEmailJob::class]);

        // the finished meeting is corrected: history, not news
        $past->update(['start_at' => now()->subDays(20)->format('Y-m-d 11:00:00'), 'end_at' => now()->subDays(20)->format('Y-m-d 13:00:00')]);
        $svc->syncFromCourseSession($past->fresh(), false);
        ProgramLifecycle::dispatchCourseChanged($c->fresh(), ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        $this->assertSame(0, $this->mails()->count());
        $this->assertSame(1, (int) ProgramScheduleState::query()->where('course_id', $c->id)->value('announced_version'), 'version unchanged: nothing was announced');

        // the upcoming one moves: that is news
        $future->update(['start_at' => now()->addDays(20)->format('Y-m-d 15:00:00'), 'end_at' => now()->addDays(20)->format('Y-m-d 17:00:00')]);
        $svc->syncFromCourseSession($future->fresh(), false);
        ProgramLifecycle::dispatchCourseChanged($c->fresh(), ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        $this->assertCount(2, $this->mails(ProgramScheduleUpdatedMail::class), 'instructor + the registrant');
    }

    // ── H1: the silent backfill ──────────────────────────────────────────────

    public function test_seeding_makes_running_programs_confirmed_without_sending_so_the_first_edit_is_an_update(): void
    {
        [$instUser, $inst] = $this->instructor();
        // a program that was published, approved and given an instructor BEFORE the journey existed: no state row, no ledger
        $running = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $student = $this->register($running);
        $draft   = $this->workshop(['instructor_id' => $inst->id]);
        $noInst  = $this->workshop(['status' => 'published']);
        ProgramScheduleState::query()->delete();
        ProgramNotification::query()->delete();
        NotificationLog::query()->delete();
        Queue::fake([SendLoggedEmailJob::class]);

        $this->artisan('programs:seed-schedule-states', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ProgramScheduleState::query()->count(), 'dry run writes nothing');

        $this->artisan('programs:seed-schedule-states')->assertSuccessful()->expectsOutputToContain('seeded 1');

        $state = ProgramScheduleState::query()->where('course_id', $running->id)->firstOrFail();
        $this->assertNotNull($state->confirmed_at);
        $this->assertSame($inst->user_id, (int) $state->instructor_user_id);
        $this->assertNotEmpty($state->schedule_hash);
        $this->assertCount(1, $state->snapshot);
        $this->assertSame(1, (int) $state->announced_version);
        $this->assertSame($state->schedule_hash, $state->announced_hash);
        $this->assertSame(0, ProgramScheduleState::query()->whereIn('course_id', [$draft->id, $noInst->id])->count(), 'a draft / a program without an instructor is not confirmable');

        $ledger = ProgramNotification::query()->get();
        $this->assertCount(1, $ledger);
        $this->assertSame('program_schedule_confirmed', $ledger[0]->type);
        $this->assertSame('skipped', $ledger[0]->status);
        $this->assertSame('backfilled', $ledger[0]->error);
        $this->assertSame($instUser->id, (int) $ledger[0]->recipient_user_id);
        $this->assertSame(0, $this->mails()->count(), 'the backfill sends nothing');
        $this->assertSame(0, NotificationLog::query()->count());

        // idempotent
        $this->artisan('programs:seed-schedule-states')->assertSuccessful();
        $this->assertSame(1, ProgramScheduleState::query()->count());
        $this->assertSame(1, ProgramNotification::query()->count());

        // the first edit after deploy: a correct UPDATE for the instructor and the registrant, not a fresh confirmation
        $running->update(['start_time' => '19:30', 'end_time' => '21:00']);
        $this->assertSame(0, $this->mails(ProgramScheduleConfirmedMail::class)->count());
        $this->assertSame(collect([$instUser->email, $student->email])->sort()->values()->all(), $this->recipients(ProgramScheduleUpdatedMail::class));
    }

    public function test_the_occurrence_backfill_seeds_the_states_afterwards_unless_told_not_to(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        ProgramOccurrence::query()->delete();
        ProgramScheduleState::query()->delete();
        ProgramNotification::query()->delete();
        Queue::fake([SendLoggedEmailJob::class]);

        $this->artisan('programs:backfill-occurrences', ['--without-states' => true])->assertSuccessful();
        $this->assertSame(1, ProgramOccurrence::query()->count());
        $this->assertSame(0, ProgramScheduleState::query()->count());

        $this->artisan('programs:backfill-occurrences')->assertSuccessful();
        $this->assertSame(1, ProgramScheduleState::query()->where('course_id', $c->id)->whereNotNull('confirmed_at')->count());
        $this->assertSame(0, $this->mails()->count());
    }

    // ── M5: a schedule edited into nothing does not keep its old time ────────

    public function test_a_schedule_edited_into_an_empty_one_cancels_the_stale_occurrence_and_a_valid_one_reopens_it(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $occ = ProgramOccurrence::query()->where('course_id', $c->id)->firstOrFail();
        $this->assertSame('scheduled', $occ->status);
        $announcedHash = ProgramScheduleState::query()->where('course_id', $c->id)->value('announced_hash');

        $c->update(['end_time' => null]);   // the schedule was edited into an incomplete one
        $occ = $occ->fresh();
        $this->assertSame('cancelled', $occ->status, 'share page / join / calendar must not keep showing the old time');
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'));

        Queue::fake([SendLoggedEmailJob::class]);
        $c->update(['end_time' => '20:00']);   // fixed back to exactly the same time
        $occ = $occ->fresh();
        $this->assertSame('scheduled', $occ->status);
        $this->assertSame(2, $occ->revision, 'cancelled and re-opened: calendars see a higher SEQUENCE each time');
        $this->assertSame($announcedHash, ProgramScheduleState::query()->where('course_id', $c->id)->value('announced_hash'));
        $this->assertSame(0, $this->mails()->count(), 'nobody is told about an edit that ended where it began');
    }

    // ── M4: the admin session screen writes start and end together ───────────

    public function test_admin_sessions_write_start_and_end_together_and_refuse_a_meeting_that_can_never_be_confirmed(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin, 'sanctum');
        $course = Course::factory()->create(['program_type' => 'course', 'status' => 'draft']);

        // a meeting of a program needs an end
        $this->postJson('/api/admin/lms/sessions', ['course_id' => $course->id, 'title' => 'بلا نهاية', 'session_date' => '2027-05-04', 'start_time' => '20:00'])
            ->assertStatus(422)->assertJsonValidationErrors('end_time');
        $this->postJson('/api/admin/lms/sessions', ['course_id' => $course->id, 'title' => 'معكوس', 'session_date' => '2027-05-04', 'start_time' => '20:00', 'end_time' => '19:00'])
            ->assertStatus(422)->assertJsonValidationErrors('end_time');
        $this->assertSame(0, CourseSession::query()->count());

        $id = $this->postJson('/api/admin/lms/sessions', ['course_id' => $course->id, 'title' => 'لقاء', 'session_date' => '2027-05-04', 'start_time' => '20:00', 'end_time' => '21:30'])->assertCreated()->json('data.id');

        // only the start moves: the end keeps its time of day, both are written
        $this->putJson("/api/admin/lms/sessions/{$id}", ['start_time' => '19:00'])->assertOk();
        $s = CourseSession::query()->findOrFail($id);
        $this->assertSame('2027-05-04 19:00:00', $s->start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-05-04 21:30:00', $s->end_at->format('Y-m-d H:i:s'));

        // only the date moves: it used to be ignored, now both move
        $this->putJson("/api/admin/lms/sessions/{$id}", ['session_date' => '2027-05-11'])->assertOk();
        $s = CourseSession::query()->findOrFail($id);
        $this->assertSame('2027-05-11 19:00:00', $s->start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-05-11 21:30:00', $s->end_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-05-11 17:00:00', ProgramOccurrence::query()->where('course_session_id', $id)->firstOrFail()->starts_at->format('Y-m-d H:i:s'));

        // a start after the stored end is refused, and nothing is half-written
        $this->putJson("/api/admin/lms/sessions/{$id}", ['start_time' => '22:00'])->assertStatus(422)->assertJsonValidationErrors('end_time');
        $this->assertSame('2027-05-11 19:00:00', CourseSession::query()->findOrFail($id)->start_at->format('Y-m-d H:i:s'));

        // an unrelated save is never judged by the schedule rules
        $this->putJson("/api/admin/lms/sessions/{$id}", ['title' => 'عنوان جديد'])->assertOk();
    }

    // ── low ──────────────────────────────────────────────────────────────────

    public function test_zone_validation_is_case_insensitive_and_answers_the_canonical_spelling(): void
    {
        $this->assertSame('Asia/Riyadh', RecipientLocalTime::validZone('asia/riyadh'));
        $this->assertSame('Europe/Amsterdam', RecipientLocalTime::validZone(' Europe/Amsterdam '));
        $this->assertNull(RecipientLocalTime::validZone('Mars/Olympus'));
        $this->assertNull(RecipientLocalTime::validZone(''));
        $this->assertNull(RecipientLocalTime::validZone(null));
    }
}
