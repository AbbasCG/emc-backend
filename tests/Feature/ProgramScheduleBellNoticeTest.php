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
use App\Models\EmailSetting;
use App\Models\Instructor;
use App\Models\NotificationLog;
use App\Models\NotificationPreference;
use App\Models\PlatformNotification;
use App\Models\ProgramNotification;
use App\Models\ProgramScheduleState;
use App\Models\Registration;
use App\Models\User;
use App\Services\ProgramLifecycle;
use App\Services\ProgramNotificationSender;
use App\Support\EmailNotificationTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A schedule change is visible INSIDE the platform (the bell) next to the mail, exactly once per announced version and recipient; the
 * mail follows its own policy (personal choice, central pause) without ever taking the bell with it; a running program is never
 * announced retroactively; and a failure in some delivery chunks is retried without duplicating anything.
 */
class ProgramScheduleBellNoticeTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> recipients whose mail dispatch is made to fail (the audit row cannot be written) */
    private array $failFor = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendLoggedEmailJob::class]);
        config(['program_journey.frontend_url' => 'https://app.emc.test']);
        NotificationLog::creating(function (NotificationLog $log) {
            if (in_array(strtolower((string) $log->recipient), $this->failFor, true)) {
                throw new \RuntimeException('database hiccup');
            }
        });
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function user(string $role = 'student', array $over = []): User
    {
        static $n = 0;

        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay(), 'email' => 'b'.(++$n).'@example.test'], $over));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(string $name = 'منى الخالدي'): array
    {
        $user = $this->user('instructor', ['name' => $name, 'timezone' => 'Asia/Riyadh']);

        return [$user, Instructor::query()->create(['user_id' => $user->id, 'name' => $name, 'title' => 'مدرّبة', 'bio' => 'خبرة.'])];
    }

    /** A free one-session workshop: Wednesday 2027-03-10, 18:00-20:00 Netherlands time (20:00-22:00 in Riyadh). */
    private function workshop(array $over = []): Course
    {
        return Course::factory()->create(array_merge([
            'status' => 'draft', 'title' => 'ورشة الإشعار', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'start_date' => '2027-03-10', 'end_date' => '2027-03-10', 'start_time' => '18:00', 'end_time' => '20:00',
            'location_type' => 'online', 'meeting_link' => 'https://meet.example.test/secret-room', 'instructor_id' => null,
        ], $over));
    }

    private function register(Course $course, array $userOver = ['timezone' => 'Asia/Riyadh']): Registration
    {
        $user = $this->user('student', $userOver);

        return Registration::factory()->create(['course_id' => $course->id, 'user_id' => $user->id, 'email' => $user->email, 'full_name' => $user->name, 'status' => 'registered']);
    }

    /** @return Collection<int, ProgramMailBase> */
    private function mails(?string $class = null): Collection
    {
        return Queue::pushed(SendLoggedEmailJob::class)->map(fn ($job) => $job->mailable)
            ->when($class !== null, fn (Collection $c) => $c->filter(fn ($m) => $m instanceof $class))->values();
    }

    /** @return list<string> */
    private function mailedTo(?string $class = null): array
    {
        return Queue::pushed(SendLoggedEmailJob::class)
            ->filter(fn ($job) => $class === null || $job->mailable instanceof $class)
            ->map(fn ($job) => (string) $job->toEmail)->sort()->values()->all();
    }

    private function bells(User $user, ?string $type = null): Collection
    {
        return PlatformNotification::query()->where('user_id', $user->id)
            ->when($type !== null, fn ($q) => $q->where('type', $type), fn ($q) => $q->whereIn('type', ['program_schedule_confirmed', 'program_schedule_updated']))
            ->orderBy('id')->get();
    }

    private function holdTheQueue(): void
    {
        Queue::fake([AnnounceProgramScheduleJob::class, DeliverProgramNotificationsJob::class, SendLoggedEmailJob::class]);
    }

    // ── the bell notice ──────────────────────────────────────────────────────

    public function test_a_confirmation_and_a_later_move_each_leave_one_notice_in_the_recipients_own_zone_with_the_program_page_link(): void
    {
        [$instUser, $inst] = $this->instructor();
        $c      = $this->workshop(['instructor_id' => $inst->id]);
        $riyadh = $this->register($c);
        $guestZone = $this->register($c, ['timezone' => null]);   // no saved zone: the Netherlands time, said out loud

        $c->update(['status' => 'published']);

        $instBell = $this->bells($instUser)->sole();
        $this->assertSame('program_schedule_confirmed', $instBell->type);
        $this->assertStringContainsString('20:00', $instBell->message, 'Riyadh reads 18:00 Netherlands time as 20:00');
        $this->assertSame('https://app.emc.test/programs/'.$c->slug, $instBell->action_url, 'the EMC program page');
        $this->assertStringNotContainsString('secret-room', $instBell->message.$instBell->action_url.$instBell->meta_url, 'never the external meeting link');

        $regBell = $this->bells($riyadh->user)->sole();
        $this->assertSame('program_schedule_confirmed', $regBell->type, 'a registrant who signed up before the confirmation hears it in the bell too');
        $this->assertStringContainsString('20:00', $regBell->message);

        $nlBell = $this->bells($guestZone->user)->sole();
        $this->assertStringContainsString('18:00', $nlBell->message);
        $this->assertStringContainsString('بتوقيت هولندا', $nlBell->message);

        // the move
        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);

        $updated = $this->bells($riyadh->user, 'program_schedule_updated')->sole();
        $this->assertStringContainsString('21:00', $updated->message, 'the NEW time (19:00 Netherlands = 21:00 Riyadh)');
        $this->assertSame('https://app.emc.test/programs/'.$c->slug, $updated->action_url);
        $this->assertSame('program_schedule_updated', $this->bells($instUser, 'program_schedule_updated')->sole()->type);
        $this->assertNotSame($regBell->idempotency_key, $updated->idempotency_key);
    }

    public function test_one_notice_per_announced_version_even_when_deliveries_repeat_and_a_to_b_to_a_to_b_sends_three(): void
    {
        [$instUser, $inst] = $this->instructor();
        $c       = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $student = $this->register($c);

        foreach ([['19:00', '21:00'], ['18:00', '20:00'], ['19:00', '21:00']] as [$from, $to]) {
            $c->update(['start_time' => $from, 'end_time' => $to]);
        }
        $this->assertCount(3, $this->bells($student->user, 'program_schedule_updated'), 'A -> B -> A -> B: every announced version is one notice');
        $this->assertCount(3, $this->bells($instUser, 'program_schedule_updated'));

        // the same rows delivered again (a duplicate job), and the reconcile command: nothing more, neither mail nor bell
        $before = [PlatformNotification::query()->count(), $this->mails()->count()];
        app(ProgramLifecycle::class)->deliverRows(ProgramNotification::query()->pluck('id')->all());
        $this->travel(30)->minutes();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        $this->assertSame($before, [PlatformNotification::query()->count(), $this->mails()->count()]);
        $this->assertSame(3, PlatformNotification::query()->where('user_id', $student->user_id)->where('type', 'program_schedule_updated')->distinct()->count('idempotency_key'));
    }

    public function test_a_mail_that_failed_and_is_retried_does_not_write_the_notice_twice(): void
    {
        [$instUser, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $this->failFor = [$instUser->email];

        $c->update(['status' => 'published']);

        $row = ProgramNotification::query()->where('type', 'program_schedule_confirmed')->sole();
        $this->assertSame('failed', $row->status);
        $this->assertCount(1, $this->bells($instUser), 'the notice does not wait for the mail');
        $this->assertSame(0, $this->mails()->count());

        $this->failFor = [];
        $this->travel(11)->minutes();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();

        $this->assertSame('queued', $row->fresh()->status);
        $this->assertCount(1, $this->mails(ProgramScheduleConfirmedMail::class));
        $this->assertCount(1, $this->bells($instUser), 'one notice, however many attempts the mail took');
    }

    public function test_a_guest_registrant_has_no_bell_and_nothing_is_written_for_a_row_that_was_skipped(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        Registration::factory()->create(['course_id' => $c->id, 'user_id' => null, 'email' => 'guest@example.test', 'full_name' => 'زائر', 'status' => 'registered']);
        $inactive = $this->register($c);
        $before = PlatformNotification::query()->count();
        $this->holdTheQueue();

        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);
        $inactive->update(['status' => 'cancelled']);   // cancelled while the announcement waits
        app(ProgramLifecycle::class)->announce($c->id);
        app(ProgramLifecycle::class)->deliverRows(ProgramNotification::query()->where('status', 'pending')->pluck('id')->all());

        $this->assertContains('guest@example.test', $this->mailedTo(ProgramScheduleUpdatedMail::class), 'the guest gets the mail');
        $this->assertSame(1, PlatformNotification::query()->count() - $before, 'only the instructor: a guest has no account, a cancelled registration is skipped');
    }

    // ── mail policy on this path ─────────────────────────────────────────────

    public function test_a_recipient_who_opted_out_of_the_mail_gets_the_bell_notice_and_the_row_is_skipped_for_good(): void
    {
        [, $inst] = $this->instructor();
        $c       = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $quiet   = $this->register($c);
        $regular = $this->register($c);
        NotificationPreference::query()->create(['user_id' => $quiet->user_id, 'channel' => 'email', 'type' => 'program_schedule_updated', 'enabled' => false]);
        Queue::fake([SendLoggedEmailJob::class]);

        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);

        $row = ProgramNotification::query()->where('type', 'program_schedule_updated')->where('recipient_user_id', $quiet->user_id)->sole();
        $this->assertSame('skipped', $row->status, 'not sent, not left queued');
        $this->assertSame('skipped_user_preference', $row->error);
        $this->assertNotNull($row->notification_log_id, 'the audit row exists, so nothing dispatches it again');
        $this->assertNotContains($quiet->email, $this->mailedTo(), 'no mail for the person who said no');
        $this->assertContains($regular->email, $this->mailedTo(ProgramScheduleUpdatedMail::class));
        $this->assertCount(1, $this->bells($quiet->user, 'program_schedule_updated'), 'the notice inside the platform is not an email');

        $attempts = (int) $row->attempts;
        $this->travel(2)->hours();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        $row = $row->fresh();
        $this->assertSame('skipped', $row->status, 'never retried');
        $this->assertSame($attempts, (int) $row->attempts);
        $this->assertNotContains($quiet->email, $this->mailedTo());
    }

    public function test_the_central_pause_skips_the_mail_in_the_ledger_and_keeps_the_bell_and_lifting_it_replays_nothing(): void
    {
        [$instUser, $inst] = $this->instructor();
        $c       = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $student = $this->register($c);
        Queue::fake([SendLoggedEmailJob::class]);
        EmailSetting::saveControls('program_schedule_updated', paused: true);

        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);

        $rows = ProgramNotification::query()->where('type', 'program_schedule_updated')->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('skipped', $row->status);
            $this->assertSame('skipped_disabled', $row->error);
        }
        $this->assertSame(0, $this->mails()->count());
        $this->assertCount(1, $this->bells($student->user, 'program_schedule_updated'));
        $this->assertCount(1, $this->bells($instUser, 'program_schedule_updated'));

        EmailSetting::saveControls('program_schedule_updated', paused: false);
        $this->travel(2)->hours();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        $this->assertSame(0, $this->mails()->count(), 'lifting the pause does not replay what was skipped');
        $this->assertSame(['skipped'], ProgramNotification::query()->where('type', 'program_schedule_updated')->pluck('status')->unique()->all());
    }

    public function test_a_recipient_with_the_default_gets_both_the_mail_and_the_bell_and_the_types_stay_non_mandatory(): void
    {
        [, $inst] = $this->instructor();
        $c       = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $student = $this->register($c);
        Queue::fake([SendLoggedEmailJob::class]);

        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);

        $row = ProgramNotification::query()->where('type', 'program_schedule_updated')->where('recipient_user_id', $student->user_id)->sole();
        $this->assertSame('queued', $row->status);
        $this->assertContains($student->email, $this->mailedTo(ProgramScheduleUpdatedMail::class));
        $this->assertCount(1, $this->bells($student->user, 'program_schedule_updated'));

        // mandatory flags are unchanged: these three stay personal-choice, centrally pausable types
        foreach (['program_schedule_confirmed', 'program_schedule_updated', 'program_registration_confirmed'] as $type) {
            $this->assertFalse(EmailNotificationTypes::isMandatory($type), $type);
            $this->assertTrue(EmailNotificationTypes::isUserConfigurable($type), $type);
        }
        $this->assertSame(['password_reset', 'email_verification', 'account_created', 'temporary_password', 'ambassador_account_invitation', 'instructor_course_invitation'], EmailNotificationTypes::MANDATORY);
    }

    public function test_a_paused_registration_mail_is_skipped_by_the_sender_not_left_queued(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        EmailSetting::saveControls('program_registration_confirmed', paused: true);

        $student = $this->register($c);
        app(ProgramLifecycle::class)->registrationActivated($student);

        $row = ProgramNotification::query()->where('dedupe_key', 'reg:'.$student->id)->sole();
        $this->assertSame('skipped', $row->status);
        $this->assertSame('skipped_disabled', $row->error);
        $this->assertSame(0, $this->mails(ProgramRegistrationConfirmedMail::class)->count());
        $this->assertFalse(ProgramNotificationSender::claim($row), 'a skipped row is final');
    }

    // ── «published» means published or active ────────────────────────────────

    public function test_an_active_program_gets_its_schedule_mail_and_its_registrations_are_confirmed(): void
    {
        [$instUser, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);

        $c->update(['status' => 'active']);   // the legacy route's spelling of «published»

        $this->assertSame([$instUser->email], $this->mailedTo(ProgramScheduleConfirmedMail::class));
        $this->assertNotNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'));

        $late = $this->register($c);
        app(ProgramLifecycle::class)->registrationActivated($late);
        $this->assertSame([$late->email], $this->mailedTo(ProgramRegistrationConfirmedMail::class));
    }

    // ── no retroactive mail ──────────────────────────────────────────────────

    /** A program that was published, approved, given an instructor and had registrants BEFORE the journey existed: no state, no ledger. */
    private function runningBeforeTheJourney(string $status = 'published'): array
    {
        [$instUser, $inst] = $this->instructor();
        $c       = $this->workshop(['instructor_id' => $inst->id, 'status' => $status]);
        $student = $this->register($c);
        ProgramScheduleState::query()->delete();
        ProgramNotification::query()->delete();
        NotificationLog::query()->delete();
        PlatformNotification::query()->delete();
        Queue::fake([SendLoggedEmailJob::class]);

        return [$c, $instUser, $student];
    }

    public function test_a_running_program_edited_after_deploy_is_seeded_silently_and_only_later_edits_are_announced(): void
    {
        [$c, $instUser, $student] = $this->runningBeforeTheJourney();

        $c->update(['start_time' => '19:30', 'end_time' => '21:00']);   // the first edit the journey ever sees

        $this->assertSame(0, $this->mails()->count(), 'no «اعتُمد الجدول» for the instructor, no registration confirmation for the participant');
        $this->assertSame(0, PlatformNotification::query()->count());
        $state = ProgramScheduleState::query()->where('course_id', $c->id)->sole();
        $this->assertNotNull($state->confirmed_at);
        $this->assertSame(1, (int) $state->announced_version);
        $this->assertSame($state->schedule_hash, $state->announced_hash);
        $ledger = ProgramNotification::query()->sole();
        $this->assertSame('skipped', $ledger->status);
        $this->assertSame('backfilled', $ledger->error);

        $c->update(['start_time' => '20:30', 'end_time' => '22:00']);   // a LATER edit: the normal update, previous vs new

        $this->assertSame(collect([$instUser->email, $student->email])->sort()->values()->all(), $this->mailedTo(ProgramScheduleUpdatedMail::class));
        $this->assertSame(0, $this->mails(ProgramScheduleConfirmedMail::class)->count());
        $this->assertSame(0, $this->mails(ProgramRegistrationConfirmedMail::class)->count());
        $this->assertCount(1, $this->bells($student->user, 'program_schedule_updated'));
    }

    public function test_a_legacy_active_program_normalised_to_published_after_deploy_is_not_announced_as_new(): void
    {
        [$c] = $this->runningBeforeTheJourney('active');

        $c->update(['status' => 'published']);

        $this->assertSame(0, $this->mails()->count());
        $this->assertSame(1, (int) ProgramScheduleState::query()->where('course_id', $c->id)->value('announced_version'));
    }

    public function test_a_program_that_becomes_confirmable_after_the_journey_exists_still_gets_its_first_confirmation(): void
    {
        // a draft prepared long ago (complete schedule, instructor), published now: THIS save is what confirms it
        [$instUser, $inst] = $this->instructor();
        $prepared = $this->workshop(['instructor_id' => $inst->id]);
        $early    = $this->register($prepared);
        $prepared->update(['status' => 'published']);
        $this->assertSame([$instUser->email], $this->mailedTo(ProgramScheduleConfirmedMail::class));
        $this->assertSame([$early->email], $this->mailedTo(ProgramRegistrationConfirmedMail::class));

        // and the last missing piece may be the instructor, or a schedule that was incomplete
        [$u2, $i2] = $this->instructor('مدرب آخر');
        $noInstructor = $this->workshop(['status' => 'published', 'title' => 'بلا مدرب']);
        $noInstructor->update(['instructor_id' => $i2->id]);
        $noTimes = $this->workshop(['status' => 'published', 'instructor_id' => $i2->id, 'title' => 'بلا وقت', 'start_time' => null, 'end_time' => null]);
        $noTimes->update(['start_time' => '18:00', 'end_time' => '20:00']);

        $this->assertSame(collect([$instUser->email, $u2->email, $u2->email])->sort()->values()->all(), $this->mailedTo(ProgramScheduleConfirmedMail::class));
    }

    // ── retry across more than one delivery batch ────────────────────────────

    /**
     * A confirmed workshop with an instructor and 8 registrants whose schedule just moved: 9 announcement rows in THREE delivery chunks
     * of 3. The jobs are captured, not run.
     *
     * @return array{0: Course, 1: list<list<int>>, 2: list<User>} course, ledger ids per chunk, the 9 recipients (instructor first)
     */
    private function nineRecipientsInThreeChunks(): array
    {
        config(['program_journey.delivery_chunk' => 3]);
        [$instUser, $inst] = $this->instructor();
        $c     = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $users = [$instUser];
        for ($i = 0; $i < 8; $i++) {
            $users[] = $this->register($c)->user;
        }
        $this->holdTheQueue();
        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);
        app(ProgramLifecycle::class)->announce($c->id);

        $chunks = Queue::pushed(DeliverProgramNotificationsJob::class)->map(fn ($job) => array_values($job->notificationIds))->values()->all();
        $this->assertCount(3, $chunks);
        $this->assertSame([3, 3, 3], array_map('count', $chunks));

        return [$c, $chunks, $users];
    }

    private function runChunk(array $ids): void
    {
        (new DeliverProgramNotificationsJob($ids))->handle(app(ProgramLifecycle::class));
    }

    /** @return list<string> */
    private function emailsOf(array $ids): array
    {
        return ProgramNotification::query()->whereIn('id', $ids)->orderBy('id')->pluck('recipient_email')->all();
    }

    public function test_a_failure_in_two_of_three_chunks_is_retried_for_those_rows_only_and_nobody_gets_two_of_anything(): void
    {
        [$c, $chunks, $users] = $this->nineRecipientsInThreeChunks();
        $this->failFor = array_merge($this->emailsOf($chunks[1]), $this->emailsOf($chunks[2]));

        foreach ($chunks as $ids) {
            $this->runChunk($ids);
        }

        // the successful chunk: delivered, untouched from here on
        $ok = ProgramNotification::query()->whereIn('id', $chunks[0])->get();
        $this->assertSame(['queued'], $ok->pluck('status')->unique()->all());
        $this->assertSame([1], $ok->pluck('attempts')->map(fn ($a) => (int) $a)->unique()->all());
        $okLogs = $ok->pluck('notification_log_id', 'id')->all();
        $this->assertSame(3, $this->mails()->count());

        // the other two chunks: failed, attempts counted, nothing sent
        $bad = ProgramNotification::query()->whereIn('id', array_merge($chunks[1], $chunks[2]))->get();
        $this->assertCount(6, $bad);
        $this->assertSame(['failed'], $bad->pluck('status')->unique()->all());
        $this->assertSame(['dispatch_failed'], $bad->pluck('error')->unique()->all());
        $this->assertSame([1], $bad->pluck('attempts')->map(fn ($a) => (int) $a)->unique()->all());
        // every recipient already has the notice (it does not wait for the mail)
        $this->assertSame(9, PlatformNotification::query()->where('type', 'program_schedule_updated')->count());

        // the problem goes away: the sweep retries ONLY the failed rows
        $this->failFor = [];
        $this->travel(11)->minutes();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();

        $after = ProgramNotification::query()->whereIn('id', array_merge(...$chunks))->get()->keyBy('id');
        foreach ($chunks[0] as $id) {
            $this->assertSame(1, (int) $after[$id]->attempts, 'the successful chunk is not touched');
            $this->assertSame($okLogs[$id], $after[$id]->notification_log_id);
        }
        foreach (array_merge($chunks[1], $chunks[2]) as $id) {
            $this->assertSame('queued', $after[$id]->status);
            $this->assertSame(2, (int) $after[$id]->attempts);
        }
        $expected = collect($users)->pluck('email')->sort()->values()->all();
        $this->assertSame($expected, $this->mailedTo(ProgramScheduleUpdatedMail::class), 'exactly one mail per recipient');
        $this->assertSame(9, PlatformNotification::query()->where('type', 'program_schedule_updated')->count(), 'exactly one notice per recipient');
        $this->assertSame(9, PlatformNotification::query()->where('type', 'program_schedule_updated')->distinct()->count('user_id'));

        // and a further sweep (or a re-run of a job) changes nothing
        $this->travel(11)->minutes();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        $this->runChunk($chunks[1]);
        $this->assertSame(9, $this->mails()->count());
        $this->assertSame(9, PlatformNotification::query()->where('type', 'program_schedule_updated')->count());
    }

    public function test_rows_that_keep_failing_are_given_up_after_the_attempt_limit_and_stop(): void
    {
        [$c, $chunks, $users] = $this->nineRecipientsInThreeChunks();
        $this->failFor = array_merge($this->emailsOf($chunks[1]), $this->emailsOf($chunks[2]));
        foreach ($chunks as $ids) {
            $this->runChunk($ids);
        }

        // attempt 1 happened above; four more sweeps while it still fails make five
        for ($i = 2; $i <= ProgramNotificationSender::MAX_ATTEMPTS; $i++) {
            $this->travel(11)->minutes();
            $this->artisan('programs:reconcile-notifications')->assertSuccessful();
        }
        $failed = ProgramNotification::query()->whereIn('id', array_merge($chunks[1], $chunks[2]))->get();
        $this->assertSame([ProgramNotificationSender::MAX_ATTEMPTS], $failed->pluck('attempts')->map(fn ($a) => (int) $a)->unique()->all());
        $this->assertSame(['failed'], $failed->pluck('status')->unique()->all());

        // they stop: even once the problem is gone, a row out of attempts is not claimed again
        $this->failFor = [];
        $this->travel(11)->minutes();
        $this->artisan('programs:reconcile-notifications')->assertSuccessful()->expectsOutputToContain('gave up after 5 attempts: 6');
        $this->runChunk($chunks[1]);
        $this->assertSame(['failed'], ProgramNotification::query()->whereIn('id', array_merge($chunks[1], $chunks[2]))->pluck('status')->unique()->all());
        $this->assertSame(3, $this->mails()->count(), 'only the successful chunk was ever mailed');
        $this->assertSame(9, PlatformNotification::query()->where('type', 'program_schedule_updated')->count(), 'and still one notice each, never more');
    }
}
