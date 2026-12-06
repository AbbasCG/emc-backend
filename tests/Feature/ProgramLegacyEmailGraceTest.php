<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Payment;
use App\Models\ProgramAttendance;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Services\ProgramOccurrenceService;
use App\Services\ProgramShareService;
use App\Support\ProgramAccess;
use App\Support\ProgramEmailCheck;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The program-journey grace for LEGACY accounts (created before e-mail verification launched on 2026-10-13, so they never received a
 * verification mail): share page, join, join card and the register-and-join suggestion treat them like verified accounts
 * (ProgramEmailCheck). Nothing is written (email_verified_at stays NULL), and matching a guest registration BY E-MAIL stays strict.
 */
class ProgramLegacyEmailGraceTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/room/secret-grace';

    private const CARDS = '/api/student/program-join-cards';

    private const SUGG = '/api/student/workshop-suggestions';

    private const LEGACY_CREATED = '2026-09-01 10:00:00';

    private const NEW_CREATED = '2026-11-01 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'));
        config(['program_journey.email_verification_required_since' => '2026-10-13']);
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

    /** The join window is open (opens 10 minutes before the start). */
    private function occurrence(Course $course): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(), 'sequence' => 1,
            'starts_at' => '2026-12-10 12:05:00', 'ends_at' => '2026-12-10 13:00:00', 'schedule_timezone' => 'Europe/Amsterdam',
            'status' => 'scheduled', 'revision' => 0,
        ]);
    }

    /** Read back from the database, as the authenticated user is (ProgramEmailCheck expects a fully loaded User). */
    private function unverified(string $createdAt, array $over = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'student', 'is_active' => true, 'email_verified_at' => null, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ], $over))->refresh();
    }

    private function enroll(?User $user, Course $course, ?string $email = null): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user?->id, 'course_id' => $course->id, 'full_name' => $user?->name ?? 'ضيف', 'email' => $email ?? $user?->email,
            'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    private function share(Course $course): TestResponse
    {
        return $this->getJson("/api/programs/{$course->slug}/share");
    }

    private function join(Course $course): TestResponse
    {
        return $this->postJson("/api/programs/{$course->slug}/join");
    }

    /** The account is refused exactly like a new unverified account. */
    private function assertStrict(User $user, Course $enrolledIn): void
    {
        Sanctum::actingAs($user);
        $this->share($enrolledIn)->assertOk()->assertJsonPath('action.type', 'verify_email');
        $this->join($enrolledIn)->assertForbidden()->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');
        $this->assertFalse(ProgramEmailCheck::passes($user->fresh() ?? $user));
    }

    // ── the grace ────────────────────────────────────────────────────────────

    public function test_a_legacy_unverified_account_registers_and_joins_without_its_email_being_marked_verified(): void
    {
        $legacy = $this->unverified(self::LEGACY_CREATED);
        $course = $this->workshop();
        $occ = $this->occurrence($course);

        Sanctum::actingAs($legacy);

        // not enrolled: the share page offers registration (not verify_email), the suggestion offers register-and-join
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'register')->assertJsonPath('viewer.registration_status', null);
        $this->getJson(self::SUGG)->assertOk()->assertJsonPath('items.0.occurrence.id', $occ->id)->assertJsonPath('items.0.cta', 'register_and_join');

        // enrolled with its own user_id: join is offered, join works and records «انضم»
        $this->enroll($legacy, $course);
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'join');
        $this->getJson(self::CARDS)->assertOk()->assertJsonPath('items.0.occurrence.code', $occ->code)->assertJsonPath('items.0.blocked', null);
        $this->join($course)->assertOk()->assertJsonPath('url', self::LINK);

        $this->assertSame(1, ProgramAttendance::query()->where('occurrence_id', $occ->id)->where('user_id', $legacy->id)
            ->where('status', 'present')->where('source', 'emc')->count());
        $this->assertNull($legacy->fresh()->email_verified_at, 'the grace never writes email_verified_at');
        $this->assertTrue(ProgramEmailCheck::legacyGrace($legacy->fresh()));
    }

    public function test_an_account_created_after_the_launch_is_still_asked_to_verify(): void
    {
        $fresh = $this->unverified(self::NEW_CREATED);
        $course = $this->workshop();
        $occ = $this->occurrence($course);
        $this->enroll($fresh, $course);

        $this->assertStrict($fresh, $course);
        $this->getJson(self::CARDS)->assertOk()->assertJsonPath('items.0.occurrence.code', $occ->code)->assertJsonPath('items.0.blocked', 'EMAIL_NOT_VERIFIED');
        $this->assertSame(0, ProgramAttendance::query()->where('occurrence_id', $occ->id)->count());

        // the suggestion for a workshop it is not in falls back to the details page (no one-click register-and-join)
        $other = $this->workshop();
        $otherOcc = $this->occurrence($other);
        $items = collect($this->getJson(self::SUGG)->assertOk()->json('items'))->keyBy('occurrence.id');
        $this->assertSame('details_and_register', $items[$otherOcc->id]['cta']);
    }

    public function test_an_empty_or_invalid_launch_day_disables_the_grace(): void
    {
        $legacy = $this->unverified(self::LEGACY_CREATED);
        $course = $this->workshop();
        $this->occurrence($course);
        $this->enroll($legacy, $course);

        foreach (['', '   ', 'garbage', '2026-02-31', '13-10-2026'] as $value) {
            config(['program_journey.email_verification_required_since' => $value]);
            $this->assertNull(ProgramEmailCheck::cutoff(), "«{$value}» must disable the grace");
            $this->assertStrict($legacy, $course);
        }
    }

    public function test_the_launch_day_starts_at_midnight_in_amsterdam(): void
    {
        $this->assertSame('2026-10-12T22:00:00Z', ProgramEmailCheck::cutoff()?->format('Y-m-d\TH:i:s\Z'));

        $this->assertTrue(ProgramEmailCheck::passes($this->unverified('2026-10-12 21:59:59')));
        $this->assertFalse(ProgramEmailCheck::passes($this->unverified('2026-10-12 22:00:00')));
        $this->assertFalse(ProgramEmailCheck::passes($this->unverified('2026-10-12 22:30:00')));

        // a verified account always passes, whenever it was created; a verified account never counts as «legacy grace»
        $verified = $this->unverified(self::NEW_CREATED, ['email_verified_at' => '2026-11-02 10:00:00']);
        $this->assertTrue(ProgramEmailCheck::passes($verified));
        $this->assertFalse(ProgramEmailCheck::legacyGrace($verified));
    }

    // ── what stays strict ────────────────────────────────────────────────────

    public function test_a_legacy_account_does_not_claim_a_guest_registration_by_email(): void
    {
        $legacy = $this->unverified(self::LEGACY_CREATED, ['email' => 'legacy.person@example.test']);
        $course = $this->workshop();
        $this->occurrence($course);
        $guest = $this->enroll(null, $course, 'legacy.person@example.test');   // a guest registration of the same address

        Sanctum::actingAs($legacy);
        // not «register» (that would be a 409 «already registered»): verifying the e-mail is what links the earlier registration
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'verify_email')
            ->assertJsonPath('action.reason_ar', ProgramShareService::VERIFY_TO_LINK_AR)->assertJsonPath('viewer.registration_status', null);
        $this->join($course)->assertForbidden()->assertJsonPath('code', 'NOT_ENROLLED');
        $this->assertSame([], $this->getJson(self::CARDS)->assertOk()->json('items'));
        $this->assertSame([$guest->id => null], ProgramAccess::effectiveUserIds([$guest]));
        $this->assertFalse(Registration::query()->forStudentVerified($legacy)->where('course_id', $course->id)->exists());

        // once the address is proven, the same guest registration is his (unchanged behaviour)
        $legacy->forceFill(['email_verified_at' => now()])->save();
        $this->assertSame([$guest->id => $legacy->id], ProgramAccess::effectiveUserIds([$guest]));
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'join');
    }

    public function test_an_inactive_erased_or_deleted_legacy_account_gets_no_grace(): void
    {
        $course = $this->workshop();
        $this->occurrence($course);

        $inactive = $this->unverified(self::LEGACY_CREATED, ['is_active' => false]);
        $this->enroll($inactive, $course);
        $this->assertFalse(ProgramEmailCheck::passes($inactive));

        // AccountErasureService: anonymized_at, an @deleted.invalid address (is_active false too, but each mark is enough on its own)
        $erased = $this->unverified(self::LEGACY_CREATED, ['anonymized_at' => '2026-12-01 10:00:00']);
        $this->enroll($erased, $course);
        $this->assertStrict($erased, $course);

        $deletedAddress = $this->unverified(self::LEGACY_CREATED, ['email' => 'deleted-77-abc@deleted.invalid']);
        $this->enroll($deletedAddress, $course);
        $this->assertStrict($deletedAddress, $course);

        $trashed = $this->unverified(self::LEGACY_CREATED);
        $trashed->delete();
        $this->assertTrue($trashed->trashed());
        $this->assertFalse(ProgramEmailCheck::passes($trashed));

        $this->assertSame(0, ProgramAttendance::query()->count());
    }

    // ── fix round: e-mail changes, own registrations only, the guest-registration dead end ──────────────────────────────────────────

    public function test_a_legacy_account_that_changes_its_email_loses_the_grace(): void
    {
        $legacy = $this->unverified(self::LEGACY_CREATED, ['email' => 'old.address@example.test']);
        $course = $this->workshop();
        $this->occurrence($course);
        $this->enroll($legacy, $course);

        Sanctum::actingAs($legacy);
        // a case / spacing edit is the same address: the grace stays
        $this->putJson('/api/profile', ['email' => 'Old.Address@example.test'])->assertOk();
        $this->assertNull($legacy->fresh()->email_changed_at);
        $this->assertTrue(ProgramEmailCheck::passes($legacy->fresh()));

        // a new address is unproven: strict from now on, and nothing marks it verified
        $this->putJson('/api/profile', ['email' => 'new.address@example.test'])->assertOk();
        $fresh = $legacy->fresh();
        $this->assertSame('2026-12-10 12:00:00', $fresh->email_changed_at?->format('Y-m-d H:i:s'));
        $this->assertNull($fresh->email_verified_at);
        $this->assertStrict($fresh, $course);
        $this->assertSame(0, ProgramAttendance::query()->count());

        // a change made before the launch day does not count against it
        $early = $this->unverified(self::LEGACY_CREATED);
        $early->forceFill(['email_changed_at' => '2026-10-01 09:00:00'])->saveQuietly();
        $this->assertTrue(ProgramEmailCheck::passes($early->fresh()));
    }

    public function test_a_legacy_account_verified_later_that_changes_its_email_gets_no_grace(): void
    {
        $legacy = $this->unverified(self::LEGACY_CREATED, ['email_verified_at' => '2026-11-05 10:00:00']);
        $course = $this->workshop();
        $this->occurrence($course);
        $this->enroll($legacy, $course);
        $this->assertTrue(ProgramEmailCheck::passes($legacy));

        // an admin changes the address (AdminUserController clears the verification)
        Sanctum::actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'email_verified_at' => now()]));
        $this->putJson("/api/admin/users/{$legacy->id}", ['email' => 'changed.by.admin@example.test'])->assertOk();

        $fresh = $legacy->fresh();
        $this->assertNull($fresh->email_verified_at);
        $this->assertNotNull($fresh->email_changed_at);
        $this->assertFalse(ProgramEmailCheck::legacyGrace($fresh));
        $this->assertStrict($fresh, $course);
    }

    public function test_an_unverified_account_pays_with_its_own_registration_never_a_newer_guest_one(): void
    {
        $legacy = $this->unverified(self::LEGACY_CREATED, ['email' => 'payer@example.test']);
        $course = $this->workshop(['type' => 'paid', 'is_paid' => true, 'price' => 40, 'currency' => 'EUR', 'finance_approval_status' => 'approved']);
        $this->occurrence($course);

        $own = Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $legacy->id, 'course_id' => $course->id, 'full_name' => $legacy->name, 'email' => $legacy->email,
            'phone' => '0500000000', 'status' => 'pending_payment',
        ]));
        Payment::create(['registration_id' => $own->id, 'status' => 'pending_payment', 'amount' => 40, 'currency' => 'EUR', 'checkout_url' => 'https://pay.example.test/own']);
        $guest = Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => null, 'course_id' => $course->id, 'full_name' => 'Someone else', 'email' => 'payer@example.test',
            'phone' => '0511111111', 'status' => 'pending_payment',
        ]));
        $guest->forceFill(['created_at' => '2026-12-10 11:00:00'])->saveQuietly();   // newer than the own row
        $own->forceFill(['created_at' => '2026-12-01 11:00:00'])->saveQuietly();
        Payment::create(['registration_id' => $guest->id, 'status' => 'pending_payment', 'amount' => 40, 'currency' => 'EUR', 'checkout_url' => 'https://pay.example.test/guest']);

        Sanctum::actingAs($legacy);
        $res = $this->share($course)->assertOk()->assertJsonPath('action.type', 'pay')->assertJsonPath('action.href', 'https://pay.example.test/own');
        $this->assertStringNotContainsString('pay.example.test/guest', $res->getContent());
    }

    public function test_an_unverified_account_with_an_earlier_guest_registration_is_asked_to_verify_on_the_dashboard_too(): void
    {
        $legacy = $this->unverified(self::LEGACY_CREATED, ['email' => 'walkin@example.test']);
        $course = $this->workshop();
        $occ = $this->occurrence($course);
        $this->enroll(null, $course, '  WALKIN@example.test ');   // the guest row, written with other case / spacing
        $other = $this->workshop();
        $otherOcc = $this->occurrence($other);

        Sanctum::actingAs($legacy);
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'verify_email')->assertJsonPath('action.reason_ar', ProgramShareService::VERIFY_TO_LINK_AR);

        $items = collect($this->getJson(self::SUGG)->assertOk()->json('items'))->keyBy('occurrence.id');
        $this->assertSame('verify_email', $items[$occ->id]['cta']);
        $this->assertSame(ProgramShareService::VERIFY_TO_LINK_AR, $items[$occ->id]['reason_ar']);
        $this->assertSame('register_and_join', $items[$otherOcc->id]['cta']);
        $this->assertNull($items[$otherOcc->id]['reason_ar']);

        // a cancelled guest row is no obstacle (registration accepts a new one)
        Registration::query()->whereNull('user_id')->update(['status' => 'cancelled']);
        $this->share($course)->assertOk()->assertJsonPath('action.type', 'register');
    }

    public function test_the_migration_backfills_email_changed_at_from_the_audit_trail(): void
    {
        $changed = $this->unverified(self::LEGACY_CREATED, ['email' => 'now@example.test']);
        $caseOnly = $this->unverified(self::LEGACY_CREATED, ['email' => 'same@example.test']);
        \Illuminate\Support\Facades\DB::table('users')->update(['email_changed_at' => null]);

        $row = fn (User $u, string $old, string $new, string $at) => \App\Models\AuditLog::query()->forceCreate([
            'action' => 'UPDATE', 'entity_type' => 'User', 'entity_id' => $u->id, 'old_values' => ['email' => $old], 'new_values' => ['email' => $new],
            'changed_fields' => ['email'], 'created_at' => $at, 'updated_at' => $at,
        ]);
        $row($changed, 'first@example.test', 'second@example.test', '2026-09-01 08:00:00');
        $row($changed, 'second@example.test', 'now@example.test', '2026-11-20 08:00:00');
        $row($caseOnly, 'SAME@example.test', 'same@example.test', '2026-11-20 08:00:00');

        (require database_path('migrations/2026_12_14_000001_add_email_changed_at_to_users.php'))->up();   // re-runnable

        $this->assertSame('2026-11-20 08:00:00', $changed->fresh()->email_changed_at?->format('Y-m-d H:i:s'));
        $this->assertNull($caseOnly->fresh()->email_changed_at);
        $this->assertFalse(ProgramEmailCheck::passes($changed->fresh()));
        $this->assertTrue(ProgramEmailCheck::passes($caseOnly->fresh()));
    }

    public function test_a_partially_loaded_user_gets_no_grace(): void
    {
        $legacy = $this->unverified(self::LEGACY_CREATED);
        $this->assertTrue(ProgramEmailCheck::passes($legacy));

        // a select without email_changed_at cannot prove the address is unchanged: fail closed
        $partial = User::query()->select(['id', 'email', 'email_verified_at', 'created_at', 'is_active', 'deleted_at', 'anonymized_at'])->find($legacy->id);
        $this->assertFalse(ProgramEmailCheck::passes($partial));
    }

    public function test_an_unverified_account_with_only_a_cancelled_guest_row_is_judged_as_a_walk_in_by_the_evaluation(): void
    {
        $course = Course::withoutEvents(fn () => Course::factory()->create([
            'status' => 'published', 'program_type' => 'course', 'capacity' => 20, 'registration_open' => true, 'meeting_link' => self::LINK,
        ]));
        $occ = ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(), 'sequence' => 1,
            'starts_at' => '2026-12-09 10:00:00', 'ends_at' => '2026-12-09 11:00:00', 'schedule_timezone' => 'Europe/Amsterdam',
            'status' => 'scheduled', 'revision' => 0,
        ]);
        $evaluation = app(\App\Services\ProgramEvaluationService::class);

        $legacy = $this->unverified(self::LEGACY_CREATED, ['email' => 'walkin.eval@example.test']);
        $verified = $this->unverified(self::LEGACY_CREATED, ['email' => 'verified.eval@example.test', 'email_verified_at' => '2026-11-01 10:00:00']);
        foreach ([$legacy, $verified] as $u) {
            $this->enroll(null, $course, $u->email)->forceFill(['status' => 'cancelled'])->saveQuietly();   // only a cancelled GUEST row
        }

        // no attendance: nobody qualifies
        $this->assertFalse($evaluation->stillQualifies($course, $legacy));

        foreach ([$legacy, $verified] as $u) {
            ProgramAttendance::query()->create(['occurrence_id' => $occ->id, 'user_id' => $u->id, 'status' => 'late', 'source' => 'sheet', 'confirmed_at' => now()]);
        }

        // the unverified account does not own the guest row (scopeForStudentVerified): a walk-in confirmed late, so it qualifies
        $this->assertTrue($evaluation->stillQualifies($course, $legacy));
        // a verified account owns it by e-mail: it holds only an ended registration, so it does not
        $this->assertFalse($evaluation->stillQualifies($course, $verified));

        // the walk-in qualifies ONLY through its attendance: an absent row is not enough
        ProgramAttendance::query()->where('user_id', $legacy->id)->update(['status' => 'absent']);
        $this->assertFalse($evaluation->stillQualifies($course, $legacy));
    }
}
