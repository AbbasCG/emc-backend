<?php

namespace Tests\Feature;

use App\Mail\ProgramEvaluationInviteMail;
use App\Mail\ProgramMailBase;
use App\Mail\ProgramRegistrationConfirmedMail;
use App\Mail\ProgramScheduleConfirmedMail;
use App\Mail\ProgramScheduleUpdatedMail;
use App\Models\Attendance;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\LmsSession;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProgramAttendance;
use App\Models\ProgramEvaluationInvitation;
use App\Models\ProgramEvaluationResponse;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramNotification;
use App\Models\ProgramOccurrence;
use App\Models\ProgramScheduleState;
use App\Models\Registration;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

/**
 * THE WHOLE PROGRAM JOURNEY, through the real HTTP API with real Sanctum users, a real (sync) queue and the mail fake:
 * create -> assign -> publish -> register -> share/join -> attendance -> approval -> evaluation -> admin overview, for a free workshop,
 * a paid workshop and a three-meeting course, plus schedule changes, a new instructor, daylight-saving edges, legacy invalid
 * schedules and the «the external meeting link never leaks» spot checks.
 *
 * Time is Carbon's test clock (UTC). Mail goes through the real EmailService/SendLoggedEmailJob (sync queue) into Mail::fake(), so what
 * is asserted is what each recipient would really receive: subject, local-time wording, calendar attachment, links.
 *
 * Calendar used by most scenarios: Monday 2026-12-14, 18:00-20:00 Netherlands time (CET, UTC+1) = 17:00-19:00 UTC
 *   Asia/Riyadh      UTC+3  -> same day 20:00-22:00
 *   Africa/Cairo     UTC+2  -> same day 19:00-21:00
 *   Pacific/Auckland UTC+13 -> NEXT day (Tuesday 15) 06:00-08:00
 */
class ProgramJourneyEndToEndTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/room/SECRET-LINK-9f3a';

    private const SESSION_LINK = 'https://meet.example.test/room/SECRET-SESSION-LINK-77b1';

    /** @var list<array{method: string, uri: string, status: int, body: string}> responses of the calls made through pub() */
    private array $publicBodies = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        // round 8: evaluation sending is off by default (program_journey.evaluations_auto_send); these tests run the real command on purpose
        config(['program_journey.evaluations_auto_send' => true]);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        Mail::fake();
        config(['program_journey.frontend_url' => 'https://app.emc.test']);
        $this->at('2026-12-07 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        $this->restoreStripe();
        parent::tearDown();
    }

    // ══ plumbing ═════════════════════════════════════════════════════════════

    private function at(string $utc): void
    {
        $t = CarbonImmutable::parse($utc, 'UTC');
        Carbon::setTestNow($t);
        CarbonImmutable::setTestNow($t);
    }

    private function user(string $role, array $over = []): User
    {
        $n = ++$this->seq;

        return User::factory()->create(array_merge([
            'role' => $role, 'is_active' => true, 'email_verified_at' => '2026-01-01 00:00:00',
            'email' => "e2e{$n}@example.test", 'name' => "E2E {$role} {$n}",
        ], $over));
    }

    private function manager(): User
    {
        return $this->user('programs_manager', ['name' => 'مدير البرامج']);
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(string $tz, string $name): array
    {
        $user = $this->user('instructor', ['name' => $name, 'timezone' => $tz]);
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $name, 'title' => 'مدرّب', 'bio' => 'خبرة.']);

        return [$user, $profile];
    }

    private function student(string $name, ?string $tz = null): User
    {
        return $this->user('student', ['name' => $name, 'timezone' => $tz]);
    }

    /** A request made as someone (null = a visitor). Not recorded. */
    private function api(?User $as, string $method, string $uri, array $data = []): TestResponse
    {
        $this->actAs($as);

        return $this->json($method, $uri, $data);
    }

    /** A request a visitor / participant makes: the body is recorded for the «no meeting link leaks» checks. */
    private function pub(?User $as, string $method, string $uri, array $data = []): TestResponse
    {
        $response = $this->api($as, $method, $uri, $data);
        $this->publicBodies[] = ['method' => $method, 'uri' => $uri, 'status' => $response->status(), 'body' => (string) $response->getContent()];

        return $response;
    }

    private function actAs(?User $user): void
    {
        $this->app['auth']->forgetGuards();
        if ($user !== null) {
            Sanctum::actingAs($user);
        }
    }

    // ── mail ─────────────────────────────────────────────────────────────────

    private const PROGRAM_MAILS = [ProgramScheduleConfirmedMail::class, ProgramScheduleUpdatedMail::class, ProgramRegistrationConfirmedMail::class, ProgramEvaluationInviteMail::class];

    /** @return Collection<int, \Illuminate\Mail\Mailable> */
    private function allProgramMail(): Collection
    {
        return collect(self::PROGRAM_MAILS)->flatMap(fn (string $class) => Mail::sent($class))->values();
    }

    /** @return Collection<int, \Illuminate\Mail\Mailable> */
    private function sent(string $class, ?User $to = null): Collection
    {
        return Mail::sent($class)->filter(fn ($m) => $to === null || $m->hasTo($to->email))->values();
    }

    private function onlyMail(string $class, User $to): \Illuminate\Mail\Mailable
    {
        $found = $this->sent($class, $to);
        $this->assertCount(1, $found, class_basename($class).' to '.$to->email);

        return $found->first();
    }

    private function forgetMail(): void
    {
        Mail::fake();
    }

    private function html(\Illuminate\Mail\Mailable $mail): string
    {
        return $mail->render();
    }

    private function ics(ProgramMailBase $mail): string
    {
        $files = array_values($mail->icsFiles);
        $this->assertNotEmpty($files, 'the message carries a calendar file');

        return $files[0];
    }

    /** What a recipient reads for one meeting: «الاثنين 14 ديسمبر 2026، من 20:00 إلى 22:00 — توقيت الرياض». */
    private function when(string $day, string $dateLabel, string $from, string $to, string $zone): string
    {
        return "{$day} {$dateLabel}، من {$from} إلى {$to} — {$zone}";
    }

    /** @return list<string> signed calendar URLs found in a message body */
    private function calendarUrls(\Illuminate\Mail\Mailable $mail): array
    {
        preg_match_all('#https?://[^\s"\'<>]+/api/calendar/programs/[^\s"\'<>]+#', html_entity_decode($this->html($mail)), $m);

        return array_values(array_unique($m[0]));
    }

    // ── program builders (all through the real admin API) ───────────────────

    private function workshopPayload(string $title, array $over = []): array
    {
        return array_merge([
            'title' => $title, 'description' => 'وصف الورشة', 'short_description' => 'نبذة', 'program_type' => 'one_session',
            'session_format' => 'workshop_single_session', 'type' => 'free', 'location_type' => 'online', 'meeting_link' => self::LINK,
            'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'start_time' => '18:00', 'end_time' => '20:00',
            'capacity' => 30, 'registration_open' => true, 'status' => 'draft',
        ], $over);
    }

    /** @return array{0: int, 1: string} course id + slug of a workshop created through POST /api/admin/courses */
    private function createWorkshop(User $manager, string $title, array $over = []): array
    {
        $r = $this->api($manager, 'POST', '/api/admin/courses', $this->workshopPayload($title, $over))->assertCreated();

        return [(int) $r->json('data.id'), (string) $r->json('data.slug')];
    }

    private function assign(User $manager, int $courseId, Instructor $instructor): TestResponse
    {
        return $this->api($manager, 'POST', "/api/admin/courses/{$courseId}/assign-instructor", ['instructor_id' => $instructor->id])->assertOk();
    }

    private function publish(User $manager, int $courseId): TestResponse
    {
        return $this->api($manager, 'PUT', "/api/admin/courses/{$courseId}", ['status' => 'published']);
    }

    private function register(User $student, int $courseId): TestResponse
    {
        return $this->api($student, 'POST', "/api/courses/{$courseId}/register", [])->assertCreated();
    }

    private function occurrenceOf(int $courseId, int $sequence = 1): ProgramOccurrence
    {
        return ProgramOccurrence::query()->where('course_id', $courseId)->where('sequence', $sequence)->firstOrFail();
    }

    /** A published free workshop with an assigned instructor, built only through the API. @return array{0: int, 1: string, 2: User, 3: Instructor, 4: User} */
    private function confirmedWorkshop(string $title, string $instructorTz = 'Asia/Riyadh'): array
    {
        $manager = $this->manager();
        [$instUser, $inst] = $this->instructor($instructorTz, 'منى الخالدي');
        [$id, $slug] = $this->createWorkshop($manager, $title);
        $this->assign($manager, $id, $inst);
        $this->publish($manager, $id)->assertOk();

        return [$id, $slug, $instUser, $inst, $manager];
    }

    private function evalRun(): void
    {
        $this->artisan('programs:send-evaluations')->assertSuccessful();
    }

    private function validAnswers(): array
    {
        return [
            'overall_rating' => 5, 'course_content_rating' => 4, 'instructor_rating' => 5, 'organization_rating' => 4,
            'difficulty_level' => 'متوسط', 'what_did_you_like' => 'التطبيق العملي', 'what_can_be_improved' => 'وقت أطول',
            'would_recommend' => true,
        ];
    }

    private function tokenOf(ProgramEvaluationInviteMail $mail): string
    {
        $this->assertMatchesRegularExpression('#/evaluate\#t=([A-Za-z0-9]{48})$#', $mail->evaluateUrl);
        preg_match('#\#t=([A-Za-z0-9]{48})$#', $mail->evaluateUrl, $m);

        return $m[1];
    }

    // ── leak checks ──────────────────────────────────────────────────────────

    /** Every message and calendar file sent so far: the external meeting links appear in none of them. */
    private function assertNoMeetingLinkInAnyMail(): void
    {
        foreach ($this->allProgramMail() as $mail) {
            $bodies = [$this->html($mail)];
            if ($mail instanceof ProgramMailBase) {
                $bodies[] = $mail->renderText();
                $bodies = array_merge($bodies, array_values($mail->icsFiles));
            }
            foreach ($bodies as $body) {
                foreach (['SECRET-LINK', 'SECRET-SESSION-LINK', 'meet.example.test'] as $needle) {
                    $this->assertStringNotContainsString($needle, $body, class_basename($mail).' leaks the meeting link');
                }
            }
        }
    }

    /** The external link left the server ONLY in a successful join POST. */
    private function assertMeetingLinkOnlyInJoins(): void
    {
        $this->assertNotEmpty($this->publicBodies);
        foreach ($this->publicBodies as $call) {
            $isJoin = $call['method'] === 'POST' && str_ends_with($call['uri'], '/join') && $call['status'] === 200;
            if ($isJoin) {
                continue;
            }
            foreach (['SECRET-LINK', 'SECRET-SESSION-LINK', 'meet.example.test'] as $needle) {
                $this->assertStringNotContainsString($needle, $call['body'], "{$call['method']} {$call['uri']} ({$call['status']}) leaks the meeting link");
            }
        }
    }

    // ══ A. FREE WORKSHOP: the whole journey ═════════════════════════════════

    public function test_a_free_workshop_runs_the_whole_journey_from_creation_to_evaluation_results(): void
    {
        $manager = $this->manager();
        [$instUser, $inst] = $this->instructor('Asia/Riyadh', 'منى الخالدي');
        $riyadh = $this->student('سارة', 'Asia/Riyadh');
        $auckland = $this->student('ليلى', 'Pacific/Auckland');

        // ── create as a draft: the schedule truth exists (Amsterdam winter 18:00-20:00 = 17:00-19:00 UTC), nobody is told anything ──
        [$id, $slug] = $this->createWorkshop($manager, 'E2E Free Workshop');
        $occ = $this->occurrenceOf($id);
        $this->assertSame('2026-12-14 17:00:00', $occ->starts_at->clone()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 19:00:00', $occ->ends_at->clone()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('draft', Course::query()->findOrFail($id)->status);
        $this->assertCount(0, $this->allProgramMail(), 'creating a draft sends nothing');

        // ── assigning the instructor to a draft, and more draft saves: still nothing ──
        $this->assign($manager, $id, $inst);
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['capacity' => 25])->assertOk();
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['title' => 'E2E Free Workshop', 'status' => 'draft'])->assertOk();
        $this->assertCount(0, $this->allProgramMail(), 'draft saves and the assignment send no schedule mail');
        $this->assertSame(0, ProgramNotification::query()->count());
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $id)->value('confirmed_at'));

        // a draft is not public
        $this->pub(null, 'GET', "/api/programs/{$slug}/share")->assertNotFound();

        // ── publish: exactly ONE instructor confirmation, in the instructor's own zone, with a stable calendar file ──
        $this->publish($manager, $id)->assertOk()->assertJsonPath('data.status', 'published');
        $confirmed = $this->onlyMail(ProgramScheduleConfirmedMail::class, $instUser);
        $this->assertCount(1, $this->allProgramMail());
        $this->assertSame('تم نشر ورشة «E2E Free Workshop» وتأكيد موعدها', $confirmed->envelope()->subject, 'publish wording');

        $html = $this->html($confirmed);
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $html, 'Riyadh = Netherlands + 2h in winter');
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '18:00', '20:00', 'بتوقيت هولندا'), $html);
        $this->assertStringContainsString("https://app.emc.test/programs/{$slug}", $html, 'the EMC page, not the meeting');
        $uid = 'UID:emc-program-'.$occ->id.'@emc.sa';
        $ics = $this->ics($confirmed);
        $this->assertStringContainsString($uid, $ics);
        $this->assertStringContainsString('SEQUENCE:0', $ics);
        $this->assertStringNotContainsString('SECRET-LINK', $ics);
        $this->assertSame(1, ProgramNotification::query()->where('type', 'program_schedule_confirmed')->count());
        $this->assertNotNull(ProgramScheduleState::query()->where('course_id', $id)->value('confirmed_at'));

        // the signed calendar links in the message work, and a tampered one does not
        $links = collect($this->calendarUrls($confirmed))->first(fn (string $u) => str_contains($u, "/occurrences/{$occ->id}.ics"));
        $this->assertNotNull($links, 'the message carries a signed occurrence calendar link');
        $file = $this->api(null, 'GET', $links)->assertOk();
        $this->assertStringContainsString('text/calendar', (string) $file->headers->get('Content-Type'));
        $this->assertStringContainsString($uid, (string) $file->getContent());
        $this->assertStringNotContainsString('SECRET-LINK', (string) $file->getContent());

        // saving or publishing again changes nothing and sends nothing more
        $this->publish($manager, $id)->assertOk();
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['capacity' => 40, 'status' => 'published'])->assertOk();
        $this->assign($manager, $id, $inst);
        $this->assertCount(1, $this->allProgramMail(), 're-saving / re-publishing / re-assigning sends nothing more');

        // ── a visitor sees the public page and is asked to log in ──
        $share = $this->pub(null, 'GET', "/api/programs/{$slug}/share")->assertOk()
            ->assertJsonPath('program.kind', 'workshop')->assertJsonPath('program.slug', $slug)
            ->assertJsonPath('viewer.authenticated', false)->assertJsonPath('action.type', 'login')
            ->assertJsonPath('occurrences.0.starts_at_utc', '2026-12-14T17:00:00Z')->assertJsonPath('occurrences.0.ends_at_utc', '2026-12-14T19:00:00Z')
            ->assertJsonPath('occurrences.0.code', $occ->code)
            ->assertJsonPath('links.share_url', "https://app.emc.test/programs/{$slug}");
        $this->assertStringStartsWith('2026-12-14T18:00:00', (string) $share->json('occurrences.0.starts_at_nl'));
        $this->assertStringContainsString('+01:00', (string) $share->json('occurrences.0.starts_at_nl'), 'winter offset');
        $this->pub(null, 'POST', "/api/programs/{$slug}/join")->assertUnauthorized();

        // ── the first student registers (free): ONE registration mail with the EMC link and calendar buttons, never the meeting link ──
        $this->register($riyadh, $id)->assertJsonPath('registration.status', 'registered');
        $regMail = $this->onlyMail(ProgramRegistrationConfirmedMail::class, $riyadh);
        $this->assertSame('تأكيد تسجيلك في ورشة «E2E Free Workshop»', $regMail->envelope()->subject);
        $regHtml = $this->html($regMail);
        $this->assertStringContainsString("https://app.emc.test/programs/{$slug}", $regHtml);
        $this->assertStringContainsString('فتح صفحة الورشة', $regHtml);
        $this->assertStringContainsString('إضافة إلى التقويم', $regHtml);
        $this->assertStringContainsString('calendar.google.com/calendar/render', $regHtml);
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $regHtml);
        $this->assertStringContainsString($uid, $this->ics($regMail), 'same UID as the instructor message: one stable calendar entry');
        $this->assertStringNotContainsString('SECRET-LINK', $regHtml);
        $this->assertStringNotContainsString('meet.example.test', $regHtml);

        // the second student lives in Auckland: the meeting falls on the NEXT calendar day for her
        $this->register($auckland, $id);
        $aucklandMail = $this->onlyMail(ProgramRegistrationConfirmedMail::class, $auckland);
        $this->assertStringContainsString($this->when('الثلاثاء', '15 ديسمبر 2026', '06:00', '08:00', 'توقيت أوكلاند'), $this->html($aucklandMail));
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '18:00', '20:00', 'بتوقيت هولندا'), $this->html($aucklandMail), 'and the Netherlands time beside it');
        $this->assertCount(3, $this->allProgramMail(), '1 confirmation + 2 registrations');

        // registering twice is refused and does not send again
        $this->api($riyadh, 'POST', "/api/courses/{$id}/register", [])->assertStatus(409);
        $this->assertCount(3, $this->allProgramMail());

        // ── share page, per viewer ──
        $stranger = $this->student('غريب', 'Asia/Dubai');
        $this->pub($stranger, 'GET', "/api/programs/{$slug}/share")->assertOk()
            ->assertJsonPath('viewer.authenticated', true)->assertJsonPath('viewer.timezone', 'Asia/Dubai')->assertJsonPath('viewer.needs_timezone', false)
            ->assertJsonPath('viewer.registration_status', null)->assertJsonPath('action.type', 'register');
        $noZone = $this->student('بلا منطقة', null);
        $this->pub($noZone, 'GET', "/api/programs/{$slug}/share")->assertOk()->assertJsonPath('viewer.needs_timezone', true)->assertJsonPath('viewer.timezone', null);
        $this->pub($riyadh, 'GET', "/api/programs/{$slug}/share")->assertOk()
            ->assertJsonPath('viewer.timezone', 'Asia/Riyadh')->assertJsonPath('viewer.registration_status', 'registered')
            ->assertJsonPath('action.type', 'wait')->assertJsonPath('action.opens_at', '2026-12-14T16:50:00Z');

        // ── joining before the window / without a registration / as the workshop's own instructor ──
        $this->pub($riyadh, 'POST', "/api/programs/{$slug}/join")->assertStatus(409)->assertJsonPath('code', 'NOT_YET_OPEN')->assertJsonPath('opens_at', '2026-12-14T16:50:00Z');
        $this->pub($stranger, 'POST', "/api/programs/{$slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');
        $this->pub($instUser, 'POST', "/api/programs/{$slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());

        // one minute before the window opens: still waiting; at the opening instant: join
        $this->at('2026-12-14 16:49:59');
        $this->pub($riyadh, 'GET', "/api/programs/{$slug}/share")->assertJsonPath('action.type', 'wait');
        $this->pub($riyadh, 'POST', "/api/programs/{$slug}/join")->assertStatus(409)->assertJsonPath('code', 'NOT_YET_OPEN');
        $this->at('2026-12-14 16:50:00');
        $this->pub($riyadh, 'GET', "/api/programs/{$slug}/share")->assertJsonPath('action.type', 'join')->assertJsonPath('action.opens_at', null);

        // ── join: the link comes back only here; many clicks = ONE unique attempt; round 4: for a workshop the accepted join IS the attendance ──
        $this->at('2026-12-14 16:55:00');
        $this->pub($riyadh, 'POST', "/api/programs/{$slug}/join")->assertOk()->assertJsonPath('url', self::LINK);
        $this->at('2026-12-14 17:10:00');
        $this->pub($riyadh, 'POST', "/api/programs/{$slug}/join")->assertOk()->assertJsonPath('url', self::LINK);
        $this->pub($riyadh, 'POST', "/api/programs/{$slug}/join")->assertOk();
        $this->assertSame(1, ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->where('user_id', $riyadh->id)->count(), 'ONE unique attempt');
        $attempt = ProgramJoinAttempt::query()->where('user_id', $riyadh->id)->firstOrFail();
        $this->assertSame(3, $attempt->attempts_count);
        $this->assertSame('2026-12-14 16:55:00', $attempt->first_attempt_at->clone()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 17:10:00', $attempt->last_attempt_at->clone()->utc()->format('Y-m-d H:i:s'));
        // the second participant opens the meeting too: round 4 (decision 1) records BOTH present, source emc, at their first accepted join
        $this->pub($auckland, 'POST', "/api/programs/{$slug}/join")->assertOk();
        $this->assertSame(2, ProgramJoinAttempt::query()->count());
        $this->assertSame(2, ProgramAttendance::query()->where('status', 'present')->where('source', 'emc')->whereNull('confirmed_by')->count(), 'the accepted join is the attendance');
        $this->assertSame('2026-12-14 16:55:00', ProgramAttendance::query()->where('user_id', $riyadh->id)->firstOrFail()->confirmed_at->clone()->utc()->format('Y-m-d H:i:s'), 'the FIRST accepted join, later ones change nothing');
        $this->assertSame(0, Attendance::query()->count());

        // ── after the meeting: the programs team READS the automatic sheet; the workshop's own instructor is refused everywhere ──
        $this->at('2026-12-14 19:10:00');
        $roster = "/api/admin/programs/{$id}/occurrences/{$occ->id}/attendance";
        $this->api($manager, 'GET', $roster)->assertOk()
            ->assertJsonPath('summary.registered', 2)->assertJsonPath('summary.tried_join', 2)->assertJsonPath('summary.confirmed', 2)
            ->assertJsonPath('summary.not_joined', 0)->assertJsonPath('mode', 'auto')->assertJsonPath('can_edit', false)
            ->assertJsonPath('meeting_state', 'ended')->assertJsonPath('sheet.status', 'draft');

        $instRoster = "/api/instructor/programs/{$id}/occurrences/{$occ->id}/attendance";
        $this->api($instUser, 'GET', $instRoster)->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->api($instUser, 'PUT', $instRoster, ['rows' => [['user_id' => $riyadh->id, 'status' => 'present']]])->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->api($instUser, 'POST', $instRoster.'/approve')->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->api($instUser, 'GET', "/api/instructor/programs/{$id}/occurrences")->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->api($instUser, 'GET', $roster)->assertForbidden();
        $this->api($instUser, 'PUT', $roster, ['rows' => [['user_id' => $riyadh->id, 'status' => 'present']]])->assertForbidden();
        $this->api($instUser, 'POST', $roster.'/approve')->assertForbidden();

        // the legacy attendance routes refuse him as well
        $legacy = LmsSession::query()->create(['course_id' => $id, 'instructor_id' => $inst->id, 'title' => 'جلسة قديمة', 'session_date' => '2026-12-14', 'start_time' => '18:00', 'end_time' => '20:00', 'status' => 'scheduled']);
        $this->api($instUser, 'GET', "/api/instructor/attendance/{$legacy->id}")->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->api($instUser, 'PUT', "/api/instructor/attendance/{$legacy->id}", ['attendances' => [['user_id' => $riyadh->id, 'status' => 'present']]])
            ->assertForbidden()->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_RESTRICTED');
        $this->assertSame(2, ProgramAttendance::query()->count(), 'only the two joins');
        $this->assertSame(0, Attendance::query()->count());

        // round 4: the manager can neither correct nor approve a workshop sheet
        $this->api($manager, 'PUT', $roster, ['rows' => [['user_id' => $auckland->id, 'status' => 'absent']]])->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
        $this->api($manager, 'POST', $roster.'/approve')->assertStatus(409)->assertJsonPath('code', 'WORKSHOP_ATTENDANCE_AUTOMATIC');
        $body = $this->api($manager, 'GET', $roster)->assertOk()->json();
        $this->assertEqualsCanonicalizing([$riyadh->id, $auckland->id], collect($body['groups']['tried_join'])->pluck('user_id')->all());
        $this->assertEqualsCanonicalizing([$riyadh->id, $auckland->id], collect($body['groups']['confirmed'])->pluck('user_id')->all());
        $row = collect($body['rows'])->firstWhere('user_id', $riyadh->id);
        $this->assertSame(3, $row['join_attempt']['count']);
        $this->assertSame('present', $row['attendance']['status']);
        $this->assertSame('present', $row['state']);
        $this->assertSame('emc', $row['source']);
        $this->assertSame('2026-12-14T16:55:00Z', $row['joined_at']);

        // ── no sheet approval: the evaluation waits for the 30-minute mark only ──

        $this->at('2026-12-14 19:29:00');   // 29 minutes after the end
        $this->evalRun();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->assertCount(0, $this->sent(ProgramEvaluationInviteMail::class));

        $this->at('2026-12-14 19:30:00');   // 30 minutes after the end
        $this->evalRun();
        $this->assertSame(2, ProgramEvaluationInvitation::query()->count());
        $this->evalRun();
        $this->evalRun();
        $this->assertSame(2, ProgramEvaluationInvitation::query()->count(), 'running again changes nothing');
        $invite = $this->onlyMail(ProgramEvaluationInviteMail::class, $riyadh);
        $this->onlyMail(ProgramEvaluationInviteMail::class, $auckland);   // round 4: both were recorded present by their join
        $this->assertCount(0, $this->sent(ProgramEvaluationInviteMail::class, $instUser));
        $this->assertSame('workshop', $invite->kind);
        $this->assertStringNotContainsString('SECRET-LINK', $this->html($invite));

        // ── the participant answers through the API with the token from the mail (round 6, on purpose: signed in as the invitee) ──
        $token = $this->tokenOf($invite);
        $this->pub(null, 'POST', '/api/program-evaluations/inspect', ['token' => $token])->assertStatus(401);
        $this->pub($auckland, 'POST', '/api/program-evaluations/inspect', ['token' => $token])->assertStatus(403)->assertJsonPath('code', 'NOT_INVITEE')->assertJsonMissingPath('program');
        $this->pub($riyadh, 'POST', '/api/program-evaluations/inspect', ['token' => $token])->assertOk()
            ->assertJsonPath('state', 'open')->assertJsonPath('program.kind', 'workshop')->assertJsonPath('program.title', 'E2E Free Workshop');
        $this->pub($riyadh, 'POST', '/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])->assertCreated();
        $this->pub($riyadh, 'POST', '/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])->assertStatus(409)->assertJsonPath('code', 'ANSWERED');
        $this->pub($riyadh, 'POST', '/api/program-evaluations/inspect', ['token' => $token])->assertOk()->assertJsonPath('state', 'answered');
        $this->assertSame(1, ProgramEvaluationResponse::query()->count());

        // ── the admin pages tell the same story ──
        $overview = $this->api($manager, 'GET', "/api/admin/programs/{$id}/overview")->assertOk();
        $overview->assertJsonPath('program.kind', 'workshop')->assertJsonPath('program.status', 'published')
            ->assertJsonPath('schedule.confirmed', true)->assertJsonPath('instructor.timezone', 'Asia/Riyadh')
            ->assertJsonPath('counts.registered', 2)->assertJsonPath('counts.tried_join_unique', 2)->assertJsonPath('counts.confirmed_unique', 2)
            ->assertJsonPath('counts.evaluation_invited', 2)->assertJsonPath('counts.evaluation_responses', 1)
            ->assertJsonPath('schedule.occurrences.0.sheet_status', 'none')   // a workshop has no sheet at all (round 4: no approval)
            ->assertJsonPath('schedule.occurrences.0.counts.registered', 2)->assertJsonPath('schedule.occurrences.0.counts.tried_join', 2)->assertJsonPath('schedule.occurrences.0.counts.confirmed', 2);
        $this->assertEquals(50, $overview->json('counts.response_rate'));

        $eval = $this->api($manager, 'GET', "/api/admin/programs/{$id}/evaluations")->assertOk();
        $eval->assertJsonPath('invited', 2)->assertJsonPath('responses', 1)->assertJsonPath('completed', false);
        $this->assertEquals(50, $eval->json('response_rate'));
        $perQuestion = collect($eval->json('per_question'))->keyBy('key');
        $this->assertEquals(5, $perQuestion['overall_rating']['avg']);
        $this->assertStringNotContainsString($riyadh->email, (string) $eval->getContent(), 'comments carry no identity');
        $this->assertStringNotContainsString($token, (string) $eval->getContent());

        $participants = $this->api($manager, 'GET', "/api/admin/programs/{$id}/participants")->assertOk();
        $participants->assertJsonPath('summary.registered', 2)->assertJsonPath('summary.tried_join', 2)->assertJsonPath('summary.confirmed', 2);
        $this->assertCount(2, $participants->json('data'));

        $notifications = $this->api($manager, 'GET', "/api/admin/programs/{$id}/notifications")->assertOk();
        $rows = collect($notifications->json('data'));
        $this->assertSame(5, $rows->count(), '1 confirmation + 2 registrations + 2 evaluation invitations');
        $this->assertSame(['program_evaluation_invite' => 2, 'program_registration_confirmed' => 2, 'program_schedule_confirmed' => 1], $rows->countBy('type')->sortKeys()->all());
        $this->assertSame(['sent'], $rows->pluck('status')->unique()->values()->all(), 'delivered through the real sync queue');
        $this->assertEqualsCanonicalizing([$instUser->email, $riyadh->email, $auckland->email, $riyadh->email, $auckland->email], $rows->pluck('recipient_email')->all());
        $this->assertStringNotContainsString($token, (string) $notifications->getContent());

        // ── token hygiene: only the hash is stored ──
        $inv = ProgramEvaluationInvitation::query()->where('user_id', $riyadh->id)->firstOrFail();
        $this->assertSame(hash('sha256', $token), $inv->token_hash);
        foreach ([json_encode($inv->getAttributes()), json_encode(ProgramNotification::query()->get()->toArray()), json_encode(NotificationLog::query()->get()->toArray())] as $stored) {
            $this->assertStringNotContainsString($token, (string) $stored);
        }

        // ── and through all of it the external link left the server only in the join answers ──
        $this->assertMeetingLinkOnlyInJoins();
        $this->assertNoMeetingLinkInAnyMail();
        foreach (["/api/admin/programs/{$id}/overview", "/api/admin/programs/{$id}/participants", "/api/admin/programs/{$id}/evaluations", "/api/admin/programs/{$id}/notifications", $roster] as $uri) {
            $this->assertStringNotContainsString('SECRET-LINK', (string) $this->api($manager, 'GET', $uri)->getContent(), $uri);
        }
    }

    // ══ B. PAID WORKSHOP ═════════════════════════════════════════════════════

    public function test_a_paid_workshop_is_confirmed_by_publishing_not_by_finance_and_its_participant_by_payment(): void
    {
        $this->fakeStripe();
        $manager = $this->manager();
        $finance = $this->user('finance_manager');
        [$instUser, $inst] = $this->instructor('Asia/Riyadh', 'منى الخالدي');
        $payer = $this->student('دافعة', 'Asia/Riyadh');

        // created as paid: a draft and waiting for finance
        $r = $this->api($manager, 'POST', '/api/admin/courses', $this->workshopPayload('E2E Paid Workshop', ['type' => 'paid', 'price' => 100, 'status' => 'published']))->assertCreated();
        $id = (int) $r->json('data.id');
        $slug = (string) $r->json('data.slug');
        $course = Course::query()->findOrFail($id);
        $this->assertSame('draft', $course->status, 'a paid program can never be created published');
        $this->assertSame('pending', $course->finance_approval_status);
        $approval = $course->financeApproval()->firstOrFail();
        $this->assertSame('pending', $approval->status);

        $this->assign($manager, $id, $inst);
        $this->assertCount(0, $this->allProgramMail());
        $this->pub(null, 'GET', "/api/programs/{$slug}/share")->assertNotFound();

        // finance approval alone: it is still a draft, so nothing is confirmed and nobody is mailed
        $this->api($finance, 'POST', "/api/admin/finance/program-approvals/{$approval->id}/approve", ['review_note' => 'ok'])->assertOk();
        $course->refresh();
        $this->assertSame('approved', $course->finance_approval_status);
        $this->assertSame('draft', $course->status);
        $this->assertCount(0, $this->allProgramMail(), 'finance approval alone does not publish, so it confirms nothing');
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $id)->value('confirmed_at'));

        // publishing: ONE confirmation, and the wording says publish
        $this->publish($manager, $id)->assertOk();
        $confirmed = $this->onlyMail(ProgramScheduleConfirmedMail::class, $instUser);
        $this->assertSame('تم نشر ورشة «E2E Paid Workshop» وتأكيد موعدها', $confirmed->envelope()->subject);
        $this->assertCount(1, $this->allProgramMail());
        $this->publish($manager, $id)->assertOk();
        $this->assertCount(1, $this->allProgramMail());

        // the participant checks out: pending payment, no registration mail, the page says «pay»
        $checkout = $this->api($payer, 'POST', "/api/courses/{$id}/checkout", [])->assertOk();
        $this->assertStringStartsWith('https://checkout.stripe.test/', (string) $checkout->json('checkout_url'));
        $registration = Registration::query()->where('course_id', $id)->where('user_id', $payer->id)->firstOrFail();
        $this->assertSame('pending_payment', $this->statusOf($registration));
        $this->assertCount(0, $this->sent(ProgramRegistrationConfirmedMail::class), 'unpaid: no registration confirmation');
        $this->pub($payer, 'GET', "/api/programs/{$slug}/share")->assertOk()
            ->assertJsonPath('viewer.registration_status', 'pending_payment')->assertJsonPath('action.type', 'pay')->assertJsonPath('program.is_free', false);

        // even inside the window an unpaid participant cannot join
        $this->at('2026-12-14 16:55:00');
        $this->pub($payer, 'POST', "/api/programs/{$slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
        $this->assertCount(0, $this->sent(ProgramRegistrationConfirmedMail::class));

        // Stripe confirms the payment: the registration activates, ONE registration mail, and joining opens
        $order = Order::query()->where('user_id', $payer->id)->where('course_id', $id)->firstOrFail();
        $payment = Payment::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
        $meta = ['order_id' => (string) $order->id, 'registration_id' => (string) $registration->id, 'user_id' => (string) $payer->id, 'course_id' => (string) $id];
        $this->stripeWebhook('checkout.session.completed', $payment->provider_payment_id, $meta, $this->paidObject())->assertOk();

        $this->assertSame('registered', $this->statusOf($registration->fresh()));
        $reg = $this->onlyMail(ProgramRegistrationConfirmedMail::class, $payer);
        $this->assertSame('تأكيد تسجيلك في ورشة «E2E Paid Workshop»', $reg->envelope()->subject);
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $this->html($reg));

        // the same webhook delivered again changes nothing
        $this->stripeWebhook('checkout.session.completed', $payment->provider_payment_id, $meta, $this->paidObject())->assertOk();
        $this->assertCount(1, $this->sent(ProgramRegistrationConfirmedMail::class, $payer), 'one mail however often Stripe delivers');
        $this->assertSame(1, ProgramNotification::query()->where('type', 'program_registration_confirmed')->count());

        $this->pub($payer, 'GET', "/api/programs/{$slug}/share")->assertOk()->assertJsonPath('action.type', 'join');
        $this->pub($payer, 'POST', "/api/programs/{$slug}/join")->assertOk()->assertJsonPath('url', self::LINK);
        $this->assertSame(1, ProgramJoinAttempt::query()->count());

        // a manual payment path (an admin moves a second pending registration to payment confirmed) also sends exactly one
        $manual = $this->student('يدوي', 'Africa/Cairo');
        $manualReg = Registration::query()->create([
            'user_id' => $manual->id, 'course_id' => $id, 'full_name' => $manual->name, 'email' => $manual->email, 'phone' => '0500000000', 'status' => 'pending_payment',
        ]);
        $this->assertCount(0, $this->sent(ProgramRegistrationConfirmedMail::class, $manual));
        $manualReg->update(['status' => 'payment_confirmed']);
        $manualReg->update(['status' => 'registered']);
        $this->assertCount(1, $this->sent(ProgramRegistrationConfirmedMail::class, $manual));

        $this->assertMeetingLinkOnlyInJoins();
        $this->assertNoMeetingLinkInAnyMail();
    }

    public function test_a_paid_workshop_published_before_finance_approves_is_confirmed_only_when_finance_approves(): void
    {
        $manager = $this->manager();
        $finance = $this->user('finance_manager');
        [$instUser, $inst] = $this->instructor('Asia/Riyadh', 'منى');
        $r = $this->api($manager, 'POST', '/api/admin/courses', $this->workshopPayload('E2E Paid Order Workshop', ['type' => 'paid', 'price' => 50]))->assertCreated();
        $id = (int) $r->json('data.id');
        $this->assign($manager, $id, $inst);

        // the publish is refused until finance approves (the API itself guards it)
        $this->publish($manager, $id)->assertStatus(422)->assertJsonPath('code', 'FINANCE_APPROVAL_REQUIRED');
        $this->assertCount(0, $this->allProgramMail());
        $this->assertSame('draft', Course::query()->findOrFail($id)->status);

        $approval = Course::query()->findOrFail($id)->financeApproval()->firstOrFail();
        $this->api($finance, 'POST', "/api/admin/finance/program-approvals/{$approval->id}/approve", [])->assertOk();
        $this->assertCount(0, $this->allProgramMail());

        $this->publish($manager, $id)->assertOk();
        $this->assertCount(1, $this->sent(ProgramScheduleConfirmedMail::class, $instUser));
    }

    // ══ C. SCHEDULE CHANGES ══════════════════════════════════════════════════

    public function test_moving_a_confirmed_workshop_and_then_only_its_time_sends_updates_in_each_recipients_zone_with_a_stable_uid(): void
    {
        [$id, $slug, $instUser, , $manager] = $this->confirmedWorkshop('E2E Moving Workshop');
        $riyadh = $this->student('سارة', 'Asia/Riyadh');
        $auckland = $this->student('ليلى', 'Pacific/Auckland');
        $this->register($riyadh, $id);
        $this->register($auckland, $id);
        $occ = $this->occurrenceOf($id);
        $uid = 'UID:emc-program-'.$occ->id.'@emc.sa';
        $this->assertSame(0, $occ->revision);
        $this->forgetMail();

        // ── move to the next day (same wall clock) ──
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['start_date' => '2026-12-15', 'end_date' => '2026-12-15'])->assertOk();

        $updates = $this->sent(ProgramScheduleUpdatedMail::class);
        $this->assertCount(3, $updates, 'the instructor and both active registrants');
        $this->assertCount(0, $this->sent(ProgramScheduleConfirmedMail::class));
        $this->assertCount(0, $this->sent(ProgramRegistrationConfirmedMail::class));

        $instHtml = $this->html($this->onlyMail(ProgramScheduleUpdatedMail::class, $instUser));
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $instHtml, 'previous');
        $this->assertStringContainsString($this->when('الثلاثاء', '15 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $instHtml, 'new');
        $this->assertStringContainsString('كان:', $instHtml);
        $this->assertStringContainsString('أصبح:', $instHtml);

        $akMail = $this->onlyMail(ProgramScheduleUpdatedMail::class, $auckland);
        $akHtml = $this->html($akMail);
        $this->assertStringContainsString($this->when('الثلاثاء', '15 ديسمبر 2026', '06:00', '08:00', 'توقيت أوكلاند'), $akHtml, 'previous, in Auckland');
        $this->assertStringContainsString($this->when('الأربعاء', '16 ديسمبر 2026', '06:00', '08:00', 'توقيت أوكلاند'), $akHtml, 'new, in Auckland');
        $this->assertStringContainsString($this->when('الثلاثاء', '15 ديسمبر 2026', '18:00', '20:00', 'بتوقيت هولندا'), $akHtml, 'the Netherlands time the program is defined in');

        foreach ($updates as $mail) {
            $this->assertSame('تحديث موعد ورشة «E2E Moving Workshop»', $mail->envelope()->subject);
            $this->assertStringContainsString('إن كنت أضفت الموعد يدويًا من قبل فلن يتحدّث تلقائيًا؛ افتح ملف التحديث الجديد لاستبداله.', $this->html($mail));
            $ics = $this->ics($mail);
            $this->assertStringContainsString($uid, $ics, 'the UID never changes');
            $this->assertStringContainsString('SEQUENCE:1', $ics);
            $this->assertStringContainsString('DTSTART:20261215T170000Z', $ics);
        }
        $this->assertSame(1, $occ->fresh()->revision);

        // saving the same schedule again, or something unrelated, sends nothing
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['start_date' => '2026-12-15', 'end_date' => '2026-12-15', 'title' => 'E2E Moving Workshop', 'capacity' => 50])->assertOk();
        $this->assertCount(3, $this->sent(ProgramScheduleUpdatedMail::class));

        // ── now ONLY the time changes (18:00-20:00 becomes 19:00-21:00) ──
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['start_time' => '19:00', 'end_time' => '21:00'])->assertOk();
        $second = $this->sent(ProgramScheduleUpdatedMail::class)->slice(3)->values();
        $this->assertCount(3, $second, 'three more messages, one per recipient');

        $instHtml2 = $this->html($this->onlyMailAfter($second, $instUser));
        $this->assertStringContainsString($this->when('الثلاثاء', '15 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $instHtml2, 'previous = the first update');
        $this->assertStringContainsString($this->when('الثلاثاء', '15 ديسمبر 2026', '21:00', '23:00', 'توقيت الرياض'), $instHtml2, 'new');
        $akHtml2 = $this->html($this->onlyMailAfter($second, $auckland));
        $this->assertStringContainsString($this->when('الأربعاء', '16 ديسمبر 2026', '07:00', '09:00', 'توقيت أوكلاند'), $akHtml2);
        foreach ($second as $mail) {
            $this->assertStringContainsString($uid, $this->ics($mail));
            $this->assertStringContainsString('SEQUENCE:2', $this->ics($mail), 'SEQUENCE keeps increasing so calendars replace the entry');
        }
        $this->assertSame(2, $occ->fresh()->revision);
        $this->assertSame(1, ProgramOccurrence::query()->where('course_id', $id)->count(), 'one stable meeting, never duplicated');

        // the ledger holds one update per recipient per version
        $this->assertSame(6, ProgramNotification::query()->where('type', 'program_schedule_updated')->count());
        $this->assertSame(6, ProgramNotification::query()->where('type', 'program_schedule_updated')->distinct()->count('dedupe_key'));

        // the signed calendar link of a message carries the CURRENT revision
        $url = collect($this->calendarUrls($second->first()))->first(fn (string $u) => str_contains($u, "/occurrences/{$occ->id}.ics"));
        $this->assertStringContainsString('SEQUENCE:2', (string) $this->api(null, 'GET', $url)->assertOk()->getContent());

        $this->assertNoMeetingLinkInAnyMail();
        $this->assertNotSame('', $slug);
    }

    public function test_cancelling_a_meeting_of_a_course_sends_a_cancelled_calendar_entry_and_a_moved_one_shows_both_times(): void
    {
        [$id, $slug, $codes, $sessions, $manager, $instUser] = $this->confirmedCourse('E2E Cancel Course');
        $member = $this->student('مشارك', 'Asia/Riyadh');
        $this->register($member, $id);
        $this->forgetMail();

        // meeting 2 is cancelled (the session status)
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}/sessions/{$sessions[1]}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame('cancelled', ProgramOccurrence::query()->where('course_session_id', $sessions[1])->value('status'));
        $first = $this->sent(ProgramScheduleUpdatedMail::class, $member);
        $this->assertCount(1, $first, 'one update to the participant for the cancellation');
        $html = $this->html($first->first());
        $this->assertStringContainsString('أُلغي هذا اللقاء', $html);
        $this->assertStringContainsString('اللقاء 2', $html);
        $ics = $this->ics($first->first());
        $this->assertStringContainsString('STATUS:CANCELLED', $ics);
        $cancelledUid = 'UID:emc-program-'.ProgramOccurrence::query()->where('course_session_id', $sessions[1])->value('id').'@emc.sa';
        $this->assertStringContainsString($cancelledUid, $ics);
        $this->assertSame(1, ProgramOccurrence::query()->where('course_session_id', $sessions[1])->count(), 'cancelled, not erased');

        // meeting 1 then moves one hour later: previous and new, both in the recipient zone
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}/sessions/{$sessions[0]}", ['start_at' => '2026-12-14T19:00', 'end_at' => '2026-12-14T21:00'])->assertOk();
        $mine = $this->sent(ProgramScheduleUpdatedMail::class, $member);
        $this->assertCount(2, $mine);
        $html = $this->html($mine->last());
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $html, 'meeting 1 before');
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '21:00', '23:00', 'توقيت الرياض'), $html, 'meeting 1 after');
        $this->assertStringNotContainsString('أُلغي هذا اللقاء', $html, 'the cancellation was already announced');

        // the cancelled meeting cannot be joined and the page says so
        $cancelledCode = $codes[1];
        $this->pub($member, 'GET', "/api/programs/{$slug}/sessions/{$cancelledCode}/share")->assertOk()->assertJsonPath('action.type', 'cancelled');
        $this->at('2026-12-21 16:55:00');
        $this->pub($member, 'POST', "/api/programs/{$slug}/sessions/{$cancelledCode}/join")->assertStatus(409)->assertJsonPath('code', 'CANCELLED');

        // deleting a meeting through the real endpoint cancels it too and tells the lifecycle
        $before = $this->sent(ProgramScheduleUpdatedMail::class, $member)->count();
        $this->at('2026-12-08 09:00:00');
        $this->api($manager, 'DELETE', "/api/admin/courses/{$id}/sessions/{$sessions[2]}")->assertOk();
        $this->assertSame('cancelled', ProgramOccurrence::query()->where('course_session_id', $sessions[2])->value('status'));
        $this->assertSame($before + 1, $this->sent(ProgramScheduleUpdatedMail::class, $member)->count());
        $this->assertNotNull($instUser);
        $this->assertNoMeetingLinkInAnyMail();
    }

    public function test_a_program_postponed_after_its_original_end_is_not_evaluated_early(): void
    {
        [$id, $slug, $instUser, , $manager] = $this->confirmedWorkshop('E2E Postponed Workshop');
        $p = $this->student('مشاركة', 'Asia/Riyadh');
        $this->register($p, $id);
        $occ = $this->occurrenceOf($id);

        // the meeting happened: round 4, the participant's accepted join recorded her present (a workshop sheet has no approval)
        $this->at('2026-12-14 17:05:00');
        $this->pub($p, 'POST', "/api/programs/{$slug}/join")->assertOk();
        $this->assertSame(1, \App\Models\ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('source', 'emc')->count());

        // five minutes later the team moves the program one week
        $this->at('2026-12-14 19:10:00');
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['start_date' => '2026-12-21', 'end_date' => '2026-12-21'])->assertOk();
        $this->assertSame('2026-12-21 17:00:00', $occ->fresh()->starts_at->clone()->utc()->format('Y-m-d H:i:s'));

        // the ORIGINAL end + 30 minutes: nothing goes out, because the schedule is re-read at execution time
        $this->at('2026-12-14 19:31:00');
        $this->evalRun();
        $this->at('2026-12-15 09:00:00');
        $this->evalRun();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->assertCount(0, $this->sent(ProgramEvaluationInviteMail::class));

        // the new end + 29 minutes: still nothing; +30: the invitation
        $this->at('2026-12-21 19:29:00');
        $this->evalRun();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count());
        $this->at('2026-12-21 19:30:00');
        $this->evalRun();
        $this->assertSame(1, ProgramEvaluationInvitation::query()->count());
        $this->assertNotNull($instUser);
        $this->assertNotSame('', $slug);
    }

    public function test_an_unpublished_or_deleted_program_is_never_evaluated(): void
    {
        [$id, $slug, , , $manager] = $this->confirmedWorkshop('E2E Unpublished Workshop');
        $p = $this->student('مشاركة', 'Asia/Riyadh');
        $this->register($p, $id);
        $occ = $this->occurrenceOf($id);
        // round 4: the accepted join is the workshop's attendance (no manual sheet, no approval)
        $this->at('2026-12-14 17:05:00');
        $this->pub($p, 'POST', "/api/programs/{$slug}/join")->assertOk();
        $this->assertSame(1, \App\Models\ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('source', 'emc')->count());
        $this->at('2026-12-14 19:05:00');

        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['status' => 'draft'])->assertOk();
        $this->at('2026-12-14 19:45:00');
        $this->evalRun();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'a program that is a draft again is not evaluated');
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $id)->value('confirmed_at'), 'and it is no longer confirmed');
    }

    // ══ D. A NEW INSTRUCTOR AFTER CONFIRMATION ═══════════════════════════════

    public function test_a_new_instructor_assigned_after_confirmation_gets_the_current_schedule_once_and_the_old_one_nothing(): void
    {
        [$id, , $oldUser, , $manager] = $this->confirmedWorkshop('E2E Handover Workshop');
        $member = $this->student('مسجّلة', 'Asia/Riyadh');
        $this->register($member, $id);
        [$newUser, $newInst] = $this->instructor('Africa/Cairo', 'خالد');
        $this->forgetMail();

        $this->assign($manager, $id, $newInst);

        $this->assertCount(1, $this->allProgramMail(), 'one message in total: the new instructor');
        $mail = $this->onlyMail(ProgramScheduleConfirmedMail::class, $newUser);
        $this->assertSame('تم إسنادك إلى ورشة «E2E Handover Workshop»، وهذا موعدها المؤكد', $mail->envelope()->subject);
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '19:00', '21:00', 'توقيت القاهرة'), $this->html($mail), 'Cairo = Netherlands + 1h');
        $this->assertCount(0, $this->sent(ProgramScheduleConfirmedMail::class, $oldUser));
        $this->assertCount(0, $this->sent(ProgramScheduleUpdatedMail::class), 'the schedule did not change, so nobody gets an update');
        $this->assertCount(0, $this->sent(ProgramRegistrationConfirmedMail::class));

        // assigning the same person again, or saving the course, sends nothing
        $this->assign($manager, $id, $newInst);
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['instructor_id' => $newInst->id, 'capacity' => 33])->assertOk();
        $this->assertCount(1, $this->allProgramMail());

        // the old instructor lost access to the program page data of attendance: he is not the course's instructor any more
        $this->assertSame($newInst->id, (int) Course::query()->findOrFail($id)->instructor_id);
        $this->assertSame(1, ProgramNotification::query()->where('type', 'program_schedule_confirmed')->where('recipient_user_id', $newUser->id)->count());
        $this->assertNull($this->sent(ProgramScheduleConfirmedMail::class, $oldUser)->first());
        $this->assertNotNull($member);
    }

    // ══ E. A COURSE WITH THREE MEETINGS ══════════════════════════════════════

    /**
     * A published free course with three meetings created through the real session endpoints (Amsterdam wall clock):
     *   1  Mon 2026-12-14 18:00-20:00  (17:00-19:00 UTC)   2  Mon 2026-12-21   3  Mon 2026-12-28
     * Meeting 2 has its own meeting link, the others use the course's.
     *
     * @return array{0: int, 1: string, 2: list<string>, 3: list<int>, 4: User, 5: User, 6: Instructor}
     */
    private function confirmedCourse(string $title, string $tz = 'Asia/Riyadh'): array
    {
        $manager = $this->manager();
        [$instUser, $inst] = $this->instructor($tz, 'مدرّب الدورة');
        $r = $this->api($manager, 'POST', '/api/admin/courses', [
            'title' => $title, 'description' => 'وصف', 'short_description' => 'نبذة', 'program_type' => 'course', 'session_format' => 'online',
            'type' => 'free', 'location_type' => 'online', 'meeting_link' => self::LINK, 'start_date' => '2026-12-14', 'end_date' => '2026-12-28',
            'capacity' => 30, 'registration_open' => true, 'status' => 'draft',
        ])->assertCreated();
        $id = (int) $r->json('data.id');
        $slug = (string) $r->json('data.slug');

        $sessions = [];
        foreach ([['اللقاء 1', '2026-12-14', null], ['اللقاء 2', '2026-12-21', self::SESSION_LINK], ['اللقاء 3', '2026-12-28', null]] as [$name, $date, $link]) {
            $payload = ['title' => $name, 'start_at' => "{$date}T18:00", 'end_at' => "{$date}T20:00", 'status' => 'scheduled', 'location_type' => 'online'];
            if ($link !== null) {
                $payload['meeting_link'] = $link;
            }
            $sessions[] = (int) $this->api($manager, 'POST', "/api/admin/courses/{$id}/sessions", $payload)->assertCreated()->json('data.id');
        }
        $this->assign($manager, $id, $inst);
        $this->publish($manager, $id)->assertOk();

        $codes = ProgramOccurrence::query()->where('course_id', $id)->orderBy('sequence')->pluck('code')->all();

        return [$id, $slug, $codes, $sessions, $manager, $instUser, $inst];
    }

    /** Every schedule notice a person received inside the platform (the legacy one and the journey's). */
    private function scheduleNotices(User $user): Collection
    {
        return \App\Models\PlatformNotification::query()->where('user_id', $user->id)
            ->whereIn('type', ['session_scheduled', 'program_schedule_updated', 'program_schedule_confirmed', 'program_registration_confirmed'])
            ->orderBy('id')->pluck('type');
    }

    public function test_moving_a_meeting_of_a_confirmed_course_from_the_session_screen_sends_one_message_not_two(): void
    {
        [$id, , , $sessions, , $instUser] = $this->confirmedCourse('E2E One Notice Course');
        $member = $this->student('مشارك واحد', 'Asia/Riyadh');
        $this->register($member, $id);
        $this->forgetMail();
        $before = $this->scheduleNotices($member)->all();

        // the assigned instructor moves meeting 1 one hour later from the legacy session screen
        $this->api($instUser, 'PUT', "/api/instructor/sessions/{$sessions[0]}", ['start_at' => '2026-12-14T19:00', 'end_at' => '2026-12-14T21:00'])->assertOk();

        $new = array_slice($this->scheduleNotices($member)->all(), count($before));
        $this->assertSame(['program_schedule_updated'], $new, 'one notice inside the platform: the journey update, not also the legacy «session scheduled»');
        $this->assertCount(1, $this->sent(ProgramScheduleUpdatedMail::class, $member), 'one mail');
        $this->assertCount(1, $this->allProgramMail()->filter(fn ($m) => $m->hasTo($member->email)), 'and no other program mail');

        // a title-only edit moves no time: the journey announces nothing, so the legacy notice stays the one message (as before the journey)
        $this->api($instUser, 'PUT', "/api/instructor/sessions/{$sessions[0]}", ['title' => 'اللقاء الأول (معدّل)'])->assertOk();
        $this->assertSame(['program_schedule_updated', 'session_scheduled'], array_slice($this->scheduleNotices($member)->all(), count($before)));
        $this->assertCount(1, $this->sent(ProgramScheduleUpdatedMail::class, $member), 'no second journey mail');
    }

    public function test_a_session_of_a_program_the_journey_does_not_announce_keeps_the_legacy_notice(): void
    {
        // a draft course (not confirmed: the journey announces nothing) with an enrolled learner
        $manager = $this->manager();
        [$instUser, $inst] = $this->instructor('Asia/Riyadh', 'مدرّب المسودة');
        $id = (int) $this->api($manager, 'POST', '/api/admin/courses', [
            'title' => 'E2E Draft Course', 'description' => 'وصف', 'short_description' => 'نبذة', 'program_type' => 'course', 'session_format' => 'online',
            'type' => 'free', 'location_type' => 'online', 'start_date' => '2026-12-14', 'end_date' => '2026-12-28', 'capacity' => 30, 'status' => 'draft',
        ])->assertCreated()->json('data.id');
        $this->assign($manager, $id, $inst);
        $member = $this->student('متعلم المسودة');
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $member->id, 'course_id' => $id, 'full_name' => $member->name, 'email' => $member->email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
        $this->forgetMail();

        $session = (int) $this->api($instUser, 'POST', "/api/instructor/courses/{$id}/sessions", [
            'title' => 'لقاء', 'start_at' => '2026-12-14T18:00', 'end_at' => '2026-12-14T20:00', 'status' => 'scheduled', 'location_type' => 'online',
        ])->assertCreated()->json('data.id');
        $this->api($instUser, 'PUT', "/api/instructor/sessions/{$session}", ['start_at' => '2026-12-14T19:00', 'end_at' => '2026-12-14T21:00'])->assertOk();

        $this->assertNull(ProgramScheduleState::query()->where('course_id', $id)->value('confirmed_at'), 'not confirmed');
        $this->assertSame(['session_scheduled', 'session_scheduled'], $this->scheduleNotices($member)->all(), 'the created and the moved session, once each');
        $this->assertCount(0, $this->allProgramMail(), 'and no journey mail');
    }

    public function test_a_three_meeting_course_runs_per_meeting_attendance_and_one_evaluation_after_the_last_approved_sheet(): void
    {
        [$id, $slug, $codes, $sessions, $manager, $instUser, $inst] = $this->confirmedCourse('E2E Three Meeting Course');
        [$otherUser] = $this->instructor('Asia/Riyadh', 'مدرّب آخر');
        $s = [];
        foreach (['s1' => 'Asia/Riyadh', 's2' => 'Africa/Cairo', 's3' => 'Pacific/Auckland', 's4' => null] as $name => $tz) {
            $s[$name] = $this->student($name, $tz);
        }

        // ── the schedule came from the real session endpoints: three distinct meetings, Amsterdam wall clock stored as UTC instants ──
        $occ = ProgramOccurrence::query()->where('course_id', $id)->orderBy('sequence')->get();
        $this->assertCount(3, $occ);
        $this->assertCount(3, $occ->pluck('code')->unique(), 'three distinct public codes');
        $this->assertSame(['2026-12-14 17:00:00', '2026-12-21 17:00:00', '2026-12-28 17:00:00'], $occ->map(fn ($o) => $o->starts_at->clone()->utc()->format('Y-m-d H:i:s'))->all());
        $this->assertSame([1, 2, 3], $occ->pluck('sequence')->all());
        $this->assertEqualsCanonicalizing($sessions, $occ->pluck('course_session_id')->all());

        // ── the instructor was told once, with the whole schedule ──
        $confirmed = $this->onlyMail(ProgramScheduleConfirmedMail::class, $instUser);
        $this->assertSame('تم نشر دورة «E2E Three Meeting Course» وتأكيد جدولها', $confirmed->envelope()->subject);
        $this->assertSame(3, substr_count($this->ics($confirmed), 'BEGIN:VEVENT'));
        $this->assertCount(1, $this->allProgramMail());

        // ── students register: one mail each, listing every meeting with its own EMC link ──
        foreach ($s as $student) {
            $this->register($student, $id);
        }
        $this->assertCount(4, $this->sent(ProgramRegistrationConfirmedMail::class));
        $regHtml = $this->html($this->onlyMail(ProgramRegistrationConfirmedMail::class, $s['s1']));
        $this->assertStringContainsString("https://app.emc.test/programs/{$slug}", $regHtml, 'the EMC program page');
        $this->assertStringNotContainsString('SECRET', $regHtml);
        $this->assertStringContainsString($this->when('الاثنين', '14 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $regHtml);
        $this->assertStringContainsString($this->when('الاثنين', '21 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $regHtml);
        $this->assertStringContainsString($this->when('الاثنين', '28 ديسمبر 2026', '20:00', '22:00', 'توقيت الرياض'), $regHtml);
        $this->assertStringContainsString($this->when('الثلاثاء', '15 ديسمبر 2026', '06:00', '08:00', 'توقيت أوكلاند'), $this->html($this->onlyMail(ProgramRegistrationConfirmedMail::class, $s['s3'])));

        // ── the share page for ONE meeting ──
        $share = $this->pub($s['s1'], 'GET', "/api/programs/{$slug}/sessions/{$codes[1]}/share")->assertOk()
            ->assertJsonPath('program.kind', 'course')->assertJsonPath('focus_code', $codes[1])
            ->assertJsonPath('links.session_url', "https://app.emc.test/programs/{$slug}/sessions/{$codes[1]}")
            ->assertJsonPath('links.share_url', "https://app.emc.test/programs/{$slug}")
            ->assertJsonCount(3, 'occurrences')->assertJsonPath('action.type', 'wait');
        $this->assertSame('2026-12-21T16:50:00Z', $share->json('action.opens_at'), 'opens ten minutes before THAT meeting');
        $this->pub($s['s1'], 'GET', "/api/programs/{$slug}/share")->assertOk()->assertJsonPath('focus_code', null)->assertJsonPath('links.session_url', null)
            ->assertJsonPath('action.opens_at', '2026-12-14T16:50:00Z');
        $this->pub($s['s1'], 'POST', "/api/programs/{$slug}/join")->assertStatus(422)->assertJsonPath('code', 'SESSION_REQUIRED');

        // ── MEETING 1 ──
        $this->at('2026-12-14 16:55:00');
        $this->pub($s['s1'], 'POST', "/api/programs/{$slug}/sessions/{$codes[0]}/join")->assertOk()->assertJsonPath('url', self::LINK);
        $this->pub($s['s1'], 'POST', "/api/programs/{$slug}/sessions/{$codes[0]}/join")->assertOk();
        $this->pub($s['s2'], 'POST', "/api/programs/{$slug}/sessions/{$codes[0]}/join")->assertOk();
        $this->pub($s['s1'], 'POST', "/api/programs/{$slug}/sessions/{$codes[1]}/join")->assertStatus(409)->assertJsonPath('code', 'NOT_YET_OPEN');
        $m1 = "/instructor/programs/{$id}/occurrences/{$occ[0]->id}/attendance";

        // another instructor and a student: refused
        $this->api($otherUser, 'GET', "/api{$m1}")->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->api($otherUser, 'PUT', "/api{$m1}", ['rows' => [['user_id' => $s['s1']->id, 'status' => 'present']]])->assertForbidden();
        $this->api($otherUser, 'POST', "/api{$m1}/approve")->assertForbidden();
        $this->api($s['s1'], 'GET', "/api{$m1}")->assertForbidden();
        $this->api($otherUser, 'GET', "/api/instructor/programs/{$id}/occurrences")->assertForbidden();

        // the assigned instructor reads, confirms (s1 joined and was there, s3 never pressed «انضمام» but was in the room: direct) and approves
        // round 4: a course join is a reference only (no attendance); a save after the start is the complete, confirmed save
        $this->assertSame(0, ProgramAttendance::query()->count(), 'a course join never records attendance');
        $this->at('2026-12-14 19:20:00');
        $this->api($instUser, 'GET', "/api{$m1}")->assertOk()
            ->assertJsonPath('summary.registered', 4)->assertJsonPath('summary.tried_join', 2)->assertJsonPath('summary.confirmed', 0)
            ->assertJsonPath('mode', 'manual')->assertJsonPath('can_edit', true)->assertJsonPath('summary.unmarked', 4)->assertJsonPath('sheet.awaiting_save', true);
        $this->api($instUser, 'PUT', "/api{$m1}", ['rows' => [
            ['user_id' => $s['s1']->id, 'status' => 'present'],
            ['user_id' => $s['s2']->id, 'status' => 'absent'],
            ['user_id' => $s['s3']->id, 'status' => 'present', 'source' => 'direct'],
        ]])->assertStatus(422)->assertJsonPath('code', 'INCOMPLETE_SHEET')->assertJsonPath('missing_user_ids', [$s['s4']->id]);
        $this->api($instUser, 'PUT', "/api{$m1}", ['rows' => [
            ['user_id' => $s['s1']->id, 'status' => 'present'],
            ['user_id' => $s['s2']->id, 'status' => 'absent'],
            ['user_id' => $s['s3']->id, 'status' => 'present', 'source' => 'direct'],
            ['user_id' => $s['s4']->id, 'status' => 'absent'],
        ]])->assertOk()->assertJsonPath('summary.confirmed', 2)->assertJsonPath('summary.tried_join', 2)->assertJsonPath('summary.registered', 4)
            ->assertJsonPath('sheet.confirmed', true)->assertJsonPath('sheet.confirmed_by.id', $instUser->id);
        $body = $this->api($instUser, 'GET', "/api{$m1}")->json();
        $this->assertEqualsCanonicalizing([$s['s1']->id, $s['s3']->id], collect($body['groups']['confirmed'])->pluck('user_id')->all());
        $this->assertEqualsCanonicalizing([$s['s1']->id, $s['s2']->id], collect($body['groups']['tried_join'])->pluck('user_id')->all(), 'three different groups: s2 tried but was absent, s3 was there without trying');
        $this->assertCount(4, $body['groups']['registered']);
        $this->api($instUser, 'POST', "/api{$m1}/approve")->assertOk()->assertJsonPath('sheet.status', 'approved')->assertJsonPath('sheet.approved_by.id', $instUser->id);
        $this->api($instUser, 'PUT', "/api{$m1}", ['rows' => [['user_id' => $s['s2']->id, 'status' => 'present']]])->assertStatus(423)->assertJsonPath('code', 'ATTENDANCE_SHEET_APPROVED');
        // the manager can still review it
        $this->api($manager, 'GET', "/api/admin/programs/{$id}/occurrences/{$occ[0]->id}/attendance")->assertOk()->assertJsonPath('sheet.status', 'approved');
        // the legacy attendance table mirrors a meeting that has a curriculum session
        $this->assertSame('present', Attendance::query()->where('course_session_id', $sessions[0])->where('user_id', $s['s1']->id)->value('status'));

        // no evaluation right after meeting 1, between meetings
        $this->at('2026-12-14 19:31:00');
        $this->evalRun();
        $this->at('2026-12-18 09:00:00');
        $this->evalRun();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'never between meetings');

        // ── MEETING 2 (own meeting link) ──
        $this->at('2026-12-21 16:52:00');
        $this->pub($s['s1'], 'POST', "/api/programs/{$slug}/sessions/{$codes[1]}/join")->assertOk()->assertJsonPath('url', self::SESSION_LINK);
        $this->pub($s['s4'], 'POST', "/api/programs/{$slug}/sessions/{$codes[1]}/join")->assertOk()->assertJsonPath('url', self::SESSION_LINK);
        $this->assertSame(2, ProgramJoinAttempt::query()->where('occurrence_id', $occ[1]->id)->count());
        $this->assertSame(2, ProgramJoinAttempt::query()->where('occurrence_id', $occ[0]->id)->count(), 'meeting 1 keeps its own attempts');
        // round 4: a save BEFORE the start is a draft (partial is fine), and `late` is no longer accepted on this path
        $this->at('2026-12-21 16:58:00');
        $m2 = "/api/instructor/programs/{$id}/occurrences/{$occ[1]->id}/attendance";
        $this->api($instUser, 'PUT', $m2, ['rows' => [['user_id' => $s['s1']->id, 'status' => 'late']]])->assertStatus(422)->assertJsonPath('code', 'INVALID_STATUS');
        $this->api($instUser, 'PUT', $m2, ['rows' => [
            ['user_id' => $s['s1']->id, 'status' => 'present'], ['user_id' => $s['s4']->id, 'status' => 'present'],
        ]])->assertOk()->assertJsonPath('summary.confirmed', 2)->assertJsonPath('summary.tried_join', 2)->assertJsonPath('sheet.status', 'draft');
        // the manager confirms this one from the admin side: «confirm what is saved» needs every registered participant marked
        $this->at('2026-12-21 19:20:00');
        $admin2 = "/api/admin/programs/{$id}/occurrences/{$occ[1]->id}/attendance";
        $this->api($manager, 'POST', "{$admin2}/approve")->assertStatus(422)->assertJsonPath('code', 'INCOMPLETE_SHEET');
        $this->api($manager, 'PUT', $admin2, ['rows' => [['user_id' => $s['s2']->id, 'status' => 'absent'], ['user_id' => $s['s3']->id, 'status' => 'absent']]])
            ->assertOk()->assertJsonPath('sheet.status', 'approved')->assertJsonPath('sheet.approved_by.id', $manager->id);
        $this->at('2026-12-21 19:31:00');
        $this->evalRun();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'the last meeting has not happened yet');

        // ── MEETING 3: ended, but its sheet is still a draft ──
        $this->at('2026-12-28 16:55:00');
        $this->pub($s['s1'], 'POST', "/api/programs/{$slug}/sessions/{$codes[2]}/join")->assertOk()->assertJsonPath('url', self::LINK);
        // (round 4: a partial save is a draft only before the start)
        $this->api($instUser, 'PUT', "/api/instructor/programs/{$id}/occurrences/{$occ[2]->id}/attendance", ['rows' => [['user_id' => $s['s1']->id, 'status' => 'present']]])->assertOk()->assertJsonPath('sheet.status', 'draft');
        $this->at('2026-12-28 19:20:00');
        $this->at('2026-12-29 12:00:00');
        $this->evalRun();
        $this->assertSame(0, ProgramEvaluationInvitation::query()->count(), 'no evaluation until EVERY sheet is approved');

        // unique participants confirmed in at least one meeting: {s1, s3} + {s1, s4} + {s1} = 3 people, 5 rows
        $stats = $this->api($instUser, 'GET', "/api/instructor/programs/{$id}/occurrences")->assertOk();
        $stats->assertJsonPath('unique_attended', 3);
        $this->assertSame([2, 2, 1], collect($stats->json('occurrences'))->pluck('counts.confirmed')->all());
        $this->assertSame(9, ProgramAttendance::query()->count(), '4 + 4 + 1 rows (absent included: round 4 sheets are complete)');
        $this->assertSame(['approved', 'approved', 'draft'], collect($stats->json('occurrences'))->pluck('sheet_status')->all());
        $overview = $this->api($manager, 'GET', "/api/admin/programs/{$id}/overview")->assertOk();
        $overview->assertJsonPath('counts.confirmed_unique', 3)->assertJsonPath('counts.registered', 4)->assertJsonPath('counts.tried_join_unique', 3)->assertJsonPath('program.kind', 'course');

        // the instructor confirms the last sheet (complete): NOW the evaluation goes out, once, to the three who were there
        $m3 = "/api/instructor/programs/{$id}/occurrences/{$occ[2]->id}/attendance";
        $this->api($instUser, 'POST', "{$m3}/approve")->assertStatus(422)->assertJsonPath('code', 'INCOMPLETE_SHEET');
        $this->api($instUser, 'PUT', $m3, ['rows' => [
            ['user_id' => $s['s2']->id, 'status' => 'absent'], ['user_id' => $s['s3']->id, 'status' => 'absent'], ['user_id' => $s['s4']->id, 'status' => 'absent'],
        ]])->assertOk()->assertJsonPath('sheet.status', 'approved');
        $this->at('2026-12-29 12:30:00');
        $this->evalRun();
        $this->evalRun();
        $this->assertSame(3, ProgramEvaluationInvitation::query()->count());
        $this->assertEqualsCanonicalizing([$s['s1']->id, $s['s3']->id, $s['s4']->id], ProgramEvaluationInvitation::query()->pluck('user_id')->all());
        $this->assertCount(0, $this->sent(ProgramEvaluationInviteMail::class, $s['s2']), 'absent / only tried to join');
        foreach ([$s['s1'], $s['s3'], $s['s4']] as $person) {
            $this->assertSame('course', $this->onlyMail(ProgramEvaluationInviteMail::class, $person)->kind);
        }
        $this->assertSame('قيّم الدورة «E2E Three Meeting Course» — مركز EMC', $this->onlyMail(ProgramEvaluationInviteMail::class, $s['s1'])->envelope()->subject);

        // each answers (one of the three)
        $token = $this->tokenOf($this->onlyMail(ProgramEvaluationInviteMail::class, $s['s3']));
        $this->pub($s['s3'], 'POST', '/api/program-evaluations/submit', ['token' => $token, 'answers' => $this->validAnswers()])->assertCreated();
        $eval = $this->api($manager, 'GET', "/api/admin/programs/{$id}/evaluations")->assertOk();
        $eval->assertJsonPath('invited', 3)->assertJsonPath('responses', 1)->assertJsonPath('completed', false);
        $this->assertEquals(33.3, $eval->json('response_rate'));

        $this->assertMeetingLinkOnlyInJoins();
        $this->assertNoMeetingLinkInAnyMail();
        $this->assertNotNull($inst);
    }

    public function test_a_meeting_code_of_another_program_is_not_found_and_per_meeting_codes_never_cross_programs(): void
    {
        [$a, $slugA, $codesA] = $this->confirmedCourse('E2E Course A');
        [$b, $slugB, $codesB] = $this->confirmedCourse('E2E Course B');
        $member = $this->student('عضو', 'Asia/Riyadh');
        $this->register($member, $a);
        $this->register($member, $b);

        $this->pub($member, 'GET', "/api/programs/{$slugA}/sessions/{$codesB[0]}/share")->assertNotFound();
        $this->pub($member, 'GET', "/api/programs/{$slugA}/sessions/nope/share")->assertNotFound();
        $this->at('2026-12-14 16:55:00');
        $this->pub($member, 'POST', "/api/programs/{$slugA}/sessions/{$codesB[0]}/join")->assertNotFound();
        $this->assertSame(0, ProgramJoinAttempt::query()->count());
        $this->assertSame([], array_values(array_intersect($codesA, $codesB)));
        $this->pub($member, 'POST', "/api/programs/{$slugB}/sessions/{$codesB[0]}/join")->assertOk();
        $this->assertSame(1, ProgramJoinAttempt::query()->count());
    }

    // ══ F. DAYLIGHT SAVING ═══════════════════════════════════════════════════

    public function test_a_schedule_on_the_missing_or_the_repeated_hour_is_refused_with_the_arabic_reason(): void
    {
        $manager = $this->manager();

        $gap = $this->api($manager, 'POST', '/api/admin/courses', $this->workshopPayload('E2E DST Gap', ['start_date' => '2026-03-29', 'end_date' => '2026-03-29', 'start_time' => '02:30', 'end_time' => '04:00']));
        $gap->assertStatus(422)->assertJsonPath('errors.start_time.0', 'هذا الوقت غير موجود بتوقيت هولندا يوم التحوّل إلى التوقيت الصيفي، اختر وقتًا آخر');
        $this->assertSame(0, Course::query()->where('title', 'E2E DST Gap')->count(), 'nothing was saved');

        $repeat = $this->api($manager, 'POST', '/api/admin/courses', $this->workshopPayload('E2E DST Repeat', ['start_date' => '2026-10-25', 'end_date' => '2026-10-25', 'start_time' => '02:30', 'end_time' => '04:00']));
        $repeat->assertStatus(422)->assertJsonPath('errors.start_time.0', 'هذا الوقت يتكرر مرتين بتوقيت هولندا يوم التحوّل إلى التوقيت الشتوي، اختر وقتًا آخر');
        $this->assertSame(0, Course::query()->where('title', 'E2E DST Repeat')->count());

        // the END time is checked the same way
        $this->api($manager, 'POST', '/api/admin/courses', $this->workshopPayload('E2E DST End Gap', ['start_date' => '2026-03-29', 'end_date' => '2026-03-29', 'start_time' => '01:00', 'end_time' => '02:30']))
            ->assertStatus(422)->assertJsonPath('errors.end_time.0', 'هذا الوقت غير موجود بتوقيت هولندا يوم التحوّل إلى التوقيت الصيفي، اختر وقتًا آخر');

        // moving an existing, valid draft onto the missing / repeated hour through PUT is refused too, and the draft is untouched
        [$id] = $this->createWorkshop($manager, 'E2E DST Move');
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['start_date' => '2026-03-29', 'end_date' => '2026-03-29', 'start_time' => '02:30', 'end_time' => '04:00'])
            ->assertStatus(422)->assertJsonPath('errors.start_time.0', 'هذا الوقت غير موجود بتوقيت هولندا يوم التحوّل إلى التوقيت الصيفي، اختر وقتًا آخر');
        $this->assertSame('2026-12-14', Course::query()->findOrFail($id)->start_date->format('Y-m-d'));
        $this->assertSame('2026-12-14 17:00:00', $this->occurrenceOf($id)->starts_at->clone()->utc()->format('Y-m-d H:i:s'));

        // a time on the transition day that DOES exist (the hour after the gap) is accepted
        $this->api($manager, 'PUT', "/api/admin/courses/{$id}", ['start_date' => '2026-03-29', 'end_date' => '2026-03-29', 'start_time' => '03:30', 'end_time' => '05:00'])->assertOk();
        $this->assertSame('2026-03-29 01:30:00', $this->occurrenceOf($id)->starts_at->clone()->utc()->format('Y-m-d H:i:s'), '03:30 CEST = 01:30 UTC');
    }

    public function test_the_same_wall_clock_is_stored_as_different_utc_instants_either_side_of_the_change_and_each_recipient_reads_it_right(): void
    {
        $this->at('2026-03-01 09:00:00');
        $manager = $this->manager();
        [$instUser, $inst] = $this->instructor('Asia/Riyadh', 'منى');
        $riyadh = $this->student('سارة', 'Asia/Riyadh');
        $auckland = $this->student('ليلى', 'Pacific/Auckland');
        $guest = null;

        // Sunday 2026-03-22 18:00 CET (UTC+1) and Sunday 2026-03-29 18:00 CEST (UTC+2), the day the clocks changed
        [$before] = $this->createWorkshop($manager, 'E2E DST Before', ['start_date' => '2026-03-22', 'end_date' => '2026-03-22']);
        [$after] = $this->createWorkshop($manager, 'E2E DST After', ['start_date' => '2026-03-29', 'end_date' => '2026-03-29']);
        $this->assertSame('2026-03-22 17:00:00', $this->occurrenceOf($before)->starts_at->clone()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-22 19:00:00', $this->occurrenceOf($before)->ends_at->clone()->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-29 16:00:00', $this->occurrenceOf($after)->starts_at->clone()->utc()->format('Y-m-d H:i:s'), 'summer time: 18:00 = 16:00 UTC');
        $this->assertSame('2026-03-29 18:00:00', $this->occurrenceOf($after)->ends_at->clone()->utc()->format('Y-m-d H:i:s'));

        // the API shows the right offset in each
        $this->api($manager, 'GET', "/api/admin/programs/{$before}/overview")->assertOk()->assertJsonPath('schedule.occurrences.0.starts_at_utc', '2026-03-22T17:00:00Z');
        $nlAfter = (string) $this->api($manager, 'GET', "/api/admin/programs/{$after}/overview")->assertOk()->json('schedule.occurrences.0.starts_at_nl');
        $this->assertStringStartsWith('2026-03-29T18:00:00', $nlAfter);
        $this->assertStringContainsString('+02:00', $nlAfter);

        foreach ([$before, $after] as $id) {
            $this->assign($manager, $id, $inst);
            $this->publish($manager, $id)->assertOk();
            $this->register($riyadh, $id);
            $this->register($auckland, $id);
        }

        // Riyadh never changes its offset (UTC+3): the SAME Netherlands wall clock reads one hour earlier after the change
        $beforeConf = $this->sent(ProgramScheduleConfirmedMail::class)->first(fn ($m) => str_contains($m->program['subject'], 'E2E DST Before'));
        $afterConf = $this->sent(ProgramScheduleConfirmedMail::class)->first(fn ($m) => str_contains($m->program['subject'], 'E2E DST After'));
        $this->assertStringContainsString($this->when('الأحد', '22 مارس 2026', '20:00', '22:00', 'توقيت الرياض'), $this->html($beforeConf));
        $this->assertStringContainsString($this->when('الأحد', '22 مارس 2026', '18:00', '20:00', 'بتوقيت هولندا'), $this->html($beforeConf));
        $this->assertStringContainsString($this->when('الأحد', '29 مارس 2026', '19:00', '21:00', 'توقيت الرياض'), $this->html($afterConf));
        $this->assertStringContainsString($this->when('الأحد', '29 مارس 2026', '18:00', '20:00', 'بتوقيت هولندا'), $this->html($afterConf), 'the Netherlands wall clock is unchanged');
        $this->assertStringContainsString('DTSTART:20260329T160000Z', $this->ics($afterConf));
        $this->assertStringContainsString('DTSTART:20260322T170000Z', $this->ics($beforeConf));

        // the recipient whose calendar day differs (NZDT, UTC+13 on both dates)
        $akBefore = $this->sent(ProgramRegistrationConfirmedMail::class, $auckland)->first(fn ($m) => str_contains($m->program['subject'], 'E2E DST Before'));
        $akAfter = $this->sent(ProgramRegistrationConfirmedMail::class, $auckland)->first(fn ($m) => str_contains($m->program['subject'], 'E2E DST After'));
        $this->assertStringContainsString($this->when('الاثنين', '23 مارس 2026', '06:00', '08:00', 'توقيت أوكلاند'), $this->html($akBefore));
        $this->assertStringContainsString($this->when('الاثنين', '30 مارس 2026', '05:00', '07:00', 'توقيت أوكلاند'), $this->html($akAfter));
        $this->assertStringContainsString('يختلف التاريخ', $this->html($akAfter), 'the date differs from the Netherlands date and the message says so');

        // moving the CET workshop across the change keeps every recipient consistent: previous in winter, new in summer
        $this->forgetMail();
        $this->api($manager, 'PUT', "/api/admin/courses/{$before}", ['start_date' => '2026-03-29', 'end_date' => '2026-03-29'])->assertOk();
        $moved = $this->onlyMail(ProgramScheduleUpdatedMail::class, $instUser);
        $mh = $this->html($moved);
        $this->assertStringContainsString($this->when('الأحد', '22 مارس 2026', '20:00', '22:00', 'توقيت الرياض'), $mh, 'previous: CET');
        $this->assertStringContainsString($this->when('الأحد', '29 مارس 2026', '19:00', '21:00', 'توقيت الرياض'), $mh, 'new: CEST, so Riyadh sees one hour earlier');
        $this->assertSame('2026-03-29 16:00:00', $this->occurrenceOf($before)->starts_at->clone()->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($guest);
    }

    // ══ G. LEGACY INVALID SCHEDULES ══════════════════════════════════════════

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function legacyInvalidSchedules(): array
    {
        return [
            'end before start' => [['start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'start_time' => '20:00', 'end_time' => '18:00'], 'جدول هذه الورشة غير صالح: وقت الانتهاء يسبق وقت البداية'],
            'spans two days' => [['start_date' => '2026-12-14', 'end_date' => '2026-12-15', 'start_time' => '18:00', 'end_time' => '20:00'], 'جدول هذه الورشة غير صالح: الورشة تمتد على أكثر من يوم؛ يجب أن تبدأ وتنتهي في اليوم نفسه'],
            'time that does not exist' => [['start_date' => '2026-03-29', 'end_date' => '2026-03-29', 'start_time' => '02:30', 'end_time' => '04:00'], 'جدول هذه الورشة غير صالح: وقت البداية: هذا الوقت غير موجود بتوقيت هولندا يوم التحوّل إلى التوقيت الصيفي، اختر وقتًا آخر'],
        ];
    }

    /** @dataProvider legacyInvalidSchedules */
    #[\PHPUnit\Framework\Attributes\DataProvider('legacyInvalidSchedules')]
    public function test_a_legacy_invalid_workshop_is_not_touched_by_an_unrelated_edit_and_cannot_be_published(array $schedule, string $reason): void
    {
        $manager = $this->manager();
        [, $inst] = $this->instructor('Asia/Riyadh', 'منى');
        $course = Course::factory()->create(array_merge([
            'title' => 'ورشة قديمة', 'status' => 'draft', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'location_type' => 'online', 'meeting_link' => self::LINK, 'instructor_id' => $inst->id, 'registration_open' => true,
        ], $schedule));
        $stored = Course::query()->whereKey($course->id)->first(['start_date', 'end_date', 'start_time', 'end_time'])->getAttributes();
        $this->assertSame(0, ProgramOccurrence::query()->where('course_id', $course->id)->count(), 'an invalid schedule never becomes a meeting');

        // editing only the title / capacity / description: 200, and the saved schedule is byte-for-byte the same
        $this->api($manager, 'PUT', "/api/admin/courses/{$course->id}", ['title' => 'عنوان جديد للورشة القديمة', 'capacity' => 12, 'description' => 'وصف جديد'])
            ->assertOk()->assertJsonPath('data.title', 'عنوان جديد للورشة القديمة');
        $after = Course::query()->whereKey($course->id)->first(['start_date', 'end_date', 'start_time', 'end_time'])->getAttributes();
        $this->assertSame($stored, $after, 'a title edit never rewrites a legacy schedule');
        $this->assertSame(0, ProgramOccurrence::query()->where('course_id', $course->id)->count());
        $this->assertCount(0, $this->allProgramMail());

        // publishing it is refused with the reason, and the program stays a draft
        $this->publish($manager, $course->id)->assertStatus(422)->assertJsonPath('code', 'SCHEDULE_INVALID')->assertJsonPath('message', $reason)->assertJsonPath('errors.schedule.0', $reason);
        $this->api($manager, 'PUT', "/api/admin/courses/{$course->id}", ['title' => 'عنوان آخر', 'status' => 'published'])->assertStatus(422)->assertJsonPath('code', 'SCHEDULE_INVALID');
        $fresh = Course::query()->findOrFail($course->id);
        $this->assertSame('draft', $fresh->status);
        $this->assertSame($stored, $fresh->only(['start_date', 'end_date', 'start_time', 'end_time']) === [] ? [] : Course::query()->whereKey($course->id)->first(['start_date', 'end_date', 'start_time', 'end_time'])->getAttributes());
        $this->assertCount(0, $this->allProgramMail());
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $course->id)->value('confirmed_at'));

        // fixing the schedule (a request that carries schedule fields) makes it publishable
        $this->api($manager, 'PUT', "/api/admin/courses/{$course->id}", ['start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'start_time' => '18:00', 'end_time' => '20:00'])->assertOk();
        $this->publish($manager, $course->id)->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertCount(1, $this->sent(ProgramScheduleConfirmedMail::class));
    }

    public function test_a_legacy_invalid_published_workshop_is_not_confirmed_and_sends_nothing_when_edited(): void
    {
        $manager = $this->manager();
        [, $inst] = $this->instructor('Asia/Riyadh', 'منى');
        $course = Course::factory()->create([
            'title' => 'ورشة منشورة قديمة', 'status' => 'published', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'location_type' => 'online', 'instructor_id' => $inst->id, 'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'start_time' => '20:00', 'end_time' => '18:00',
        ]);

        $this->api($manager, 'PUT', "/api/admin/courses/{$course->id}", ['title' => 'عنوان معدّل'])->assertOk();
        $this->api($manager, 'PUT', "/api/admin/courses/{$course->id}", ['status' => 'published'])->assertOk();   // already published: not a publish action
        $this->assertSame('20:00', substr((string) Course::query()->findOrFail($course->id)->start_time, 0, 5));
        $this->assertSame('18:00', substr((string) Course::query()->findOrFail($course->id)->end_time, 0, 5));
        $this->assertCount(0, $this->allProgramMail());
        $this->assertNull(ProgramScheduleState::query()->where('course_id', $course->id)->value('confirmed_at'), 'a contradictory schedule is never confirmed');
        $this->assertSame(0, ProgramOccurrence::query()->where('course_id', $course->id)->count());
    }

    // ══ H. SECURITY SPOT CHECKS ══════════════════════════════════════════════

    public function test_security_the_meeting_link_foreign_codes_guests_and_calendar_signatures(): void
    {
        [$id, $slug, $instUser, , $manager] = $this->confirmedWorkshop('E2E Security Workshop');
        [$otherId, , , , $otherManager] = $this->confirmedWorkshop('E2E Other Workshop');
        $member = $this->student('عضو', 'Asia/Riyadh');
        $outsider = $this->student('خارجي', 'Asia/Riyadh');
        $this->register($member, $id);
        $this->register($outsider, $otherId);
        $occ = $this->occurrenceOf($id);
        $foreign = $this->occurrenceOf($otherId);
        $this->at('2026-12-14 16:55:00');

        // ── the public surfaces never carry the external link ──
        foreach (["/api/workshops", "/api/workshops/{$slug}", '/api/programs', '/api/programs?type=workshop', "/api/courses/{$slug}", "/api/programs/{$slug}/share", "/api/programs/{$slug}/sessions/{$occ->code}/share"] as $uri) {
            $this->assertContains($this->pub(null, 'GET', $uri)->status(), [200, 404], $uri);
            $this->pub($outsider, 'GET', $uri);
            if (str_contains($uri, '/share')) {   // the enrolled participant's own detail endpoints are covered by the dedicated (failing) test below
                $this->pub($member, 'GET', $uri);
            }
        }
        // the registration answer itself
        $second = $this->student('تسجيل جديد', 'Asia/Dubai');
        $this->api($second, 'POST', "/api/courses/{$id}/register", [])->assertCreated();   // its body is checked by the dedicated leak test

        // ── a guest cannot join; a participant of ANOTHER program cannot join this one ──
        $this->pub(null, 'POST', "/api/programs/{$slug}/join")->assertUnauthorized();
        $this->pub(null, 'POST', "/api/programs/{$slug}/sessions/{$occ->code}/join")->assertUnauthorized();
        $this->pub($outsider, 'POST', "/api/programs/{$slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');
        $this->pub($instUser, 'POST', "/api/programs/{$slug}/join")->assertForbidden();

        // ── another program's occurrence code: 404 everywhere, even for a participant who is enrolled in both ──
        $this->register($member, $otherId);
        $this->pub($member, 'GET', "/api/programs/{$slug}/sessions/{$foreign->code}/share")->assertNotFound();
        $this->pub($member, 'POST', "/api/programs/{$slug}/sessions/{$foreign->code}/join")->assertNotFound();
        $this->pub(null, 'GET', "/api/programs/{$slug}/sessions/{$foreign->code}/share")->assertNotFound();
        $this->assertSame(0, ProgramJoinAttempt::query()->where('occurrence_id', $foreign->id)->count());

        // ── a link inside the window, by the one entitled user: the only place the link appears ──
        $this->pub($member, 'POST', "/api/programs/{$slug}/sessions/{$occ->code}/join")->assertOk()->assertJsonPath('url', self::LINK);

        // ── calendar links: signed or nothing ──
        $mail = $this->sent(ProgramRegistrationConfirmedMail::class, $member)->first(fn ($m) => str_contains($this->html($m), "/programs/{$slug}"));
        $this->assertNotNull($mail);
        $urls = $this->calendarUrls($mail);
        $this->assertNotEmpty($urls);
        $occUrl = collect($urls)->first(fn (string $u) => str_contains($u, "/occurrences/{$occ->id}.ics"));
        $this->assertNotNull($occUrl);
        $this->assertStringContainsString('signature=', $occUrl);
        $this->api(null, 'GET', $occUrl)->assertOk();
        $this->api(null, 'GET', preg_replace('/signature=[a-f0-9]+/', 'signature='.str_repeat('0', 64), $occUrl))->assertForbidden();
        $this->api(null, 'GET', str_replace("/occurrences/{$occ->id}.ics", "/occurrences/{$foreign->id}.ics", $occUrl))->assertForbidden();
        $this->api(null, 'GET', str_replace("/programs/{$id}/", "/programs/{$otherId}/", $occUrl))->assertForbidden();
        $this->api(null, 'GET', "/api/calendar/programs/{$id}/occurrences/{$occ->id}.ics")->assertForbidden();
        $this->api(null, 'GET', "/api/calendar/programs/{$id}.ics")->assertForbidden();
        $this->assertStringNotContainsString('SECRET-LINK', (string) $this->api(null, 'GET', $occUrl)->getContent());

        // ── evaluation token: random, mailed once, stored only as a hash; a wrong / truncated one tells nothing ──
        // (round 4: the member's accepted join above recorded her present; a workshop sheet takes no manual save nor approval)
        $this->at('2026-12-14 19:10:00');
        $this->assertSame('emc', ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('user_id', $member->id)->value('source'));
        $this->at('2026-12-14 19:30:00');
        $this->evalRun();
        $token = $this->tokenOf($this->onlyMail(ProgramEvaluationInviteMail::class, $member));
        $inv = ProgramEvaluationInvitation::query()->where('user_id', $member->id)->firstOrFail();
        $this->assertSame(hash('sha256', $token), $inv->token_hash);
        $this->assertSame(64, strlen($inv->token_hash));
        $this->assertNotSame($token, $inv->token_hash);
        $this->assertStringNotContainsString($token, json_encode(\Illuminate\Support\Facades\DB::table('program_evaluation_invitations')->get()));
        $this->assertStringNotContainsString($token, json_encode(\Illuminate\Support\Facades\DB::table('program_notifications')->get()));
        $this->assertStringNotContainsString($token, json_encode(\Illuminate\Support\Facades\DB::table('notification_logs')->get()));
        // a wrong token GUARANTEED to differ from the real one (its last character replaced by a different one)
        $wrong = substr($token, 0, -1).(substr($token, -1) === 'x' ? 'y' : 'x');
        $this->assertNotSame($token, $wrong);
        $this->pub($member, 'POST', '/api/program-evaluations/inspect', ['token' => $wrong])->assertOk()->assertJsonPath('state', 'invalid');
        $this->pub($member, 'POST', '/api/program-evaluations/inspect', ['token' => $inv->token_hash])->assertOk()->assertJsonPath('state', 'invalid');   // the hash is not a credential
        $this->pub($member, 'POST', '/api/program-evaluations/submit', ['token' => $inv->token_hash, 'answers' => $this->validAnswers()])->assertStatus(404);
        $this->assertSame(0, ProgramEvaluationResponse::query()->count());

        $this->assertMeetingLinkOnlyInJoins();
        $this->assertNoMeetingLinkInAnyMail();
        $this->assertNotNull($otherManager);
    }

    public function test_security_a_guest_never_receives_the_meeting_link_from_any_catalogue_or_detail_endpoint(): void
    {
        [$id, $slug] = $this->confirmedWorkshop('E2E Guest Surface');
        $member = $this->student('عضو', 'Asia/Riyadh');
        $this->register($member, $id);
        $this->at('2026-12-14 16:55:00');
        foreach (['/api/workshops', "/api/workshops/{$slug}", '/api/programs', '/api/courses', "/api/courses/{$slug}", "/api/programs/{$slug}/share"] as $uri) {
            $r = $this->api(null, 'GET', $uri);
            $this->assertNotSame(500, $r->status(), $uri);
            $this->assertStringNotContainsString('SECRET-LINK', (string) $r->getContent(), "guest GET {$uri}");
        }
    }

    public function test_security_an_enrolled_participants_own_endpoints_do_not_expose_the_workshops_meeting_url(): void
    {
        [$id, $slug] = $this->confirmedWorkshop('E2E Participant Surface');
        $member = $this->student('عضو', 'Asia/Riyadh');
        $this->register($member, $id);
        $this->at('2026-12-14 16:55:00');

        $leaks = [];
        foreach (['/api/student/registrations', '/api/student/courses', '/api/student/dashboard', '/api/student/upcoming-sessions', '/api/student/sessions', '/api/student/learning', '/api/student/available-courses', "/api/workshops/{$slug}", "/api/courses/{$slug}"] as $uri) {
            $r = $this->api($member, 'GET', $uri);
            if (str_contains((string) $r->getContent(), 'SECRET-LINK')) {
                $leaks[] = $uri;
            }
        }
        // the registration answer itself, for a brand new participant
        $fresh = $this->student('تسجيل جديد', 'Asia/Dubai');
        $reg = $this->api($fresh, 'POST', "/api/courses/{$id}/register", [])->assertCreated();
        if (str_contains((string) $reg->getContent(), 'SECRET-LINK')) {
            $leaks[] = 'POST /api/courses/{id}/register';
        }
        $this->assertSame([], $leaks, 'the external meeting URL of a one-session workshop must only be returned by POST .../join');
    }

    private function statusOf(Registration $r): string
    {
        $s = $r->status;

        return $s instanceof \BackedEnum ? (string) $s->value : (string) $s;
    }

    private function onlyMailAfter(Collection $mails, User $to): \Illuminate\Mail\Mailable
    {
        $found = $mails->filter(fn ($m) => $m->hasTo($to->email))->values();
        $this->assertCount(1, $found, 'one message to '.$to->email);

        return $found->first();
    }
}
