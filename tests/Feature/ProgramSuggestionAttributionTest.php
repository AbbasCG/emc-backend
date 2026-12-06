<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProgramOccurrence;
use App\Models\ProgramSuggestionView;
use App\Models\Registration;
use App\Models\User;
use App\Services\ProgramOccurrenceService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

/**
 * Round 8: the «اقتراح اللوحة» source is server-attested. A registration is dashboard_suggestion only after a server-recorded click
 * (POST /api/student/workshop-suggestions/{course}/engage) of the same account on that workshop's card within the attribution window;
 * the metrics count only attested rows.
 */
class ProgramSuggestionAttributionTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/room/secret-r8';

    private const IMPACT = '/api/admin/programs-suggestions/overview';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        Mail::fake();
        $this->at('2026-09-10 12:00:00');
    }

    protected function tearDown(): void
    {
        $this->restoreStripe();
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function at(string $utc): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse($utc, 'UTC'));
    }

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

    private function occurrence(Course $course, string $starts = '2026-09-12 10:00:00', string $ends = '2026-09-12 11:00:00'): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(),
            'sequence' => (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1,
            'starts_at' => $starts, 'ends_at' => $ends, 'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
        ]);
    }

    private function user(array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    private function as(User $user): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
    }

    private function engage(Course $course, string $cta = 'details_and_register'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/student/workshop-suggestions/{$course->id}/engage", ['cta' => $cta]);
    }

    private function sourceOf(User $user, Course $course): ?string
    {
        return Registration::query()->where('user_id', $user->id)->where('course_id', $course->id)->sole()->acquisition_source;
    }

    /** The suggestion metrics of one workshop (null when it is not listed). */
    private function metrics(Course $course): ?array
    {
        $this->as($this->user(['role' => 'programs_manager']));

        return collect($this->getJson(self::IMPACT)->assertOk()->json('workshops'))->firstWhere('course.id', $course->id);
    }

    // ── attribution ──────────────────────────────────────────────────────────

    public function test_a_claim_without_a_recorded_click_is_dropped_and_moves_no_suggestion_metric(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws);
        $viewer = $this->user();
        $this->as($viewer);
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/seen")->assertNoContent();   // listed through a view
        $before = $this->metrics($ws);

        $claimer = $this->user();
        $this->as($claimer);
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
        $this->assertNull($this->sourceOf($claimer, $ws), 'the client claim alone is never trusted');

        $after = $this->metrics($ws);
        foreach (['registered_via_suggestion', 'pending_via_suggestion', 'joined_after', 'engaged'] as $key) {
            $this->assertSame($before[$key], $after[$key], $key);
        }
        $this->assertSame(0, $after['by_source']['dashboard_suggestion']);
        $this->assertSame($before['by_source']['unknown'] + 1, $after['by_source']['unknown']);
    }

    public function test_a_recorded_click_attributes_the_registration_with_or_without_the_client_claim(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws);

        $claim = $this->user();
        $this->as($claim);
        $this->engage($ws)->assertNoContent();
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
        $this->assertSame('dashboard_suggestion', $this->sourceOf($claim, $ws));

        // the tab that carried the claim was lost (new tab, sessionStorage gone): the server still knows the click
        $lost = $this->user();
        $this->as($lost);
        $this->engage($ws, 'details_and_register')->assertNoContent();
        $this->postJson("/api/courses/{$ws->id}/register")->assertCreated();
        $this->assertSame('dashboard_suggestion', $this->sourceOf($lost, $ws));

        $row = $this->metrics($ws);
        $this->assertSame([2, 2, 2], [$row['engaged'], $row['registered_via_suggestion'], $row['by_source']['dashboard_suggestion']]);
        $this->assertSame(0, $row['viewers'], 'a click alone is not a recorded view');
    }

    public function test_a_click_older_than_the_window_attributes_nothing_and_the_window_is_configurable(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws, '2026-09-30 10:00:00', '2026-09-30 11:00:00');
        $old = $this->user();
        $this->as($old);
        $this->engage($ws)->assertNoContent();

        $this->at('2026-09-17 12:00:01');   // 7 days and 1 second later
        $this->as($old);
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
        $this->assertNull($this->sourceOf($old, $ws));

        // exactly inside a wider window (config program_journey.suggestion_attribution_days)
        config(['program_journey.suggestion_attribution_days' => 14]);
        $other = $this->user();
        $this->at('2026-09-10 12:00:00');
        $this->as($other);
        $this->engage($ws)->assertNoContent();
        $this->at('2026-09-20 12:00:00');
        $this->as($other);
        $this->postJson("/api/courses/{$ws->id}/register")->assertCreated();
        $this->assertSame('dashboard_suggestion', $this->sourceOf($other, $ws));

        // 0 switches attribution off
        config(['program_journey.suggestion_attribution_days' => 0]);
        $off = $this->user();
        $this->as($off);
        $this->engage($ws)->assertNoContent();
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
        $this->assertNull($this->sourceOf($off, $ws));
    }

    public function test_only_the_whatsapp_tag_beats_a_click_and_untagged_claims_are_kept_without_one_and_a_guest_never_gets_the_dashboard(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws);

        // the explicit WhatsApp tag always wins, even after a recorded click
        $wa = $this->user();
        $this->as($wa);
        $this->engage($ws)->assertNoContent();
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'whatsapp'])->assertCreated();
        $this->assertSame('whatsapp', $this->sourceOf($wa, $ws));

        // a recorded click beats the weak untagged claims (a signed-in plain visit of the share page claims share_link)
        foreach (['share_link', 'other'] as $source) {
            $u = $this->user();
            $this->as($u);
            $this->engage($ws)->assertNoContent();
            $this->postJson("/api/courses/{$ws->id}/register", ['source' => $source])->assertCreated();
            $this->assertSame('dashboard_suggestion', $this->sourceOf($u, $ws), $source.' + click');
        }

        // without a click they are kept as claimed
        foreach (['share_link', 'other', 'whatsapp'] as $source) {
            $u = $this->user();
            $this->as($u);
            $this->postJson("/api/courses/{$ws->id}/register", ['source' => $source])->assertCreated();
            $this->assertSame($source, $this->sourceOf($u, $ws), $source.' without a click');
        }

        // garbage is treated as no claim: with a click it is still attributed to the click
        $g = $this->user();
        $this->as($g);
        $this->engage($ws)->assertNoContent();
        $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'hacker<script>'])->assertCreated();
        $this->assertSame('dashboard_suggestion', $this->sourceOf($g, $ws));

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/courses/{$ws->id}/register", [
            'full_name' => 'Guest', 'email' => 'guest-r8@example.test', 'phone' => '0500000001', 'source' => 'dashboard_suggestion',
        ])->assertCreated();
        $this->assertNull(Registration::query()->where('email', 'guest-r8@example.test')->value('acquisition_source'));
    }

    public function test_a_click_stamped_slightly_in_the_future_still_counts(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws);
        $u = $this->user();
        ProgramSuggestionView::query()->create(['course_id' => $ws->id, 'user_id' => $u->id, 'first_seen_at' => now(), 'last_seen_at' => now(),
            'times' => 0, 'engaged_at' => now()->addSeconds(30), 'engaged_cta' => 'details_and_register', 'engagements' => 1]);   // another server's clock
        $this->as($u);
        $this->postJson("/api/courses/{$ws->id}/register")->assertCreated();
        $this->assertSame('dashboard_suggestion', $this->sourceOf($u, $ws));
    }

    public function test_code_deployed_before_the_migration_registers_without_attribution_instead_of_failing(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws);
        \Illuminate\Support\Facades\Schema::table('program_suggestion_views', function ($table) {
            $table->dropColumn(['engaged_at', 'engaged_cta', 'engagements']);
        });
        \App\Support\RegistrationSource::flushSchemaCache();

        try {
            $u = $this->user();
            $this->as($u);
            $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'dashboard_suggestion'])->assertCreated();
            $this->assertNull($this->sourceOf($u, $ws));

            $s = $this->user();
            $this->as($s);
            $this->postJson("/api/courses/{$ws->id}/register", ['source' => 'share_link'])->assertCreated();
            $this->assertSame('share_link', $this->sourceOf($s, $ws));
        } finally {
            \App\Support\RegistrationSource::flushSchemaCache();
        }
    }

    // ── the engage endpoint ──────────────────────────────────────────────────

    public function test_engage_upserts_one_row_and_keeps_the_view_count(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws);
        $u = $this->user();
        $this->as($u);

        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/seen")->assertNoContent();
        $this->engage($ws, 'details_and_register')->assertNoContent();
        $this->at('2026-09-10 12:05:00');
        $this->as($u);
        $this->engage($ws, 'register_and_join')->assertNoContent();

        $row = ProgramSuggestionView::query()->sole();
        $this->assertSame([1, 2, 'register_and_join'], [$row->times, $row->engagements, $row->engaged_cta]);
        $this->assertSame('2026-09-10 12:05:00', $row->engaged_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-10 12:00:00', $row->first_seen_at->utc()->format('Y-m-d H:i:s'));

        // a click without a view: the row is created with times = 0
        $other = $this->workshop();
        $this->occurrence($other);
        $this->engage($other, 'details_and_register')->assertNoContent();
        $created = ProgramSuggestionView::query()->where('course_id', $other->id)->sole();
        $this->assertSame([0, 1], [$created->times, $created->engagements]);

        // clicking never registers anybody
        $this->assertSame(0, Registration::query()->count());
    }

    public function test_engage_on_a_course_that_is_not_suggestable_is_a_silent_no_op_and_the_cta_is_allowlisted(): void
    {
        $u = $this->user();
        $enrolled = $this->workshop();
        $this->occurrence($enrolled);
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $u->id, 'course_id' => $enrolled->id, 'full_name' => $u->name, 'email' => $u->email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
        ProgramSuggestionView::query()->create(['course_id' => $enrolled->id, 'user_id' => $u->id, 'first_seen_at' => now()->subDay(), 'last_seen_at' => now()->subDay(), 'times' => 1]);
        $notWorkshop = Course::withoutEvents(fn () => Course::factory()->create(['status' => 'published', 'program_type' => 'course']));
        $draft = $this->workshop(['status' => 'draft']);
        $this->occurrence($draft);

        $this->as($u);
        $this->engage($enrolled)->assertNoContent();
        $this->engage($notWorkshop)->assertNoContent();
        $this->engage($draft)->assertNoContent();
        $this->postJson('/api/student/workshop-suggestions/999999/engage', ['cta' => 'pay'])->assertNoContent();
        $this->postJson('/api/student/workshop-suggestions/abc/engage', ['cta' => 'pay'])->assertNoContent();

        $row = ProgramSuggestionView::query()->sole();
        $this->assertSame([1, 0, null], [$row->times, $row->engagements, $row->engaged_at]);

        $ws = $this->workshop();
        $this->occurrence($ws);
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/engage", ['cta' => 'request'])->assertStatus(422)->assertJsonValidationErrors('cta');
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/engage", ['cta' => 'hack'])->assertStatus(422);
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/engage", [])->assertStatus(422);
        $this->assertSame(1, ProgramSuggestionView::query()->count());

        // a pending registration (awaiting payment) is still suggestable: its «أكمل الدفع» click is recorded
        $paid = $this->paidWorkshop();
        $this->occurrence($paid);
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $u->id, 'course_id' => $paid->id, 'full_name' => $u->name, 'email' => $u->email, 'phone' => '0500000000', 'status' => 'pending_payment',
        ]));
        $this->engage($paid, 'pending')->assertNoContent();
        $this->assertSame('pending', ProgramSuggestionView::query()->where('course_id', $paid->id)->value('engaged_cta'));

        // the guest has no account: 401
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/student/workshop-suggestions/{$ws->id}/engage", ['cta' => 'pay'])->assertUnauthorized();
    }

    public function test_an_administrator_previewing_the_account_cannot_record_a_click(): void
    {
        $u = $this->user();
        $ws = $this->workshop();
        $this->occurrence($ws);
        $this->app['auth']->forgetGuards();
        $token = $u->createToken('preview', ['via-impersonation'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/student/workshop-suggestions/{$ws->id}/engage", ['cta' => 'details_and_register'])
            ->assertForbidden()->assertJsonPath('code', 'IMPERSONATION_READ_ONLY');
        $this->assertSame(0, ProgramSuggestionView::query()->count());
    }

    // ── metrics ──────────────────────────────────────────────────────────────

    public function test_a_legacy_self_claimed_row_counts_as_unknown_and_the_payload_explains_the_numbers(): void
    {
        $ws = $this->workshop();
        $this->occurrence($ws);
        $legacy = $this->user();
        $r = new Registration(['user_id' => $legacy->id, 'course_id' => $ws->id, 'full_name' => 'L', 'email' => $legacy->email, 'phone' => '1', 'status' => 'registered']);
        $r->acquisition_source = 'dashboard_suggestion';   // written before round 8, without a click
        Registration::withoutEvents(fn () => $r->save());

        $this->as($this->user(['role' => 'programs_manager']));
        $this->assertSame(0, $this->getJson(self::IMPACT)->json('totals.workshops'), 'an unattested row alone does not list the workshop');

        ProgramSuggestionView::query()->create(['course_id' => $ws->id, 'user_id' => $this->user()->id, 'first_seen_at' => now(), 'last_seen_at' => now(), 'times' => 1]);
        $res = $this->getJson(self::IMPACT)->assertOk();
        $this->assertSame(['registered_via_suggestion' => 0, 'dashboard_suggestion' => 0, 'unknown' => 1],
            ['registered_via_suggestion' => $res->json('workshops.0.registered_via_suggestion'),
                'dashboard_suggestion' => $res->json('workshops.0.by_source.dashboard_suggestion'), 'unknown' => $res->json('workshops.0.by_source.unknown')]);

        $res->assertJsonPath('attribution_days', 7)->assertJsonPath('totals.engaged', 0);
        $definitions = $res->json('definitions');
        foreach (['viewers', 'engaged', 'dashboard_suggestion', 'whatsapp', 'share_link', 'unknown', 'joined_after'] as $key) {
            $this->assertIsString($definitions[$key] ?? null, $key);
        }
        $this->assertStringContainsString('?src=wa', $definitions['whatsapp']);
        $this->assertStringContainsString('خلال 7 أيام', $definitions['dashboard_suggestion']);
    }

    // ── the paid path ────────────────────────────────────────────────────────

    public function test_pay_click_then_checkout_then_stripe_confirmation_keeps_the_source_and_moves_pending_to_registered(): void
    {
        $this->fakeStripe();
        $ws = $this->paidWorkshop();
        $occ = $this->occurrence($ws, '2026-09-10 12:05:00', '2026-09-10 13:00:00');   // its join window is open now
        $payer = $this->user();

        $this->as($payer);
        $this->getJson('/api/student/workshop-suggestions')->assertJsonPath('items.0.course.id', $ws->id)->assertJsonPath('items.0.cta', 'pay');
        $this->engage($ws, 'pay')->assertNoContent();
        $this->postJson("/api/courses/{$ws->id}/checkout", ['source' => 'dashboard_suggestion'])->assertOk();
        $registration = Registration::query()->where('user_id', $payer->id)->where('course_id', $ws->id)->sole();
        $this->assertSame(['pending_payment', 'dashboard_suggestion'], [$registration->status, $registration->acquisition_source]);

        $pending = $this->metrics($ws);
        $this->assertSame([0, 1, 1], [$pending['registered_via_suggestion'], $pending['pending_via_suggestion'], $pending['engaged']]);

        // «أكمل الدفع» from the card (still suggestable while pending) is recorded too, and changes nothing else
        $this->as($payer);
        $this->engage($ws, 'pending')->assertNoContent();

        // Stripe confirms the payment through the real webhook
        $order = Order::query()->where('user_id', $payer->id)->where('course_id', $ws->id)->where('status', 'pending')->latest('id')->firstOrFail();
        $payment = Payment::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
        $meta = ['order_id' => (string) $order->id, 'registration_id' => (string) $registration->id, 'user_id' => (string) $payer->id, 'course_id' => (string) $ws->id];
        $this->stripeWebhook('checkout.session.completed', $payment->provider_payment_id, $meta, $this->paidObject())->assertOk();

        $registration->refresh();
        $this->assertSame('dashboard_suggestion', $registration->acquisition_source, 'payment completion keeps the source');
        $this->assertNotSame('pending_payment', $registration->status);
        $this->assertContains($registration->status, \App\Enums\RegistrationStatus::activeEnrollment());

        $paid = $this->metrics($ws);
        $this->assertSame([1, 0, 1, 1], [$paid['registered_via_suggestion'], $paid['pending_via_suggestion'], $paid['by_source']['dashboard_suggestion'], $paid['engaged']]);

        // the workshop moved from the suggestions to the join card, open inside its window
        $this->as($payer);
        $this->assertSame([], $this->getJson('/api/student/workshop-suggestions')->json('items'));
        $this->getJson('/api/student/program-join-cards')->assertOk()
            ->assertJsonPath('items.0.course.id', $ws->id)->assertJsonPath('items.0.occurrence.code', $occ->code)->assertJsonPath('items.0.state', 'open');

        // and the click row was kept (not consumed)
        $this->assertSame(2, ProgramSuggestionView::query()->where('course_id', $ws->id)->where('user_id', $payer->id)->value('engagements'));
    }
}
