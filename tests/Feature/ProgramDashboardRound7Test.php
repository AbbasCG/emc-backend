<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\ClassGroupStudent;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\ProgramAttendance;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\ProgramSuggestionView;
use App\Models\Registration;
use App\Models\Track;
use App\Models\User;
use App\Services\ProgramOccurrenceService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Round 7: the dashboard join cards (same decision as join()), workshop suggestions, the registration source, suggestion views and the
 * admin «أثر اقتراحات الورش» metrics.
 */
class ProgramDashboardRound7Test extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/room/secret-r7';

    private const CARDS = '/api/student/program-join-cards';

    private const SUGG = '/api/student/workshop-suggestions';

    private const IMPACT = '/api/admin/programs-suggestions/overview';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function workshop(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'meeting_link' => self::LINK, 'capacity' => 20, 'registration_open' => true,
        ], $over)));
    }

    private function paidWorkshop(array $over = []): Course
    {
        return $this->workshop(array_merge(['type' => 'paid', 'is_paid' => true, 'price' => 50, 'currency' => 'EUR', 'finance_approval_status' => 'approved'], $over));
    }

    private function course(array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => 'course', 'capacity' => 20, 'registration_open' => true, 'meeting_link' => self::LINK,
        ], $over)));
    }

    private function occurrence(Course $course, string $starts = '2026-09-10 12:05:00', string $ends = '2026-09-10 13:00:00', array $over = []): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create(array_merge([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(),
            'sequence' => (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1,
            'starts_at' => $starts, 'ends_at' => $ends, 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ], $over));
    }

    private function user(array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    private function enroll(User $user, Course $course, string $status = 'registered', ?string $source = null): Registration
    {
        return Registration::withoutEvents(function () use ($user, $course, $status, $source) {
            $r = new Registration([
                'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email,
                'phone' => '0500000000', 'status' => $status,
            ]);
            $r->acquisition_source = $source;
            $r->save();

            return $r;
        });
    }

    private function instructorOf(Course $course): User
    {
        $user = $this->user(['role' => 'instructor']);
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);
        Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());

        return $user;
    }

    private function codes(array $items, string $key = 'occurrence'): array
    {
        return array_map(fn ($i) => $i[$key]['code'] ?? $i[$key]['id'], $items);
    }

    // ── §1 join cards ────────────────────────────────────────────────────────

    public function test_join_cards_list_open_and_upcoming_meetings_within_the_horizon_and_never_the_link(): void
    {
        $user = $this->user(['timezone' => 'Asia/Riyadh']);

        $open = $this->workshop(['title' => 'ورشة مفتوحة']);
        $openOcc = $this->occurrence($open, '2026-09-10 12:05:00', '2026-09-10 13:00:00');     // opens 11:55 → open
        $this->enroll($user, $open);

        $course = $this->course(['title' => 'دورة']);
        $soon = $this->occurrence($course, '2026-09-11 08:00:00', '2026-09-11 09:00:00', ['title' => 'اللقاء الثاني']);   // opens in ~20h
        $this->occurrence($course, '2026-09-11 13:00:00', '2026-09-11 14:00:00');                                       // opens in 24h50 → out
        $this->occurrence($course, '2026-09-10 09:00:00', '2026-09-10 10:00:00');                                       // ended → out
        $this->occurrence($course, '2026-09-10 12:30:00', '2026-09-10 13:00:00', ['status' => 'cancelled']);            // cancelled → out
        $this->enroll($user, $course);

        Sanctum::actingAs($user);
        $res = $this->getJson(self::CARDS)->assertOk();

        $res->assertJsonPath('server_now', '2026-09-10T12:00:00Z')->assertJsonPath('timezone_hint', 'Asia/Riyadh');
        $items = $res->json('items');
        $this->assertSame([$openOcc->code, $soon->code], $this->codes($items));

        $this->assertSame([
            'course' => ['id' => $open->id, 'slug' => $open->slug, 'title' => 'ورشة مفتوحة', 'kind' => 'workshop', 'cover_url' => null],
            'occurrence' => ['id' => $openOcc->id, 'code' => $openOcc->code, 'title' => null, 'starts_at' => '2026-09-10T12:05:00Z', 'ends_at' => '2026-09-10T13:00:00Z', 'opens_at' => '2026-09-10T11:55:00Z'],
            'state' => 'open', 'blocked' => null, 'join' => ['slug' => $open->slug, 'code' => $openOcc->code],
        ], $items[0]);
        $this->assertSame('upcoming', $items[1]['state']);
        $this->assertSame('course', $items[1]['course']['kind']);
        $this->assertSame('اللقاء الثاني', $items[1]['occurrence']['title']);
        $this->assertSame('2026-09-11T07:50:00Z', $items[1]['occurrence']['opens_at']);

        $this->assertStringNotContainsString('meet.example.test', $res->getContent());
        $this->assertStringNotContainsString('secret-r7', $res->getContent());
    }

    public function test_join_cards_exclude_hidden_class_scoped_instructor_pending_and_unpublished_and_flag_blocked_ones(): void
    {
        $user = $this->user();
        $course = $this->course();
        $this->enroll($user, $course);

        $hidden = $this->occurrence($course, '2026-09-10 12:05:00', '2026-09-10 13:00:00');
        $hidden->forceFill(['course_session_id' => CourseSession::query()->create(['course_id' => $course->id, 'title' => 'مخفي', 'status' => 'scheduled', 'is_visible' => false])->id])->save();
        $group = ClassGroup::create(['course_id' => $course->id, 'level_code' => 'B1', 'name' => 'B1', 'capacity' => 10, 'status' => 'active']);
        $classed = $this->occurrence($course, '2026-09-10 12:06:00', '2026-09-10 13:00:00');
        $classed->forceFill(['course_session_id' => CourseSession::query()->create(['course_id' => $course->id, 'title' => 'صف', 'status' => 'scheduled', 'class_group_id' => $group->id])->id])->save();

        $taught = $this->workshop();
        $this->occurrence($taught);
        $teacher = $this->instructorOf($taught);
        $this->enroll($teacher, $taught);

        $pendingWs = $this->paidWorkshop();
        $this->occurrence($pendingWs);
        $this->enroll($user, $pendingWs, 'pending_payment');

        $draft = $this->workshop(['status' => 'draft']);
        $this->occurrence($draft);
        $this->enroll($user, $draft);

        $noLink = $this->workshop(['meeting_link' => null]);
        $noLinkOcc = $this->occurrence($noLink);
        $this->enroll($user, $noLink);

        Sanctum::actingAs($user);
        $items = $this->getJson(self::CARDS)->assertOk()->json('items');
        $this->assertSame([$noLinkOcc->code], $this->codes($items));
        $this->assertSame('NO_LINK', $items[0]['blocked']);

        // the class member sees the class meeting; the instructor sees nothing of what he teaches
        $member = $this->user();
        ClassGroupStudent::query()->create(['class_group_id' => $group->id, 'user_id' => $member->id, 'status' => 'assigned']);
        $this->enroll($member, $course);
        Sanctum::actingAs($member);
        $this->assertSame([$classed->code], $this->codes($this->getJson(self::CARDS)->json('items')));

        Sanctum::actingAs($teacher);
        $this->assertSame([], $this->getJson(self::CARDS)->json('items'));

        // an unverified account still sees its meeting, blocked
        // an account created AFTER e-mail verification launched (this test's clock is before the real 2026-10-13 launch, so the launch
        // day is moved before it): no legacy grace (ProgramEmailCheck)
        config(['program_journey.email_verification_required_since' => '2026-09-01']);
        $unverified = $this->user(['email_verified_at' => null]);
        $this->enroll($unverified, $noLink);
        Sanctum::actingAs($unverified);
        $this->getJson(self::CARDS)->assertJsonPath('items.0.blocked', 'EMAIL_NOT_VERIFIED');
    }

    public function test_a_card_is_offered_exactly_when_join_accepts_and_join_still_counts_one_row_and_records_presence(): void
    {
        $user = $this->user();
        $ws = $this->workshop();
        $occ = $this->occurrence($ws);
        $course = $this->course();
        $upcoming = $this->occurrence($course, '2026-09-10 15:00:00', '2026-09-10 16:00:00');
        $this->enroll($user, $ws);
        $this->enroll($user, $course);

        Sanctum::actingAs($user);
        $items = collect($this->getJson(self::CARDS)->json('items'))->keyBy('occurrence.code');

        // open + unblocked ⇔ join 200; upcoming ⇔ NOT_YET_OPEN
        $this->assertSame('open', $items[$occ->code]['state']);
        $this->postJson("/api/programs/{$ws->slug}/sessions/{$occ->code}/join")->assertOk()->assertJsonPath('url', self::LINK);
        $this->postJson("/api/programs/{$ws->slug}/join")->assertOk();
        $this->assertSame('upcoming', $items[$upcoming->code]['state']);
        $this->postJson("/api/programs/{$course->slug}/sessions/{$upcoming->code}/join")->assertStatus(409)->assertJsonPath('code', 'NOT_YET_OPEN');

        $attempt = ProgramJoinAttempt::query()->where('occurrence_id', $occ->id)->where('user_id', $user->id)->sole();
        $this->assertSame(2, (int) $attempt->attempts_count);
        $this->assertDatabaseHas('program_attendances', ['occurrence_id' => $occ->id, 'user_id' => $user->id, 'status' => 'present', 'source' => ProgramAttendance::SOURCE_EMC]);
        $this->assertSame(1, ProgramAttendance::query()->count());

        // a participant with no card for a meeting is refused by join too
        $stranger = $this->user();
        Sanctum::actingAs($stranger);
        $this->assertSame([], $this->getJson(self::CARDS)->json('items'));
        $this->postJson("/api/programs/{$ws->slug}/join")->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');
    }

    // ── §2 suggestions ───────────────────────────────────────────────────────

    public function test_suggestions_put_a_live_instant_workshop_first_then_the_nearest_and_never_more_than_two(): void
    {
        $user = $this->user();
        $near   = $this->workshop(['title' => 'قريبة']);
        $nearOcc = $this->occurrence($near, '2026-09-11 10:00:00', '2026-09-11 11:00:00');
        $far    = $this->workshop(['title' => 'بعيدة']);
        $this->occurrence($far, '2026-09-20 10:00:00', '2026-09-20 11:00:00');
        $livePaid = $this->paidWorkshop(['title' => 'جارية مدفوعة']);
        $livePaidOcc = $this->occurrence($livePaid, '2026-09-10 11:30:00', '2026-09-10 13:00:00');
        $live   = $this->workshop(['title' => 'جارية مجانية', 'short_description' => '<p>'.str_repeat('فائدة ', 60).'</p>']);
        $liveOcc = $this->occurrence($live, '2026-09-10 12:05:00', '2026-09-10 13:00:00');

        Sanctum::actingAs($user);
        $items = $this->getJson(self::SUGG)->assertOk()->json('items');

        $this->assertCount(2, $items);
        $this->assertSame([$liveOcc->id, $livePaidOcc->id], array_column(array_column($items, 'occurrence'), 'id'));
        $this->assertSame('register_and_join', $items[0]['cta']);
        $this->assertTrue($items[0]['join_open']);
        $this->assertFalse($items[0]['live_now']);
        $this->assertSame(['mode' => 'instant', 'price' => null, 'currency' => null, 'status' => 'none'], $items[0]['registration']);
        $this->assertLessThanOrEqual(160, mb_strlen($items[0]['course']['benefit']));
        $this->assertStringNotContainsString('<p>', $items[0]['course']['benefit']);
        $this->assertSame('pay', $items[1]['cta']);
        $this->assertTrue($items[1]['live_now']);
        $this->assertSame(['mode' => 'payment', 'price' => 50.0, 'currency' => 'EUR', 'status' => 'none'], $items[1]['registration']);
        $this->assertStringNotContainsString('meet.example.test', $this->getJson(self::SUGG)->getContent());

        // once registered in the live one, the next ones move up; an upcoming instant workshop is details_and_register
        $this->enroll($user, $live);
        $this->enroll($user, $livePaid);
        $items = $this->getJson(self::SUGG)->json('items');
        $this->assertSame([$nearOcc->id, $far->id], [$items[0]['occurrence']['id'], $items[1]['course']['id']]);
        $this->assertSame('details_and_register', $items[0]['cta']);
    }

    public function test_suggestions_exclude_enrolled_instructor_ended_unpublished_closed_full_and_list_pending_as_pending(): void
    {
        $user = $this->user();
        $enrolled = $this->workshop();
        $this->occurrence($enrolled, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        $this->enroll($user, $enrolled);

        $taught = $this->workshop();
        $this->occurrence($taught, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        $teacher = $this->instructorOf($taught);

        $ended = $this->workshop();
        $this->occurrence($ended, '2026-09-09 10:00:00', '2026-09-09 11:00:00');
        $draft = $this->workshop(['status' => 'draft']);
        $this->occurrence($draft, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        $closed = $this->workshop(['registration_open' => false]);
        $this->occurrence($closed, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        $full = $this->workshop(['capacity' => 1]);
        $this->occurrence($full, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        $this->enroll($this->user(), $full);
        $cancelled = $this->workshop();
        $this->occurrence($cancelled, '2026-09-12 10:00:00', '2026-09-12 11:00:00', ['status' => 'cancelled']);
        $course = $this->course();   // not a workshop
        $this->occurrence($course, '2026-09-12 10:00:00', '2026-09-12 11:00:00');

        $pending = $this->paidWorkshop();
        $this->occurrence($pending, '2026-09-13 10:00:00', '2026-09-13 11:00:00');
        $this->enroll($user, $pending, 'pending_payment');

        Sanctum::actingAs($user);
        $items = $this->getJson(self::SUGG)->assertOk()->json('items');
        $this->assertSame([$taught->id, $pending->id], array_column(array_column($items, 'course'), 'id'));
        $this->assertSame('pending', $items[1]['cta']);
        $this->assertSame('pending', $items[1]['registration']['status']);

        // the instructor is never offered the workshop he teaches
        Sanctum::actingAs($teacher);
        $ids = array_column(array_column($this->getJson(self::SUGG)->json('items'), 'course'), 'id');
        $this->assertNotContains($taught->id, $ids);
    }

    public function test_a_tie_on_start_time_prefers_a_workshop_in_a_track_the_user_already_learns_in(): void
    {
        $track = Track::factory()->create();
        $user = $this->user();
        $learning = $this->course(['track_id' => $track->id]);
        $this->enroll($user, $learning);

        $other = $this->workshop();
        $this->occurrence($other, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        $mine = $this->workshop(['track_id' => $track->id]);
        $this->occurrence($mine, '2026-09-12 10:00:00', '2026-09-12 11:00:00');

        Sanctum::actingAs($user);
        $this->assertSame([$mine->id, $other->id], array_column(array_column($this->getJson(self::SUGG)->json('items'), 'course'), 'id'));
    }

    // ── §3 registration source ───────────────────────────────────────────────

    public function test_the_source_is_set_once_on_creation_allowlisted_and_kept_when_pending_becomes_active(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws, '2026-09-12 10:00:00', '2026-09-12 11:00:00');

        $a = $this->user();
        Sanctum::actingAs($a);
        // round 8: dashboard_suggestion needs a server-recorded click on the suggestion card first (ProgramSuggestionAttributionTest)
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/engage", ['cta' => 'details_and_register'])->assertNoContent();
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
        $this->assertSame('dashboard_suggestion', Registration::query()->where('user_id', $a->id)->value('acquisition_source'));

        $b = $this->user();
        Sanctum::actingAs($b);
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'hacker<script>'])->assertCreated();
        $this->assertNull(Registration::query()->where('user_id', $b->id)->value('acquisition_source'));

        $c = $this->user();
        Sanctum::actingAs($c);
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'whatsapp'])->assertCreated();   // the share page maps ?src=wa to this
        $this->assertSame('whatsapp', Registration::query()->where('user_id', $c->id)->value('acquisition_source'));

        // pending → active keeps it; a later write never overwrites it
        $paid = $this->paidWorkshop();
        $pending = $this->enroll($this->user(), $paid, 'pending_payment', 'dashboard_suggestion');
        $pending->status = 'payment_confirmed';
        $pending->acquisition_source = 'share_link';
        $pending->save();
        $this->assertSame('dashboard_suggestion', $pending->fresh()->acquisition_source);
        $this->assertSame('payment_confirmed', $pending->fresh()->status);
    }

    public function test_checkout_records_the_source_on_a_new_row_and_never_overwrites_a_reused_one(): void
    {
        config(['services.stripe.secret' => 'sk_test_dummy']);
        \App\Models\Coupon::create(['code' => 'FULL', 'name' => 'Full', 'discount_type' => 'fixed', 'discount_value' => 100, 'status' => 'active', 'eligibility_type' => 'all_paid_courses']);
        $paid = Course::factory()->paid(100.00)->create(['status' => 'published', 'finance_approval_status' => 'approved']);

        $fresh = $this->user();
        // round 8: a recorded suggestion click of this account (this paid course has no meeting, so it is written directly)
        ProgramSuggestionView::query()->create(['course_id' => $paid->id, 'user_id' => $fresh->id, 'first_seen_at' => now(), 'last_seen_at' => now(),
            'times' => 0, 'engaged_at' => now(), 'engaged_cta' => 'pay', 'engagements' => 1]);
        Sanctum::actingAs($fresh);
        $this->postJson("/api/courses/{$paid->id}/checkout", ['coupon_code' => 'full', 'source' => 'dashboard_suggestion'])->assertOk();
        $this->assertSame('dashboard_suggestion', Registration::query()->where('user_id', $fresh->id)->value('acquisition_source'));

        $retry = $this->user();
        $this->enroll($retry, $paid, 'pending_payment', 'whatsapp');
        Sanctum::actingAs($retry);
        $this->postJson("/api/courses/{$paid->id}/checkout", ['coupon_code' => 'full', 'source' => 'dashboard_suggestion'])->assertOk();
        $row = Registration::query()->where('user_id', $retry->id)->sole();
        $this->assertSame('registered', $row->status);
        $this->assertSame('whatsapp', $row->acquisition_source);
    }

    // ── §4 views ─────────────────────────────────────────────────────────────

    public function test_a_view_is_upserted_once_per_user_and_workshop_and_is_a_silent_no_op_otherwise(): void
    {
        $user = $this->user();
        $ws = $this->workshop();
        $this->occurrence($ws, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        $enrolled = $this->workshop();
        $this->occurrence($enrolled, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        $this->enroll($user, $enrolled);

        Sanctum::actingAs($user);
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/seen")->assertNoContent();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-10 12:10:00', 'UTC'));
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/seen")->assertNoContent();

        $view = ProgramSuggestionView::query()->sole();
        $this->assertSame([$ws->id, $user->id, 2], [(int) $view->course_id, (int) $view->user_id, $view->times]);
        $this->assertSame('2026-09-10 12:00:00', $view->first_seen_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-10 12:10:00', $view->last_seen_at->utc()->format('Y-m-d H:i:s'));

        // not suggestable (enrolled), unknown id, not a number: 204, nothing written
        $this->postJson("/api/student/workshop-suggestions/{$enrolled->id}/seen")->assertNoContent();
        $this->postJson('/api/student/workshop-suggestions/999999/seen')->assertNoContent();
        $this->postJson('/api/student/workshop-suggestions/abc/seen')->assertNoContent();
        $this->assertSame(1, ProgramSuggestionView::query()->count());

        // viewing never registers and never counts attendance
        $this->assertSame(0, Registration::query()->where('course_id', $ws->id)->count());
        $this->assertSame(0, ProgramAttendance::query()->count());
    }

    // ── §5 metrics ───────────────────────────────────────────────────────────

    public function test_impact_metrics_count_unique_people_separate_sources_and_total_over_every_page(): void
    {
        $manager = $this->user(['role' => 'programs_manager']);

        // workshop A: 3 viewers, 2 active via suggestion (1 joined), 1 pending via suggestion, 1 whatsapp, 1 unknown
        $a = $this->workshop(['title' => 'A']);
        $occA = $this->occurrence($a, '2026-09-10 11:30:00', '2026-09-10 13:00:00');
        [$v1, $v2, $v3] = [$this->user(), $this->user(), $this->user()];
        foreach ([$v1, $v2, $v3] as $v) {
            // round 8: v1 and v2 also clicked the card (a dashboard_suggestion registration counts only with a recorded click)
            ProgramSuggestionView::query()->create(['course_id' => $a->id, 'user_id' => $v->id, 'first_seen_at' => now(), 'last_seen_at' => now(), 'times' => 3]
                + ($v === $v3 ? [] : ['engaged_at' => now(), 'engaged_cta' => 'register_and_join', 'engagements' => 1]));
        }
        $this->enroll($v1, $a, 'registered', 'dashboard_suggestion');
        $this->enroll($v2, $a, 'payment_confirmed', 'dashboard_suggestion');
        $paidA = $this->paidWorkshop(['title' => 'A-paid']);
        $this->occurrence($paidA, '2026-09-11 11:30:00', '2026-09-11 13:00:00');
        $this->enroll($v3, $paidA, 'pending_payment', 'dashboard_suggestion');
        ProgramSuggestionView::query()->create(['course_id' => $paidA->id, 'user_id' => $v3->id, 'first_seen_at' => now(), 'last_seen_at' => now(),
            'times' => 0, 'engaged_at' => now(), 'engaged_cta' => 'pay', 'engagements' => 1]);   // a click without a recorded view
        $this->enroll($this->user(), $a, 'registered', 'whatsapp');
        $this->enroll($this->user(), $a, 'registered');
        $this->enroll($this->user(), $a, 'cancelled', 'dashboard_suggestion');   // never counted

        Sanctum::actingAs($v1);
        $this->postJson("/api/programs/{$a->slug}/join")->assertOk();
        $this->postJson("/api/programs/{$a->slug}/join")->assertOk();

        // workshop B: one view only; a workshop with neither is not listed
        $b = $this->workshop(['title' => 'B']);
        $this->occurrence($b, '2026-09-01 10:00:00', '2026-09-01 11:00:00');
        ProgramSuggestionView::query()->create(['course_id' => $b->id, 'user_id' => $v1->id, 'first_seen_at' => now(), 'last_seen_at' => now(), 'times' => 1]);
        $silent = $this->workshop();
        $this->occurrence($silent);

        Sanctum::actingAs($manager);
        $res = $this->getJson(self::IMPACT.'?per_page=1')->assertOk();
        $res->assertJsonPath('pagination.total', 3)->assertJsonPath('pagination.last_page', 3)->assertJsonCount(1, 'workshops');
        $this->assertSame([
            'workshops' => 3, 'viewers' => 4, 'engaged' => 3, 'registered_via_suggestion' => 2, 'pending_via_suggestion' => 1, 'joined_after' => 1,
            'by_source' => ['dashboard_suggestion' => 2, 'whatsapp' => 1, 'share_link' => 0, 'other' => 0, 'unknown' => 1],
        ], $res->json('totals'));

        $rows = collect($this->getJson(self::IMPACT)->json('workshops'))->keyBy('course.id');
        $this->assertSame([$paidA->id, $a->id, $b->id], $rows->keys()->all());   // newest meeting first
        $this->assertSame([
            'course' => ['id' => $a->id, 'title' => 'A', 'slug' => $a->slug], 'starts_at' => '2026-09-10T11:30:00Z',
            'viewers' => 3, 'engaged' => 2, 'registered_via_suggestion' => 2, 'pending_via_suggestion' => 0, 'joined_after' => 1,
            'by_source' => ['dashboard_suggestion' => 2, 'whatsapp' => 1, 'share_link' => 0, 'other' => 0, 'unknown' => 1],
        ], $rows[$a->id]);
        $this->assertSame(1, $rows[$paidA->id]['pending_via_suggestion']);
        $this->assertStringNotContainsString('@', $this->getJson(self::IMPACT)->getContent());   // no e-mail, aggregates only

        // the period narrows the list (Amsterdam days)
        $this->getJson(self::IMPACT.'?from=2026-09-01&to=2026-09-01')->assertJsonPath('totals.workshops', 1)->assertJsonPath('workshops.0.course.id', $b->id);

        // same gate as the attendance overview
        Sanctum::actingAs($this->user());
        $this->getJson(self::IMPACT)->assertForbidden();
    }
    // ── round 7 review fixes ─────────────────────────────────────────────────

    public function test_a_guest_cannot_claim_the_dashboard_source(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws, '2026-09-12 10:00:00', '2026-09-12 11:00:00');

        $this->postJson("/api/courses/{$ws->id}/register", [
            'full_name' => 'Guest', 'email' => 'guest-r7@example.test', 'phone' => '0500000001', 'source' => 'dashboard_suggestion',
        ])->assertCreated();
        $this->assertNull(Registration::query()->where('email', 'guest-r7@example.test')->value('acquisition_source'));

        $this->postJson("/api/courses/{$ws->id}/register", [
            'full_name' => 'Guest 2', 'email' => 'guest2-r7@example.test', 'phone' => '0500000002', 'source' => 'whatsapp',
        ])->assertCreated();
        $this->assertSame('whatsapp', Registration::query()->where('email', 'guest2-r7@example.test')->value('acquisition_source'));
    }

    public function test_an_unverified_account_is_matched_by_account_only_never_by_a_guest_registration_of_its_email(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws);   // open now
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => null, 'course_id' => $ws->id, 'full_name' => 'Guest', 'email' => 'same-r7@example.test', 'phone' => '0500000003', 'status' => 'registered',
        ]));

        $unverified = $this->user(['email' => 'same-r7@example.test', 'email_verified_at' => null]);
        Sanctum::actingAs($unverified);
        $this->assertSame([], $this->getJson(self::CARDS)->json('items'));
        $this->assertSame([$ws->id], array_column(array_column($this->getJson(self::SUGG)->json('items'), 'course'), 'id'));

        $unverified->forceFill(['email_verified_at' => now()])->save();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($unverified->fresh());
        $this->assertSame([$ws->id], array_column(array_column($this->getJson(self::CARDS)->json('items'), 'course'), 'id'));
        $this->assertSame([], $this->getJson(self::SUGG)->json('items'));
    }

    public function test_a_cancelled_registration_is_reused_so_register_and_join_works_end_to_end_and_a_no_show_is_not_suggested(): void
    {
        $user = $this->user();
        $ws = $this->workshop();
        $occ = $this->occurrence($ws);   // open now
        $old = $this->enroll($user, $ws, 'cancelled');

        Sanctum::actingAs($user);
        $this->getJson(self::SUGG)->assertJsonPath('items.0.course.id', $ws->id)->assertJsonPath('items.0.cta', 'register_and_join');

        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/engage", ['cta' => 'register_and_join'])->assertNoContent();   // round 8
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
        $row = Registration::query()->where('user_id', $user->id)->where('course_id', $ws->id)->sole();
        $this->assertSame($old->id, $row->id);
        $this->assertSame(['registered', 'dashboard_suggestion'], [$row->status, $row->acquisition_source]);

        $this->assertSame([], $this->getJson(self::SUGG)->json('items'));
        $this->getJson(self::CARDS)->assertJsonPath('items.0.occurrence.code', $occ->code)->assertJsonPath('items.0.state', 'open');
        $this->postJson("/api/programs/{$ws->slug}/sessions/{$occ->code}/join")->assertOk()->assertJsonPath('url', self::LINK);

        // a no-show of a workshop is answered «already registered» by registration: never suggested
        $other = $this->user();
        $this->enroll($other, $ws, 'no_show');
        Sanctum::actingAs($other);
        $this->assertSame([], $this->getJson(self::SUGG)->json('items'));
    }

    public function test_register_and_join_needs_a_link_and_a_preview_never_gets_a_one_click_cta(): void
    {
        $user = $this->user(['timezone' => 'Europe/Amsterdam']);
        $noLink = $this->workshop(['meeting_link' => null]);
        $this->occurrence($noLink);   // open now, no link
        $paid = $this->paidWorkshop();
        $this->occurrence($paid, '2026-09-10 12:06:00', '2026-09-10 13:00:00');

        Sanctum::actingAs($user);
        $res = $this->getJson(self::SUGG)->assertJsonPath('timezone_hint', 'Europe/Amsterdam');
        $this->assertSame(['details_and_register', 'pay'], array_column($res->json('items'), 'cta'));

        // an administrator previewing the account (impersonation token): no register_and_join / pay, and no view recorded
        $live = $this->workshop();
        $this->occurrence($live, '2026-09-10 12:07:00', '2026-09-10 13:00:00');
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('preview', ['via-impersonation'])->plainTextToken;
        $ctas = $this->withHeader('Authorization', 'Bearer '.$token)->getJson(self::SUGG)->json('items.*.cta');
        $this->assertSame(['details_and_register', 'details_and_register'], $ctas);
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson("/api/student/workshop-suggestions/{$live->id}/seen")->assertNoContent();
        $this->assertSame(0, ProgramSuggestionView::query()->count());
    }

    public function test_erasure_deletes_the_suggestion_views_and_the_export_lists_them(): void
    {
        $user = $this->user();
        $other = $this->user();
        $ws = $this->workshop();
        $this->occurrence($ws, '2026-09-12 10:00:00', '2026-09-12 11:00:00');
        foreach ([$user, $other] as $u) {
            ProgramSuggestionView::query()->create(['course_id' => $ws->id, 'user_id' => $u->id, 'first_seen_at' => now(), 'last_seen_at' => now(), 'times' => 2]);
        }

        $export = app(\App\Services\PersonalDataExportService::class)->build($user);
        $this->assertCount(1, $export['program_suggestion_views']);
        $this->assertSame($ws->id, (int) $export['program_suggestion_views'][0]['course_id']);
        // round 8: the suggestion clicks recorded on the same row are part of the export too
        $this->assertSame(['engaged_at', 'engaged_cta', 'engagements'], array_values(array_intersect(array_keys($export['program_suggestion_views'][0]), ['engaged_at', 'engaged_cta', 'engagements'])));

        $this->assertNull(app(\App\Services\AccountErasureService::class)->erase($user));
        $this->assertSame(0, ProgramSuggestionView::query()->where('user_id', $user->id)->count());
        $this->assertSame(1, ProgramSuggestionView::query()->where('user_id', $other->id)->count());
    }
    // ── round 7 review fixes, pass 2 ─────────────────────────────────────────

    public function test_the_candidate_cap_counts_workshops_only_and_a_cancelled_replaced_first_meeting_does_not_hide_the_workshop(): void
    {
        // 55 running multi-session courses that all start before the workshop: the cap must not be spent on them
        for ($i = 0; $i < 55; $i++) {
            $this->occurrence($this->course(), '2026-09-11 10:00:00', '2026-09-11 11:00:00');
        }
        $ws = $this->workshop();
        $wsOcc = $this->occurrence($ws, '2026-09-15 10:00:00', '2026-09-15 11:00:00');

        // a workshop whose first meeting was cancelled (still in the future) and replaced by a later one
        $replaced = $this->workshop();
        $this->occurrence($replaced, '2026-09-10 18:00:00', '2026-09-10 19:00:00', ['status' => 'cancelled']);
        $replacement = $this->occurrence($replaced, '2026-09-16 10:00:00', '2026-09-16 11:00:00');

        Sanctum::actingAs($this->user());
        $items = $this->getJson(self::SUGG)->assertOk()->json('items');
        $this->assertSame([$wsOcc->id, $replacement->id], array_column(array_column($items, 'occurrence'), 'id'));
        $this->assertSame($replacement->code, $items[1]['occurrence']['code']);
    }

    public function test_a_soft_deleted_registration_of_any_status_is_restored_on_re_registration_and_progress_is_kept(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws, '2026-09-12 10:00:00', '2026-09-12 11:00:00');

        // soft-deleted ACTIVE row without a source: restored, takes the new status and the source
        $a = $this->user();
        $trashed = $this->enroll($a, $ws, 'registered');
        $trashed->delete();
        Sanctum::actingAs($a);
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/engage", ['cta' => 'details_and_register'])->assertNoContent();   // round 8
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
        $row = Registration::query()->where('user_id', $a->id)->where('course_id', $ws->id)->sole();
        $this->assertSame([$trashed->id, 'registered', 'dashboard_suggestion', null], [$row->id, $row->status, $row->acquisition_source, $row->deleted_at]);

        // soft-deleted pending row that already has a source: the source is kept
        $b = $this->user();
        $old = $this->enroll($b, $ws, 'pending_payment', 'whatsapp');
        $old->delete();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($b);
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
        $row = Registration::query()->where('user_id', $b->id)->where('course_id', $ws->id)->sole();
        $this->assertSame([$old->id, 'registered', 'whatsapp'], [$row->id, $row->status, $row->acquisition_source]);

        // re-registering on a reused (cancelled) row never zeroes the progress already made
        $c = $this->user();
        $this->enroll($c, $ws, 'cancelled');
        \App\Models\StudentProgress::query()->create([
            'user_id' => $c->id, 'course_id' => $ws->id, 'progress_percentage' => 40, 'status' => 'in_progress', 'total_sessions' => 1,
            'completed_sessions' => 1, 'attendance_percentage' => 50, 'assignment_completion_percentage' => 30,
        ]);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($c);
        $this->postJson("/api/courses/{$ws->id}/register")->assertCreated();
        $progress = \App\Models\StudentProgress::query()->where('user_id', $c->id)->where('course_id', $ws->id)->sole();
        $this->assertSame([40, 1, 50, 30], [(int) $progress->progress_percentage, (int) $progress->completed_sessions, (int) $progress->attendance_percentage, (int) $progress->assignment_completion_percentage]);

        // a first registration still creates its progress row
        $d = $this->user();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($d);
        $this->postJson("/api/courses/{$ws->id}/register")->assertCreated();
        $this->assertSame(1, \App\Models\StudentProgress::query()->where('user_id', $d->id)->where('course_id', $ws->id)->count());
    }
}
