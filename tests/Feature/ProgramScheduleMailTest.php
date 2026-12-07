<?php

namespace Tests\Feature;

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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The program journey's mail: WHEN a schedule is confirmed (published + finance ok + an instructor + a valid schedule), who is told,
 * once and only once, in whose timezone, and what a participant gets when their registration becomes active.
 *
 * Mail goes to a fake queue and is only RENDERED here, never sent; every address is fake.
 */
class ProgramScheduleMailTest extends TestCase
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

        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay(), 'email' => 'u'.(++$n).'@example.test'], $over));
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(string $tz = 'Asia/Riyadh', string $name = 'منى الخالدي'): array
    {
        $user = $this->user('instructor', ['name' => $name, 'timezone' => $tz]);
        $inst = Instructor::query()->create(['user_id' => $user->id, 'name' => $name, 'title' => 'مدرّبة', 'bio' => 'خبرة.']);

        return [$user, $inst];
    }

    /** A draft free one-session workshop: Wednesday 2027-03-10, 18:00-20:00 Netherlands time (CET, UTC+1). */
    private function workshop(array $over = []): Course
    {
        return Course::factory()->create(array_merge([
            'status' => 'draft', 'title' => 'ورشة الجدولة', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'start_date' => '2027-03-10', 'end_date' => '2027-03-10', 'start_time' => '18:00', 'end_time' => '20:00',
            'location_type' => 'online', 'meeting_link' => 'https://meet.example.test/secret-room', 'instructor_id' => null,
        ], $over));
    }

    private function paidWorkshop(array $over = []): Course
    {
        return $this->workshop(array_merge(['type' => 'paid', 'is_paid' => true, 'price' => 100, 'finance_approval_status' => 'pending'], $over));
    }

    /** A draft course with three meetings (already-UTC instants, the content-controller convention). */
    private function course(array $over = []): Course
    {
        $course = Course::factory()->create(array_merge([
            'status' => 'draft', 'title' => 'دورة الجداول', 'program_type' => 'course', 'location_type' => 'online',
            'meeting_link' => 'https://meet.example.test/secret-room', 'instructor_id' => null,
        ], $over));
        foreach ([['2027-03-10 17:00:00', '2027-03-10 19:00:00'], ['2027-03-17 17:00:00', '2027-03-17 19:00:00'], ['2027-03-24 16:00:00', '2027-03-24 18:00:00']] as $i => [$from, $to]) {
            $this->meeting($course, 'اللقاء '.($i + 1), $from, $to);
        }

        return $course;
    }

    private function meeting(Course $course, string $title, string $from, string $to): CourseSession
    {
        $session = CourseSession::query()->create(['course_id' => $course->id, 'title' => $title, 'start_at' => $from, 'end_at' => $to, 'status' => 'scheduled']);
        $svc = app(ProgramOccurrenceService::class);
        $svc->syncFromCourseSession($session, false);

        return $session;
    }

    /** What the write paths do after they save a session: sync it, tell the lifecycle. */
    private function moveSession(CourseSession $session, string $from, string $to, Course $course): void
    {
        $session->update(['start_at' => $from, 'end_at' => $to]);
        app(ProgramOccurrenceService::class)->syncFromCourseSession($session->fresh(), false);
        ProgramLifecycle::dispatchCourseChanged($course->fresh(), ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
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

    private function html(ProgramMailBase $m): string
    {
        return $m->render();
    }

    // ── confirmation: when, who, how many times ──────────────────────────────

    public function test_a_free_workshop_gets_exactly_one_confirmation_when_it_is_published(): void
    {
        [$instUser, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);

        $this->assertSame(0, $this->mails()->count(), 'a draft sends nothing');
        $c->update(['title' => 'ورشة الجدولة']);
        $c->update(['capacity' => 30]);
        $this->assertSame(0, $this->mails()->count(), 'draft saves send nothing');
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'));

        $c->update(['status' => 'published']);
        $this->assertCount(1, $this->mails(ProgramScheduleConfirmedMail::class));
        $c->update(['capacity' => 40]);
        $c->update(['status' => 'published']);
        app(ProgramLifecycle::class)->courseChanged($c->fresh(), ProgramLifecycle::CAUSE_PUBLISH);
        ProgramLifecycle::dispatchCourseChanged($c->fresh(), ProgramLifecycle::CAUSE_PUBLISH);
        $this->assertCount(1, $this->mails(), 'the same transition again does not send again');

        $mail = $this->mails()->first();
        $this->assertSame($instUser->email, $this->toOf($mail));
        $this->assertSame('تم نشر ورشة «ورشة الجدولة» وتأكيد موعدها', $mail->envelope()->subject);
        $this->assertNotNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'));
        $this->assertSame(1, ProgramNotification::query()->where('type', 'program_schedule_confirmed')->count());
    }

    public function test_the_confirmation_shows_the_time_in_the_instructors_own_zone_with_the_netherlands_time_beside_it(): void
    {
        [, $inst] = $this->instructor('Asia/Riyadh');
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $c->update(['status' => 'published']);

        $mail = $this->mails()->first();
        $html = $this->html($mail);
        $text = $mail->renderText();

        foreach ([$html, $text] as $body) {
            $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 20:00 إلى 22:00 — توقيت الرياض', $body, 'Riyadh = Netherlands + 2h in March');
            $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 18:00 إلى 20:00 — بتوقيت هولندا', $body);
            $this->assertStringNotContainsString('secret-room', $body, 'the external meeting link is never in the message');
        }
        $this->assertStringContainsString('https://app.emc.test/programs/'.$c->slug, $html);
        $this->assertSame(1, substr_count($html, '<img '), 'only the logo (no cover)');
        $this->assertMatchesRegularExpression('#>\s*مركز EMC\s*</div>#u', $html, 'the centre name is also plain text');
        $this->assertStringContainsString('فتح صفحة الورشة', $html);
        $this->assertStringContainsString('<a href="https://app.emc.test/programs/'.e($c->slug).'"', $html, 'the program name in the body links to its EMC page');
        $this->assertStringContainsString('إضافة إلى التقويم', $html);
        $this->assertStringContainsString('calendar.google.com/calendar/render', $html);
        $this->assertStringContainsString('signature=', $html);
        $this->assertCount(1, $mail->icsFiles);
        $this->assertStringContainsString('UID:emc-program-'.ProgramOccurrence::query()->where('course_id', $c->id)->value('id').'@emc.sa', array_values($mail->icsFiles)[0]);
    }

    public function test_paid_workshop_finance_approval_then_publish_sends_once_with_the_publish_wording(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->paidWorkshop(['instructor_id' => $inst->id]);

        $c->update(['finance_approval_status' => 'approved']);
        $this->assertSame(0, $this->mails()->count(), 'approval alone does not publish, so nothing is confirmed');

        $c->update(['status' => 'published']);
        $this->assertCount(1, $this->mails());
        $this->assertSame('تم نشر ورشة «ورشة الجدولة» وتأكيد موعدها', $this->mails()->first()->envelope()->subject);
    }

    public function test_paid_workshop_published_first_then_approved_uses_the_finance_wording_and_a_course_says_schedule(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->paidWorkshop(['instructor_id' => $inst->id]);
        $c->update(['status' => 'published']);
        $this->assertSame(0, $this->mails()->count(), 'published but finance has not approved: not confirmed');

        $c->update(['finance_approval_status' => 'approved']);
        $this->assertCount(1, $this->mails());
        $this->assertSame('تم اعتماد ورشة «ورشة الجدولة» وتأكيد موعدها', $this->mails()->first()->envelope()->subject);

        $course = $this->course(['type' => 'paid', 'is_paid' => true, 'price' => 100, 'finance_approval_status' => 'pending', 'instructor_id' => $inst->id, 'status' => 'published', 'title' => 'دورة مدفوعة']);
        $course->update(['finance_approval_status' => 'approved']);
        $this->assertSame('تم اعتماد دورة «دورة مدفوعة» وتأكيد جدولها', $this->mails()->last()->envelope()->subject);
        $html = $this->html($this->mails()->last());
        foreach (['اللقاء 1', 'اللقاء 2', 'اللقاء 3'] as $meeting) {
            $this->assertStringContainsString($meeting, $html, 'every meeting of a course is listed');
        }
        $this->assertCount(1, $this->mails()->last()->icsFiles);
        $this->assertSame(3, substr_count(array_values($this->mails()->last()->icsFiles)[0], 'BEGIN:VEVENT'), 'the course calendar carries every meeting');
    }

    public function test_an_instructor_assigned_after_publication_gets_the_confirmed_schedule_with_the_assignment_wording(): void
    {
        $c = $this->workshop(['status' => 'published']);
        $this->assertSame(0, $this->mails()->count(), 'no instructor yet: not confirmed');

        [$user, $inst] = $this->instructor();
        $c->update(['instructor_id' => $inst->id]);

        $this->assertCount(1, $this->mails());
        $this->assertSame('تم إسنادك إلى ورشة «ورشة الجدولة»، وهذا موعدها المؤكد', $this->mails()->first()->envelope()->subject);
        $this->assertSame($user->email, $this->toOf($this->mails()->first()));
    }

    public function test_an_invitation_accepted_on_a_draft_confirms_only_after_publication(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop();

        // what accepting an invitation does to a draft: assigns the instructor, then tells the journey
        $c->update(['instructor_id' => $inst->id]);
        ProgramLifecycle::dispatchCourseChanged($c->fresh(), ProgramLifecycle::CAUSE_INSTRUCTOR);
        $this->assertSame(0, $this->mails()->count());

        $c->update(['status' => 'published']);
        $this->assertCount(1, $this->mails());
        $this->assertSame('تم نشر ورشة «ورشة الجدولة» وتأكيد موعدها', $this->mails()->first()->envelope()->subject);
    }

    public function test_unpublishing_clears_the_confirmed_state_silently_and_republishing_does_not_send_the_same_schedule_again(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $c->update(['status' => 'published']);
        $this->assertCount(1, $this->mails());

        $c->update(['status' => 'draft']);
        $this->assertCount(1, $this->mails(), 'nothing is sent when the program stops being confirmed');
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'));

        $c->update(['status' => 'published']);
        $this->assertCount(1, $this->mails(), 'the ledger already holds this exact message');
        $this->assertNotNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'));
    }

    public function test_an_invalid_schedule_is_never_confirmed_and_sends_nothing(): void
    {
        [, $inst] = $this->instructor();
        // a legacy row: the end is before the start
        $c = $this->workshop(['instructor_id' => $inst->id, 'start_time' => '20:00', 'end_time' => '18:00']);
        $c->update(['status' => 'published']);

        $this->assertSame(0, $this->mails()->count());
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $c->id)->value('confirmed_at'));
    }

    public function test_the_ledger_holds_back_a_message_that_another_worker_already_recorded(): void
    {
        [$user, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);
        $hash = app(ProgramOccurrenceService::class)->scheduleHash($c);

        // a concurrent request / retry got there first
        ProgramNotification::query()->create([
            'course_id' => $c->id, 'type' => 'program_schedule_confirmed', 'recipient_user_id' => $user->id, 'recipient_email' => $user->email,
            'dedupe_key' => "confirm:{$c->id}:{$user->id}:v1", 'status' => 'queued',
        ]);
        $c->update(['status' => 'published']);

        $this->assertSame(0, $this->mails()->count());
        $this->assertSame(1, ProgramNotification::query()->count());
    }

    // ── schedule changes ─────────────────────────────────────────────────────

    /** @return array{0: Course, 1: User, 2: User, 3: User} */
    private function confirmedWorkshopWithRegistrants(): array
    {
        [$instUser, $inst] = $this->instructor('Asia/Riyadh');
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        $this->assertCount(1, $this->mails());

        $riyadh   = $this->user('student', ['name' => 'سارة', 'timezone' => 'Asia/Riyadh']);
        $auckland = $this->user('student', ['name' => 'ليلى', 'timezone' => 'Pacific/Auckland']);
        Registration::factory()->create(['course_id' => $c->id, 'user_id' => $riyadh->id, 'email' => $riyadh->email, 'full_name' => 'سارة', 'status' => 'registered']);
        Registration::factory()->create(['course_id' => $c->id, 'user_id' => $auckland->id, 'email' => $auckland->email, 'full_name' => 'ليلى', 'status' => 'payment_confirmed']);
        Registration::factory()->create(['course_id' => $c->id, 'user_id' => null, 'email' => 'guest@example.test', 'full_name' => 'ضيف', 'status' => 'registered']);
        Registration::factory()->create(['course_id' => $c->id, 'email' => 'pending@example.test', 'full_name' => 'معلّق', 'status' => 'pending_payment']);

        return [$c, $instUser, $riyadh, $auckland];
    }

    public function test_moving_a_confirmed_workshop_tells_the_instructor_and_every_active_registrant_previous_and_new_in_their_own_zone(): void
    {
        [$c, $instUser, $riyadh, $auckland] = $this->confirmedWorkshopWithRegistrants();
        Queue::fake([SendLoggedEmailJob::class]);   // forget the confirmation and the registration mail

        $c->update(['start_time' => '23:00', 'end_time' => '23:45']);

        $updates = $this->mails(ProgramScheduleUpdatedMail::class);
        $this->assertCount(4, $updates, 'instructor + three active registrants; the pending one is not told');
        $recipients = $updates->map(fn ($m) => $this->toOf($m))->sort()->values()->all();
        $this->assertSame(collect([$instUser->email, $riyadh->email, $auckland->email, 'guest@example.test'])->sort()->values()->all(), $recipients);
        $this->assertNotContains('pending@example.test', $recipients);

        $byTo = $updates->keyBy(fn ($m) => $this->toOf($m));

        // Riyadh (+2h in March): 18:00-20:00 became 23:00-23:45 Netherlands
        $riyadhHtml = $this->html($byTo[$riyadh->email]);
        $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 20:00 إلى 22:00 — توقيت الرياض', $riyadhHtml, 'previous');
        $this->assertStringContainsString('الخميس 11 مارس 2027، من 01:00 إلى 01:45 — توقيت الرياض', $riyadhHtml, 'new, on the next calendar day for them');
        $this->assertStringContainsString('كان:', $riyadhHtml);
        $this->assertStringContainsString('أصبح:', $riyadhHtml);
        $this->assertStringContainsString('يختلف التاريخ عن تاريخك المحلي', $riyadhHtml);

        // Auckland (NZDT, +13h): the day itself differs from the Netherlands day
        $aucklandText = $byTo[$auckland->email]->renderText();
        $this->assertStringContainsString('الخميس 11 مارس 2027، من 06:00 إلى 08:00 — توقيت أوكلاند', $aucklandText, 'previous');
        $this->assertStringContainsString('الخميس 11 مارس 2027، من 11:00 إلى 11:45 — توقيت أوكلاند', $aucklandText);
        $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 23:00 إلى 23:45 — بتوقيت هولندا', $aucklandText, 'the Netherlands time the program is defined in');

        // a guest with no saved zone: the Netherlands time, named explicitly
        $guest = $byTo['guest@example.test'];
        $guestHtml = $this->html($guest);
        $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 18:00 إلى 20:00 — بتوقيت هولندا', $guestHtml);
        $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 23:00 إلى 23:45 — بتوقيت هولندا', $guestHtml);
        $this->assertStringContainsString('لم تحدّد منطقتك الزمنية في حسابك، لذلك نعرض المواعيد بتوقيت هولندا', $guestHtml);

        foreach ($updates as $mail) {
            $this->assertStringContainsString('إن كنت أضفت الموعد يدويًا من قبل فلن يتحدّث تلقائيًا؛ افتح ملف التحديث الجديد لاستبداله.', $this->html($mail));
            $this->assertStringContainsString('إن كنت أضفت الموعد يدويًا من قبل فلن يتحدّث تلقائيًا؛ افتح ملف التحديث الجديد لاستبداله.', $mail->renderText());
            $this->assertSame('تحديث موعد ورشة «ورشة الجدولة»', $mail->envelope()->subject);
            $this->assertStringNotContainsString('secret-room', $this->html($mail));
            $this->assertCount(1, $mail->icsFiles, 'the updated .ics travels with the message');
            $this->assertStringContainsString('SEQUENCE:1', array_values($mail->icsFiles)[0], 'a higher SEQUENCE replaces the calendar entry');
        }

        // doing the same thing again changes nothing
        $c->update(['start_time' => '23:00', 'end_time' => '23:45']);
        ProgramLifecycle::dispatchCourseChanged($c->fresh(), ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        app(ProgramLifecycle::class)->courseChanged($c->fresh(), ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        $this->assertCount(4, $this->mails(ProgramScheduleUpdatedMail::class));
    }

    public function test_a_title_or_capacity_change_on_a_confirmed_program_sends_no_update(): void
    {
        [$c] = $this->confirmedWorkshopWithRegistrants();
        Queue::fake([SendLoggedEmailJob::class]);

        $c->update(['title' => 'عنوان آخر', 'capacity' => 99]);

        $this->assertSame(0, $this->mails()->count());
    }

    public function test_a_new_instructor_after_a_schedule_change_gets_the_current_schedule_once_and_the_old_one_nothing_more(): void
    {
        [$c, $oldUser] = $this->confirmedWorkshopWithRegistrants();
        $c->update(['start_time' => '19:00', 'end_time' => '21:00']);
        Queue::fake([SendLoggedEmailJob::class]);

        [$newUser, $newInst] = $this->instructor('Africa/Cairo', 'خالد');
        $c->update(['instructor_id' => $newInst->id]);

        $this->assertCount(1, $this->mails(), 'only the new instructor');
        $mail = $this->mails()->first();
        $this->assertInstanceOf(ProgramScheduleConfirmedMail::class, $mail);
        $this->assertSame($newUser->email, $this->toOf($mail));
        $this->assertStringContainsString('تم إسنادك إلى ورشة', $mail->envelope()->subject);
        $this->assertStringContainsString('من 20:00 إلى 22:00 — توقيت القاهرة', $this->html($mail), 'Cairo = Netherlands + 1h in March (CET)');

        $c->update(['capacity' => 77]);
        app(ProgramLifecycle::class)->courseChanged($c->fresh(), ProgramLifecycle::CAUSE_INSTRUCTOR);
        $this->assertCount(1, $this->mails(), 'once');
        $this->assertNotContains($oldUser->email, $this->mails()->map(fn ($m) => $this->toOf($m))->all());
    }

    public function test_a_cancelled_meeting_of_a_course_is_announced_as_cancelled_and_a_moved_one_shows_both_times(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->course(['instructor_id' => $inst->id]);
        $c->update(['status' => 'published']);
        $this->assertCount(1, $this->mails(ProgramScheduleConfirmedMail::class));

        $member = $this->user('student', ['timezone' => 'Asia/Riyadh']);
        Registration::factory()->create(['course_id' => $c->id, 'user_id' => $member->id, 'email' => $member->email, 'status' => 'registered']);
        Queue::fake([SendLoggedEmailJob::class]);

        $sessions = CourseSession::query()->where('course_id', $c->id)->orderBy('start_at')->get();
        // meeting 2 is cancelled, meeting 1 moves one hour later
        $sessions[1]->update(['status' => 'cancelled']);
        app(ProgramOccurrenceService::class)->syncFromCourseSession($sessions[1]->fresh(), false);
        $this->moveSession($sessions[0], '2027-03-10 18:00:00', '2027-03-10 20:00:00', $c);

        $updates = $this->mails(ProgramScheduleUpdatedMail::class);
        $this->assertCount(2, $updates, 'instructor + the registrant');
        $html = $this->html($updates->first(fn ($m) => $this->toOf($m) === $member->email));
        $this->assertStringContainsString('أُلغي هذا اللقاء', $html);
        $this->assertStringContainsString('اللقاء 2', $html);
        $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 20:00 إلى 22:00 — توقيت الرياض', $html, 'meeting 1 before');
        $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 21:00 إلى 23:00 — توقيت الرياض', $html, 'meeting 1 after');
        $this->assertStringContainsString('الجدول الحالي', $html);
        $ics = array_values($updates->first()->icsFiles)[0];
        $this->assertStringContainsString('STATUS:CANCELLED', $ics);
        $this->assertSame(3, substr_count($ics, 'BEGIN:VEVENT'), 'the cancelled meeting is in the file as cancelled, so calendars remove it');
    }

    // ── participant confirmation ─────────────────────────────────────────────

    public function test_a_free_registration_sends_one_confirmation_with_the_details_how_to_join_and_calendar_buttons(): void
    {
        [, $inst] = $this->instructor('Asia/Riyadh', 'منى الخالدي');
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);
        Queue::fake([SendLoggedEmailJob::class]);

        $student = $this->user('student', ['name' => 'سارة', 'timezone' => 'Asia/Riyadh']);
        $reg = Registration::factory()->create(['course_id' => $c->id, 'user_id' => $student->id, 'email' => $student->email, 'full_name' => 'سارة', 'status' => 'registered']);

        $this->assertCount(1, $this->mails());
        $mail = $this->mails()->first();
        $this->assertInstanceOf(ProgramRegistrationConfirmedMail::class, $mail);
        $this->assertSame($student->email, $this->toOf($mail));
        $this->assertSame('تأكيد تسجيلك في ورشة «ورشة الجدولة»', $mail->envelope()->subject);

        $html = $this->html($mail);
        foreach ([$html, $mail->renderText()] as $body) {
            $this->assertStringContainsString('ورشة الجدولة', $body);
            $this->assertStringContainsString('المدرّب: ', $body);
            $this->assertStringContainsString('منى الخالدي', $body);
            $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 20:00 إلى 22:00 — توقيت الرياض', $body);
            $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 18:00 إلى 20:00 — بتوقيت هولندا', $body);
            $this->assertStringContainsString('انضم من صفحة البرنامج في EMC', $body);
            $this->assertStringContainsString('https://app.emc.test/programs/'.$c->slug, $body);
            $this->assertStringContainsString('فتح صفحة الورشة', $body);
            $this->assertStringContainsString('إضافة إلى التقويم', $body);
            $this->assertStringContainsString('calendar.google.com/calendar/render', $body);
            $this->assertStringContainsString('/api/calendar/programs/'.$c->id.'/occurrences/', $body);
            $this->assertStringNotContainsString('secret-room', $body, 'never the external meeting link');
            $this->assertStringNotContainsString('meet.example.test', $body);
        }
        $this->assertCount(1, $mail->icsFiles);

        // saving the same registration again (a note, a name) does not send again
        $reg->update(['notes' => 'ملاحظة']);
        $reg->update(['status' => 'registered']);
        app(ProgramLifecycle::class)->registrationActivated($reg->fresh());
        $this->assertCount(1, $this->mails());
        $this->assertSame(1, ProgramNotification::query()->where('dedupe_key', 'reg:'.$reg->id)->count());
    }

    public function test_a_paid_registration_is_confirmed_when_payment_confirms_it_not_before_and_only_once(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->paidWorkshop(['instructor_id' => $inst->id, 'status' => 'published', 'finance_approval_status' => 'approved']);
        Queue::fake([SendLoggedEmailJob::class]);

        $reg = Registration::factory()->create(['course_id' => $c->id, 'email' => 'payer@example.test', 'full_name' => 'دافع', 'status' => 'pending_payment']);
        $this->assertSame(0, $this->mails()->count(), 'unpaid: no confirmation');

        // the webhook / a manual payment / an admin action all move the model to an active status through save()
        $reg->update(['status' => 'registered']);
        $this->assertCount(1, $this->mails());
        $reg->update(['status' => 'payment_confirmed']);
        $this->assertCount(1, $this->mails(), 'registered -> payment confirmed is the same participant, the same message');
        $this->assertSame('payer@example.test', $this->toOf($this->mails()->first()));

        // a guest has no saved zone: Netherlands time, said out loud
        $html = $this->html($this->mails()->first());
        $this->assertStringContainsString('الأربعاء 10 مارس 2027، من 18:00 إلى 20:00 — بتوقيت هولندا', $html);
        $this->assertStringContainsString('لم تحدّد منطقتك الزمنية في حسابك', $html);
    }

    public function test_an_in_person_program_shows_the_venue_and_no_join_link(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published', 'location_type' => 'offline', 'location' => 'قاعة التدريب — أمستردام']);
        Queue::fake([SendLoggedEmailJob::class]);

        Registration::factory()->create(['course_id' => $c->id, 'email' => 'walk@example.test', 'full_name' => 'زائر', 'status' => 'registered']);

        $html = $this->html($this->mails()->first());
        $this->assertStringContainsString('المكان: قاعة التدريب — أمستردام', $html);
        $this->assertStringContainsString('حضوري', $html);
        $this->assertStringNotContainsString('انضم من صفحة البرنامج في EMC', $html);
        $this->assertStringContainsString('LOCATION:', array_values($this->mails()->first()->icsFiles)[0]);
    }

    public function test_a_registration_for_a_course_lists_every_meeting_and_attaches_the_course_calendar(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->course(['instructor_id' => $inst->id, 'status' => 'published']);
        ProgramLifecycle::dispatchCourseChanged($c->fresh(), ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);   // what the session write paths do
        $this->assertCount(1, $this->mails(ProgramScheduleConfirmedMail::class));
        Queue::fake([SendLoggedEmailJob::class]);

        $student = $this->user('student', ['timezone' => 'Europe/Amsterdam']);
        Registration::factory()->create(['course_id' => $c->id, 'user_id' => $student->id, 'email' => $student->email, 'status' => 'registered']);

        $mail = $this->mails()->first();
        $this->assertSame('تأكيد تسجيلك في دورة «دورة الجداول»', $mail->envelope()->subject);
        $html = $this->html($mail);
        foreach (['اللقاء 1', 'اللقاء 2', 'اللقاء 3'] as $meeting) {
            $this->assertStringContainsString($meeting, $html);
        }
        $this->assertStringContainsString('من 18:00 إلى 20:00 — توقيت هولندا', $html, 'a recipient in the Netherlands zone reads it as is');
        $this->assertStringContainsString('/api/calendar/programs/'.$c->id.'.ics', str_replace('%2F', '/', $html), 'the confirmed course has its signed course calendar');
        $this->assertSame(3, substr_count(array_values($mail->icsFiles)[0], 'BEGIN:VEVENT'));
        $this->assertStringContainsString('إضافة هذا اللقاء إلى Google Calendar', $html);
    }

    public function test_no_message_for_a_registration_of_a_program_with_no_schedule_or_an_unpublished_one(): void
    {
        $recorded = Course::factory()->create(['status' => 'published', 'program_type' => 'course', 'title' => 'دورة مسجّلة']);
        $draft = $this->workshop(['status' => 'draft']);
        Queue::fake([SendLoggedEmailJob::class]);

        Registration::factory()->create(['course_id' => $recorded->id, 'email' => 'a@example.test', 'status' => 'registered']);
        Registration::factory()->create(['course_id' => $draft->id, 'email' => 'b@example.test', 'status' => 'registered']);

        $this->assertSame(0, $this->mails()->count());
    }

    // ── safety ───────────────────────────────────────────────────────────────

    public function test_a_failure_in_the_lifecycle_never_breaks_saving_the_course(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id]);

        // an instructor with an unusable address: nothing is sent, nothing throws
        User::query()->where('id', $inst->user_id)->update(['email' => 'not-an-address']);
        $c->update(['status' => 'published']);

        $this->assertSame('published', $c->fresh()->status);
        $this->assertSame(0, NotificationLog::query()->where('type', 'program_schedule_confirmed')->count());
    }

    public function test_a_queued_message_survives_serialization_and_renders_the_same_with_its_calendar_file(): void
    {
        [, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);

        $mail = $this->mails()->first();
        $restored = unserialize(serialize($mail));

        $this->assertSame($mail->render(), $restored->render());
        $this->assertSame($mail->envelope()->subject, $restored->envelope()->subject);
        $attachments = $restored->attachments();
        $this->assertCount(1, $attachments);
        $this->assertSame(\App\Services\ProgramMailBuilder::calendarFileName($c), $attachments[0]->as);
        $this->assertStringEndsWith('.ics', $attachments[0]->as);
        $this->assertStringNotContainsString('emc-program-', $attachments[0]->as, 'the file is named after the program');
    }

    public function test_every_program_message_type_is_recorded_in_the_ledger_and_the_notification_log(): void
    {
        [$instUser, $inst] = $this->instructor();
        $c = $this->workshop(['instructor_id' => $inst->id, 'status' => 'published']);

        $row = ProgramNotification::query()->where('type', 'program_schedule_confirmed')->firstOrFail();
        $this->assertSame($instUser->id, (int) $row->recipient_user_id);
        $this->assertNotNull($row->notification_log_id);
        $this->assertSame('queued', $row->status);
        $this->assertSame(1, NotificationLog::query()->where('type', 'program_schedule_confirmed')->where('related_course_id', $c->id)->count());
        $this->assertIsArray($row->payload['schedule']);
    }
}
