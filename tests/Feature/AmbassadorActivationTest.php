<?php

namespace Tests\Feature;

use App\Jobs\SendLoggedEmailJob;
use App\Mail\AmbassadorStatusChangedMail;
use App\Models\AmbassadorApplication;
use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Registration;
use App\Models\User;
use App\Services\AmbassadorActivationService;
use App\Services\AmbassadorProfileService;
use Database\Seeders\ImpersonatePermissionSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\GrantsTicketReviewPermissions;
use Tests\Concerns\MakesCvFiles;
use Tests\TestCase;

/**
 * «تفعيل حساب السفير»: approving an ambassador activates the linked account (role `ambassador`, profile on) in one transaction and
 * queues ONE message; an account that holds another role is replaced only after an explicit confirmation by someone who holds
 * `ambassadors.activate_account`; earlier-approved ambassadors are activated by hand; every step is idempotent and audited.
 * All addresses are fake (example.test); mail is queued into a fake queue and never sent.
 */
class AmbassadorActivationTest extends TestCase
{
    use GrantsTicketReviewPermissions;
    use MakesCvFiles;
    use RefreshDatabase;

    private const ACTIVATE = 'ambassadors.activate_account';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class, ImpersonatePermissionSeeder::class]);
        Queue::fake([SendLoggedEmailJob::class]);
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function user(string $role = 'student', array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    private function application(array $over = []): AmbassadorApplication
    {
        return AmbassadorApplication::create(array_merge([
            'uuid' => (string) Str::uuid(), 'status' => 'new', 'is_draft' => false, 'full_name' => 'سفير '.Str::random(4),
            'email' => 'amb'.Str::random(8).'@example.test', 'mobile_phone' => '+31612345678', 'nationality' => 'يمني', 'gender' => 'male',
            'country' => 'اليمن', 'city' => 'صنعاء', 'university_name' => 'جامعة صنعاء', 'faculty' => 'كلية الحاسبات', 'major' => 'علوم الحاسوب',
            'study_year' => 'الثالثة', 'motivation_why' => 'أريد المساهمة.', 'contribution_what' => 'فعاليات.', 'expected_gain' => 'مهارات.',
        ], $over));
    }

    /** A pending application submitted while SIGNED IN to $user's account (created_by is written from the authenticated request). */
    private function applicationFor(User $user, array $over = []): AmbassadorApplication
    {
        return $this->application(array_merge(['email' => $user->email, 'created_by' => $user->id, 'submitter_proof' => 'first_party_session'], $over));
    }

    /** A pending application whose email merely MATCHES a verified account (submitted anonymously, or by somebody else). */
    private function anonymousApplicationFor(User $user, array $over = []): AmbassadorApplication
    {
        return $this->application(array_merge(['email' => $user->email, 'created_by' => null], $over));
    }

    /** An application approved earlier, active, linked to $user, not activated (how the existing ambassadors look). Proven by default. */
    private function earlierApproved(User $user, bool $proven = true): AmbassadorApplication
    {
        $a = $this->application(['status' => 'approved', 'email' => $user->email, 'user_id' => $user->id, 'ambassador_status' => 'active', 'created_by' => $proven ? $user->id : null, 'submitter_proof' => $proven ? 'first_party_session' : null]);
        $a->update(['ambassador_number' => AmbassadorProfileService::numberFor($a)]);

        return $a->fresh();
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);

        return $this;
    }

    private function approve(AmbassadorApplication $a, ?User $by = null)
    {
        return $this->as($by ?? $this->user('hr_manager'))->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'approved']);
    }

    private function activator(string $role = 'hr_manager'): User
    {
        $u = $this->user($role);
        $this->assignPermission($u, self::ACTIVATE, 'allow');

        return $u->fresh();
    }

    private function emails(): int
    {
        return Queue::pushed(SendLoggedEmailJob::class)->count();
    }

    // ═══ Approval ════════════════════════════════════════════════════════════

    public function test_approving_a_verified_student_account_activates_it_in_one_step_and_queues_one_message(): void
    {
        $student = $this->user('student');
        $a = $this->applicationFor($student);
        $approver = $this->user('hr_manager');

        $this->approve($a, $approver)->assertOk();

        $a = $a->fresh();
        $this->assertSame($student->id, $a->user_id, 'linked');
        $this->assertSame('ambassador', $student->fresh()->role, 'role switched');
        $this->assertNotNull($a->account_activated_at, 'profile on');
        $this->assertSame($approver->id, $a->account_activated_by);
        $this->assertSame('student', $a->activation_role_before);
        $this->assertSame('activated', $a->acceptance_email_kind);
        $this->assertSame(1, $this->emails(), 'one message for the one event');

        $log = NotificationLog::where('type', 'ambassador_status_changed')->sole();
        $this->assertSame($a->acceptance_email_log_id, $log->id);
        $this->assertSame('activated', $log->payload['kind']);
        $this->assertSame($student->email, $log->recipient);
    }

    public function test_the_activated_message_says_the_profile_is_on_with_name_number_and_the_profile_link(): void
    {
        $student = $this->user('student');
        $a = $this->applicationFor($student, ['full_name' => 'نورة بنت عبد الله']);
        $this->approve($a)->assertOk();
        $a = $a->fresh();

        $html = (new AmbassadorStatusChangedMail($a->full_name, 'approved', null, null, 'activated', $a->ambassador_number, 'https://emc.test/dashboard/ambassador/profile'))->render();

        $this->assertStringContainsString('نورة بنت عبد الله', $html);
        $this->assertStringContainsString('تم تفعيل ملفك', $html);
        $this->assertStringContainsString($a->ambassador_number, $html);
        $this->assertStringContainsString('https://emc.test/dashboard/ambassador/profile', $html);
        $this->assertStringContainsString('EMC', $html);
    }

    public function test_replaying_the_approval_or_toggling_the_status_never_repeats_the_message_or_the_role_change(): void
    {
        $student = $this->user('student');
        $a = $this->applicationFor($student);
        $admin = $this->user('hr_manager');
        $this->approve($a, $admin)->assertOk();
        $stampedAt = $a->fresh()->account_activated_at;

        $this->approve($a, $admin)->assertOk();   // same status again: nothing to do
        $this->as($admin)->patchJson("/api/admin/ambassador-applications/{$a->id}/status", ['status' => 'under_review'])->assertOk();
        $this->approve($a, $admin)->assertOk();   // approved again after a round trip

        $approvalMessages = NotificationLog::where('type', 'ambassador_status_changed')->get()->filter(fn ($l) => isset($l->payload['kind']))->count();
        $this->assertSame(1, $approvalMessages, 'a replay never sends a second acceptance message (the under-review notice is its own event)');
        $this->assertSame(1, AuditLog::where('action', 'ambassador.account_activated')->count());
        $this->assertEquals($stampedAt, $a->fresh()->account_activated_at);
    }

    public function test_approving_again_after_a_pause_still_tells_the_applicant_with_the_ordinary_status_message_and_activates_nothing(): void
    {
        $student = $this->user('student');
        $a = $this->applicationFor($student);
        $a->update(['status' => 'under_review', 'user_id' => $student->id, 'ambassador_status' => 'paused', 'ambassador_number' => 'AMB-2026-000001']);

        $this->approve($a)->assertOk();

        $this->assertNull($a->fresh()->account_activated_at, 'a pause is never lifted by an approval');
        $this->assertSame('student', $student->fresh()->role);
        $this->assertSame(1, $this->emails(), 'the applicant still hears about the decision, once');
        $this->assertNull(NotificationLog::where('type', 'ambassador_status_changed')->sole()->payload['kind'] ?? null, 'the ordinary status message, not an activation one');
    }

    // ═══ Ownership: the role changes by itself only when the server saw the applicant signed in as that account ═══

    public function test_an_application_that_only_carries_a_students_email_never_changes_that_students_role_nor_sends_them_the_activated_message(): void
    {
        $victim = $this->user('student', ['email_verified_at' => now()->subYear()]);   // verified long before the application
        $a = $this->anonymousApplicationFor($victim);

        $this->approve($a)->assertOk();

        $a = $a->fresh();
        $this->assertSame('student', $victim->fresh()->role, 'the other student keeps their role');
        $this->assertNull($a->account_activated_at, 'nothing is switched on');
        $this->assertNull($a->user_id, 'the matching email links nothing');
        $this->assertSame('pending_link', AmbassadorActivationService::stateOf($a), '«بانتظار ربط الحساب»');
        $this->assertSame('approved', $a->status, 'the acceptance decision is kept');
        $this->as($victim)->getJson('/api/ambassador/profile')->assertNotFound();
        $this->as($victim)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.is_ambassador', false);
        $this->assertSame(0, AuditLog::where('action', 'ambassador.account_activated')->count());

        $kinds = NotificationLog::where('type', 'ambassador_status_changed')->get()->map(fn ($l) => $l->payload['kind'] ?? null)->all();
        $this->assertNotContains('activated', $kinds, 'no «تم تفعيل ملفك» for an account nobody proved they own');
        $this->assertSame(['pending_link'], $kinds, 'only the «accepted, account not linked yet» notice');
    }

    public function test_an_application_submitted_while_signed_in_as_somebody_else_does_not_activate_the_matching_account_either(): void
    {
        $victim = $this->user('student', ['email_verified_at' => now()->subYear()]);
        $attacker = $this->user('student');
        $a = $this->anonymousApplicationFor($victim, ['created_by' => $attacker->id, 'submitter_proof' => 'first_party_session']);

        $this->approve($a)->assertOk();

        $this->assertSame('student', $victim->fresh()->role, 'the address on the form does not touch the other account');
        $this->assertNotSame($victim->id, $a->fresh()->user_id, 'and does not link it');
        // the application belongs to the account it was submitted from: that one (and only that one) is activated
        $this->assertSame($attacker->id, $a->fresh()->user_id);
        $this->assertSame($attacker->email, NotificationLog::where('type', 'ambassador_status_changed')->sole()->recipient);
    }

    public function test_the_manual_action_asks_an_admin_to_confirm_ownership_when_the_server_could_not_prove_it_and_records_the_confirmation(): void
    {
        $student = $this->user('student');
        $a = $this->earlierApproved($student, proven: false);
        $by = $this->activator();
        $url = "/api/admin/ambassador-applications/{$a->id}/activate-account";

        $panel = $this->as($by)->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk();
        $this->assertSame('unproven', $panel->json('data.activation.ownership'));
        $this->assertTrue($panel->json('data.activation.requires_ownership_confirmation'));

        $refused = $this->as($by)->postJson($url)->assertStatus(409);
        $this->assertSame('needs_ownership_confirmation', $refused->json('reason'));
        $this->assertSame('student', $student->fresh()->role);
        $this->assertSame(0, $this->emails());

        $this->as($by)->postJson($url, ['confirm_ownership' => true])->assertOk()->assertJsonPath('data.already', false);
        $this->assertSame('ambassador', $student->fresh()->role);
        $this->assertSame(1, $this->emails());
        $audit = AuditLog::where('action', 'ambassador.account_activated')->sole();
        $this->assertStringContainsString('admin_confirmed', json_encode($audit->toArray()));
    }

    public function test_an_applicant_proven_to_own_the_account_needs_no_ownership_confirmation(): void
    {
        $student = $this->user('student');
        $a = $this->earlierApproved($student);   // proven: submitted while signed in as that account
        $by = $this->activator();

        $panel = $this->as($by)->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk();
        $this->assertSame('proven', $panel->json('data.activation.ownership'));
        $this->assertFalse($panel->json('data.activation.requires_ownership_confirmation'));

        $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account")->assertOk();
        $this->assertSame('ambassador', $student->fresh()->role);
    }

    public function test_the_public_form_records_who_submitted_only_from_the_signed_in_request(): void
    {
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('The form validates the email domain with a DNS lookup; no network here.');
        }

        $payload = fn (string $email) => [
            'full_name' => 'Noura Test', 'email' => $email, 'mobile_phone' => '+31612345678', 'nationality' => 'Yemeni', 'gender' => 'female',
            'country' => 'Yemen', 'city' => 'Sanaa', 'university_name' => 'Sanaa University', 'faculty' => 'Computing', 'major' => 'CS',
            'study_year' => '3', 'motivation_why' => str_repeat('motivation ', 8), 'contribution_what' => str_repeat('contribution ', 6),
            'expected_gain' => str_repeat('skills ', 6), 'agree_terms' => '1', 'cv_file' => $this->pdfCv(),
        ];
        Storage::fake();

        $student = $this->user('student');
        $this->as($student)->post('/api/ambassador-applications', $payload('signed.in.test@gmail.com'), ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame($student->id, AmbassadorApplication::where('email', 'signed.in.test@gmail.com')->value('created_by'));

        $this->app['auth']->forgetGuards();
        $this->post('/api/ambassador-applications', $payload('anonymous.test@gmail.com'), ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertNull(AmbassadorApplication::where('email', 'anonymous.test@gmail.com')->value('created_by'), 'an email typed in the form proves nothing');
    }

    public function test_a_submission_made_while_impersonating_an_account_does_not_count_as_proof_of_ownership(): void
    {
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('The form validates the email domain with a DNS lookup; no network here.');
        }
        Storage::fake();
        $student = $this->user('student');
        $payload = [
            'full_name' => 'Noura Test', 'email' => 'impersonated.test@gmail.com', 'mobile_phone' => '+31612345678', 'nationality' => 'Yemeni', 'gender' => 'female',
            'country' => 'Yemen', 'city' => 'Sanaa', 'university_name' => 'Sanaa University', 'study_year' => '3',
            'motivation_why' => str_repeat('motivation ', 8), 'contribution_what' => str_repeat('contribution ', 6), 'expected_gain' => str_repeat('skills ', 6),
            'agree_terms' => '1', 'cv_file' => $this->pdfCv(),
        ];

        $this->app['auth']->forgetGuards();
        $token = $student->createToken('impersonation', [\App\Support\ApiCredential::IMPERSONATION_ABILITY])->plainTextToken;
        $this->withToken($token)->post('/api/ambassador-applications', $payload, ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertNull(AmbassadorApplication::where('email', 'impersonated.test@gmail.com')->value('created_by'), 'impersonation proves nothing about the account owner');
    }

    public function test_a_signed_in_applicant_is_linked_to_their_own_account_even_when_they_typed_another_email(): void
    {
        $mine = $this->user('student');
        $other = $this->user('student', ['email_verified_at' => now()->subYear()]);   // the typed address belongs to somebody else
        $a = $this->application(['email' => $other->email, 'created_by' => $mine->id, 'submitter_proof' => 'first_party_session']);

        $this->approve($a)->assertOk();

        $a = $a->fresh();
        $this->assertSame($mine->id, $a->user_id, 'linked to the account the applicant was signed in to');
        $this->assertSame('ambassador', $mine->fresh()->role);
        $this->assertSame('student', $other->fresh()->role, 'the typed address does not drag another account in');
    }

    private function formPayload(string $email): array
    {
        return [
            'full_name' => 'Noura Test', 'email' => $email, 'mobile_phone' => '+31612345678', 'nationality' => 'Yemeni', 'gender' => 'female',
            'country' => 'Yemen', 'city' => 'Sanaa', 'university_name' => 'Sanaa University', 'study_year' => '3',
            'motivation_why' => str_repeat('motivation ', 8), 'contribution_what' => str_repeat('contribution ', 6), 'expected_gain' => str_repeat('skills ', 6),
            'agree_terms' => '1', 'cv_file' => $this->pdfCv(),
        ];
    }

    private function saveDraftAs(?User $user, string $email, string $token): void
    {
        $draft = ['draft_token' => $token, 'full_name' => 'Noura Test', 'email' => $email, 'mobile_phone' => '+31612345678', 'nationality' => 'Yemeni', 'gender' => 'female',
            'country' => 'Yemen', 'city' => 'Sanaa', 'university_name' => 'Sanaa University', 'motivation_why' => 'draft', 'contribution_what' => 'draft', 'expected_gain' => 'draft'];
        $this->app['auth']->forgetGuards();
        ($user ? $this->as($user) : $this)->postJson('/api/ambassador-applications/draft', $draft)->assertOk();
    }

    public function test_a_stranger_who_types_the_same_email_cannot_finalize_somebody_elses_draft_and_gets_a_record_of_their_own(): void
    {
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('The form validates the email domain with a DNS lookup; no network here.');
        }
        Storage::fake();
        $student = $this->user('student');
        $email = 'draft.owner.test@gmail.com';
        $this->saveDraftAs($student, $email, 'tok-'.Str::random(20));
        $draft = AmbassadorApplication::where('email', $email)->sole();
        $this->assertSame($student->id, $draft->created_by);
        $this->assertSame('first_party_session', $draft->submitter_proof);

        $this->app['auth']->forgetGuards();
        $this->post('/api/ambassador-applications', $this->formPayload($email), ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertSame(2, AmbassadorApplication::where('email', $email)->count(), 'a record of their own, not the draft');
        $this->assertTrue((bool) $draft->fresh()->is_draft, 'the draft is untouched');
        $this->assertSame($student->id, $draft->fresh()->created_by);
        $mine = AmbassadorApplication::where('email', $email)->where('id', '!=', $draft->id)->sole();
        $this->assertNull($mine->created_by);
        $this->assertNull($mine->submitter_proof);
    }

    public function test_the_draft_token_finalizes_the_draft_and_the_submitters_own_sign_in_decides_the_proof(): void
    {
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('The form validates the email domain with a DNS lookup; no network here.');
        }
        Storage::fake();
        $student = $this->user('student');

        // draft saved signed in, finalized with its token while signed OUT: finalized, but nobody is proven
        $emailA = 'token.final.test@gmail.com';
        $this->saveDraftAs($student, $emailA, 'tok-a-'.Str::random(16));
        $token = AmbassadorApplication::where('email', $emailA)->value('draft_token');
        $this->app['auth']->forgetGuards();
        $this->post('/api/ambassador-applications', $this->formPayload($emailA) + ['draft_token' => $token], ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame(1, AmbassadorApplication::where('email', $emailA)->count());
        $this->assertNull(AmbassadorApplication::where('email', $emailA)->value('created_by'));
        $this->assertNull(AmbassadorApplication::where('email', $emailA)->value('submitter_proof'));

        // draft saved anonymously, finalized by the account holder signed in WITH the token: proven (they submitted from inside the account)
        $emailB = 'token.signed.test@gmail.com';
        $this->saveDraftAs(null, $emailB, 'tok-b-'.Str::random(16));
        $tokenB = AmbassadorApplication::where('email', $emailB)->value('draft_token');
        $this->app['auth']->forgetGuards();
        $this->as($student)->post('/api/ambassador-applications', $this->formPayload($emailB) + ['draft_token' => $tokenB], ['Accept' => 'application/json'])->assertStatus(201);
        $this->assertSame($student->id, AmbassadorApplication::where('email', $emailB)->value('created_by'));
        $this->assertSame('first_party_session', AmbassadorApplication::where('email', $emailB)->value('submitter_proof'));
    }

    public function test_the_owner_of_a_draft_can_still_finalize_it_with_the_token_after_a_stranger_submitted_the_same_email_first(): void
    {
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('The form validates the email domain with a DNS lookup; no network here.');
        }
        Storage::fake();
        $email = 'squat.test@gmail.com';
        $this->saveDraftAs(null, $email, 'tok-own-'.Str::random(12));
        $draft = AmbassadorApplication::where('email', $email)->sole();

        $this->app['auth']->forgetGuards();
        $this->post('/api/ambassador-applications', $this->formPayload($email), ['Accept' => 'application/json'])->assertStatus(201);   // a stranger, first
        $this->assertSame(2, AmbassadorApplication::where('email', $email)->count());

        $this->app['auth']->forgetGuards();
        $this->post('/api/ambassador-applications', $this->formPayload($email) + ['draft_token' => $draft->draft_token], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertFalse((bool) $draft->fresh()->is_draft, 'the draft owner was not blocked by the stranger');
    }

    public function test_a_signed_in_owner_finalizes_their_own_draft_without_the_token(): void
    {
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('The form validates the email domain with a DNS lookup; no network here.');
        }
        Storage::fake();
        $student = $this->user('student');
        $email = 'owner.final.test@gmail.com';
        $this->saveDraftAs($student, $email, 'tok-'.Str::random(20));

        $this->app['auth']->forgetGuards();
        $this->as($student)->post('/api/ambassador-applications', $this->formPayload($email), ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertSame(1, AmbassadorApplication::where('email', $email)->count(), 'the draft was finalized, not duplicated');
        $this->assertSame('first_party_session', AmbassadorApplication::where('email', $email)->value('submitter_proof'));
    }

    public function test_a_legacy_created_by_without_the_first_party_marker_never_activates_by_itself(): void
    {
        $student = $this->user('student');
        // how every application written before the marker looks: a created_by of unknown origin
        $a = $this->application(['email' => $student->email, 'created_by' => $student->id, 'submitter_proof' => null]);

        $this->approve($a)->assertOk();

        $this->assertNull($a->fresh()->user_id);
        $this->assertSame('student', $student->fresh()->role);
        $this->assertNull($a->fresh()->account_activated_at);
        $this->assertSame('pending_link', AmbassadorActivationService::stateOf($a->fresh()));
    }

    public function test_an_authorised_admin_links_an_account_after_verifying_ownership_and_it_is_audited(): void
    {
        $student = $this->user('student');
        $a = $this->anonymousApplicationFor($student);
        $this->approve($a)->assertOk();
        $by = $this->activator();
        $url = "/api/admin/ambassador-applications/{$a->id}/link-account";

        $panel = $this->as($by)->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk();
        $this->assertTrue($panel->json('data.activation.can_link'));
        $this->assertSame('pending_link', $panel->json('data.ambassador_account_state'));

        $this->as($by)->postJson($url, ['email' => $student->email])->assertStatus(409)->assertJsonPath('reason', 'needs_ownership_confirmation');
        $this->assertNull($a->fresh()->user_id);

        $this->as($by)->postJson($url, ['email' => strtoupper($student->email), 'confirm_ownership' => true])->assertOk()->assertJsonPath('data.state', 'pending_activation');
        $this->assertSame($student->id, $a->fresh()->user_id);
        $this->assertSame('student', $student->fresh()->role, 'linking changes no role');
        $this->assertNull($a->fresh()->account_activated_at);
        $this->as($student)->getJson('/api/ambassador/profile')->assertNotFound();   // linked by hand but neither activated nor proven: no profile yet

        $log = AuditLog::where('action', 'ambassador.account_linked')->where('entity_id', $a->id)->sole();
        $this->assertSame($by->id, (int) $log->user_id, 'who linked it');
        $this->assertStringContainsString('admin_confirmed', json_encode($log->toArray()));

        $this->as($by)->postJson($url, ['user_id' => $student->id, 'confirm_ownership' => true])->assertOk()->assertJsonPath('data.already', true);
        $this->assertSame(1, AuditLog::where('action', 'ambassador.account_linked')->where('entity_id', $a->id)->count());

        // then the activation, which asks for the confirmation again (a link is not an activation)
        $activate = "/api/admin/ambassador-applications/{$a->id}/activate-account";
        $this->as($by)->postJson($activate)->assertStatus(409)->assertJsonPath('reason', 'needs_ownership_confirmation');
        $this->as($by)->postJson($activate, ['confirm_ownership' => true])->assertOk();
        $this->assertSame('ambassador', $student->fresh()->role);
        $this->as($student)->getJson('/api/ambassador/profile')->assertOk()->assertJsonPath('data.account_activated', true);
    }

    public function test_the_link_action_is_permission_gated_and_refuses_self_submitter_unknown_and_taken_accounts(): void
    {
        $student = $this->user('student');
        $a = $this->anonymousApplicationFor($student);
        $this->approve($a)->assertOk();
        $url = "/api/admin/ambassador-applications/{$a->id}/link-account";
        $body = ['email' => $student->email, 'confirm_ownership' => true];

        $this->as($this->user('hr_manager'))->postJson($url, $body)->assertForbidden();   // no activation permission
        $statusOnly = $this->user('hr_manager');
        $this->assignPermission($statusOnly, 'ambassadors.change_status', 'allow');
        $this->as($statusOnly->fresh())->postJson($url, $body)->assertForbidden();

        $by = $this->activator();
        $this->as($by)->postJson($url, ['email' => 'nobody.here@example.test', 'confirm_ownership' => true])->assertStatus(404)->assertJsonPath('reason', 'account_not_found');
        $this->as($by)->postJson($url, ['email' => $by->email, 'confirm_ownership' => true])->assertForbidden()->assertJsonPath('reason', 'self_link');

        $a->update(['created_by' => $by->id]);   // the admin typed the application in themselves
        $this->as($by)->postJson($url, $body)->assertForbidden()->assertJsonPath('reason', 'submitter_cannot_confirm');
        $a->update(['created_by' => null]);

        $inactive = $this->user('student', ['is_active' => false]);
        $this->as($by)->postJson($url, ['user_id' => $inactive->id, 'confirm_ownership' => true])->assertStatus(422)->assertJsonPath('reason', 'account_inactive');

        $this->earlierApproved($student);   // the account already belongs to another live ambassador record
        $this->as($by)->postJson($url, $body)->assertStatus(409)->assertJsonPath('reason', 'account_taken');
        $this->assertNull($a->fresh()->user_id);
    }

    public function test_an_activation_never_travels_to_the_next_account_linked_to_a_record(): void
    {
        $first = $this->user('student');
        $second = $this->user('student');
        $a = $this->earlierApproved($first);
        $by = $this->activator();
        $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account")->assertOk();
        $this->assertNotNull($a->fresh()->account_activated_at);

        // the first account re-applies elsewhere: the retired record releases it (the real path), and the activation goes with it
        $a->update(['ambassador_status' => 'former']);
        $fresh = $this->application(['email' => $first->email, 'created_by' => $first->id, 'submitter_proof' => 'first_party_session']);
        $this->assertTrue(app(AmbassadorProfileService::class)->freeAccountOf($first, $fresh));
        $this->assertNull($a->fresh()->user_id);
        $this->assertNull($a->fresh()->account_activated_at, 'releasing the account clears its activation');
        $a->update(['ambassador_status' => 'active']);   // later set back to active by someone holding the status permission
        $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/link-account", ['user_id' => $second->id, 'confirm_ownership' => true])->assertOk();

        $linked = $a->fresh();
        $this->assertSame($second->id, $linked->user_id);
        $this->assertNull($linked->account_activated_at, 'a new link starts un-activated');
        $this->as($second)->getJson('/api/ambassador/profile')->assertNotFound();
        $this->assertSame('student', $second->fresh()->role);
    }

    public function test_the_link_action_refuses_an_unverified_account_a_privileged_role_for_a_non_root_actor_and_a_record_that_was_activated_before(): void
    {
        $by = $this->activator();
        $unverified = $this->user('student', ['email_verified_at' => null]);
        $a = $this->anonymousApplicationFor($unverified);
        $this->approve($a)->assertOk();
        $url = "/api/admin/ambassador-applications/{$a->id}/link-account";

        $this->as($by)->postJson($url, ['email' => $unverified->email, 'confirm_ownership' => true])->assertStatus(422)->assertJsonPath('reason', 'email_unverified');

        $admin = $this->user('admin');
        $this->as($by)->postJson($url, ['user_id' => $admin->id, 'confirm_ownership' => true])->assertForbidden()->assertJsonPath('reason', 'forbidden_role');
        $this->as($this->user('super_admin'))->postJson($url, ['user_id' => $admin->id, 'confirm_ownership' => true])->assertOk();
        $this->assertSame($admin->id, $a->fresh()->user_id);
        $this->assertSame('admin', $admin->fresh()->role, 'linking changes no role');

        $stale = $this->application(['status' => 'approved', 'ambassador_status' => 'active', 'user_id' => null, 'account_activated_at' => now()]);
        $this->as($by)->postJson("/api/admin/ambassador-applications/{$stale->id}/link-account", ['user_id' => $this->user('student')->id, 'confirm_ownership' => true])
            ->assertStatus(409)->assertJsonPath('reason', 'already_activated');
    }

    public function test_a_duplicate_submission_by_a_stranger_does_not_learn_the_reference_number_and_a_bad_draft_token_is_a_validation_error(): void
    {
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('The form validates the email domain with a DNS lookup; no network here.');
        }
        Storage::fake();
        $student = $this->user('student');
        $email = 'duplicate.test@gmail.com';
        $this->as($student)->post('/api/ambassador-applications', $this->formPayload($email), ['Accept' => 'application/json'])->assertStatus(201);

        $this->app['auth']->forgetGuards();
        $stranger = $this->post('/api/ambassador-applications', $this->formPayload($email), ['Accept' => 'application/json'])->assertStatus(409);
        $this->assertArrayNotHasKey('reference_number', (array) $stranger->json('data'));

        $this->as($student)->post('/api/ambassador-applications', $this->formPayload($email), ['Accept' => 'application/json'])->assertStatus(409)
            ->assertJsonStructure(['data' => ['reference_number']]);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/ambassador-applications', ['draft_token' => ['x']] + $this->formPayload('other.test@gmail.com'))->assertStatus(422);
    }

    public function test_a_record_whose_account_was_deleted_can_be_linked_again_and_a_linked_unactivated_account_is_told_it_is_pending(): void
    {
        $gone = $this->user('student');
        $a = $this->earlierApproved($gone, proven: false);
        $by = $this->activator();

        // linked but neither activated nor proven (how an earlier-linked ambassador looks): the profile is closed, with a clear reason
        $this->as($gone)->getJson('/api/ambassador/profile')->assertNotFound()->assertJsonPath('code', 'ACTIVATION_PENDING');

        $gone->delete();
        $replacement = $this->user('student');
        $panel = $this->as($by)->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk();
        $this->assertTrue($panel->json('data.activation.can_link'));
        $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/link-account", ['user_id' => $replacement->id, 'confirm_ownership' => true])->assertOk();
        $this->assertSame($replacement->id, $a->fresh()->user_id);
    }

    public function test_the_person_who_submitted_an_application_cannot_confirm_its_ownership_themselves(): void
    {
        $student = $this->user('student');
        $by = $this->activator();
        $a = $this->earlierApproved($student, proven: false);
        $a->update(['created_by' => $by->id]);   // the admin typed this application in for that student

        $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account", ['confirm_ownership' => true])
            ->assertForbidden()->assertJsonPath('reason', 'submitter_cannot_confirm');
        $this->assertSame('student', $student->fresh()->role);

        $this->as($this->activator())->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account", ['confirm_ownership' => true])->assertOk();
        $this->assertSame('ambassador', $student->fresh()->role);
    }

    public function test_someone_who_may_only_change_the_ambassador_status_cannot_reach_the_activation_or_its_ownership_confirmation(): void
    {
        $student = $this->user('student');
        $a = $this->earlierApproved($student, proven: false);
        $statusOnly = $this->user('hr_manager');
        $this->assignPermission($statusOnly, 'ambassadors.change_status', 'allow');

        $this->as($statusOnly->fresh())->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account", ['confirm_ownership' => true])->assertForbidden();
        $this->assertSame('student', $student->fresh()->role);
    }

    public function test_an_application_with_no_matching_account_stands_as_pending_link_and_says_the_next_step_not_that_the_profile_is_on(): void
    {
        $a = $this->application();

        $this->approve($a)->assertOk();

        $a = $a->fresh();
        $this->assertSame('approved', $a->status);
        $this->assertNull($a->user_id);
        $this->assertNull($a->account_activated_at);
        $this->assertSame('pending_link', $a->acceptance_email_kind);
        $this->assertSame(1, $this->emails());

        $html = (new AmbassadorStatusChangedMail($a->full_name, 'approved', null, null, 'pending_link', $a->ambassador_number, 'https://emc.test/register'))->render();
        $this->assertStringNotContainsString('تم تفعيل ملفك', str_replace('ولن نكتب «تم تفعيل ملفك» قبل أن يُفعَّل فعلًا', '', $html));
        $this->assertStringContainsString('يتحقق فريق المركز من حسابك', $html);
        $this->assertStringContainsString('https://emc.test/register', $html);

        $shown = $this->as($this->user('hr_manager'))->getJson('/api/admin/ambassador-applications')->assertOk()->json('data.0');
        $this->assertSame('pending_link', $shown['ambassador_account_state']);
    }

    public function test_an_account_that_holds_an_operational_role_is_linked_but_never_replaced_by_the_approval(): void
    {
        $ops = $this->user('operations_manager');
        $a = $this->applicationFor($ops);

        $this->approve($a)->assertOk();

        $this->assertSame($ops->id, $a->fresh()->user_id);
        $this->assertSame('operations_manager', $ops->fresh()->role, 'a role with other permissions is not replaced silently');
        $this->assertNull($a->fresh()->account_activated_at);
        $this->assertSame('pending_activation', $a->fresh()->acceptance_email_kind);
        $this->assertSame(1, $this->emails());
    }

    public function test_the_approval_and_the_role_change_are_one_unit_a_failure_leaves_neither(): void
    {
        $student = $this->user('student');
        $a = $this->applicationFor($student);
        Event::listen('eloquent.updating: '.User::class, function (User $u) {
            if ($u->isDirty('role')) {
                throw new \RuntimeException('simulated failure while switching the role');
            }
        });

        $this->approve($a)->assertStatus(500);

        $this->assertSame('new', $a->fresh()->status, 'the approval rolled back with it');
        $this->assertSame('student', $student->fresh()->role);
        $this->assertNull($a->fresh()->ambassador_status);
        $this->assertSame(0, $this->emails(), 'nothing is queued for a transaction that did not commit');
    }

    // ═══ The manual action ═══════════════════════════════════════════════════

    public function test_an_earlier_approved_ambassador_is_activated_by_hand_with_who_when_and_the_role_before_and_after(): void
    {
        $student = $this->user('student');
        $a = $this->earlierApproved($student);
        $number = $a->ambassador_number;
        $by = $this->activator();

        $res = $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account")->assertOk()->assertJsonPath('data.state', 'activated');

        $this->assertSame('ambassador', $student->fresh()->role);
        $this->assertSame($number, $a->fresh()->ambassador_number, 'the number is kept');
        $this->assertSame('student', $res->json('data.role_before'));
        $this->assertSame($by->name, $res->json('data.activated_by'));
        $this->assertNotNull($res->json('data.activated_at'));
        $this->assertSame('activated', $a->fresh()->acceptance_email_kind);
        $this->assertSame(1, $this->emails());

        $log = AuditLog::where('action', 'ambassador.account_activated')->sole();
        $this->assertSame($by->id, (int) $log->user_id);
        $this->assertSame('student', $log->old_values['role']);
        $this->assertSame('ambassador', $log->new_values['role']);
    }

    public function test_pressing_the_button_twice_changes_nothing_and_sends_nothing_more(): void
    {
        $a = $this->earlierApproved($this->user('student'));
        $by = $this->activator();

        $first = $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account")->assertOk();
        $second = $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account")->assertOk();

        $this->assertFalse($first->json('data.already'));
        $this->assertTrue($second->json('data.already'));
        $this->assertSame(1, $this->emails());
        $this->assertSame(1, AuditLog::where('action', 'ambassador.account_activated')->count());
    }

    public function test_an_administrative_role_is_replaced_only_after_an_explicit_confirmation_from_an_authorised_person(): void
    {
        $ops = $this->user('operations_manager');
        $a = $this->earlierApproved($ops);
        $by = $this->activator();
        $url = "/api/admin/ambassador-applications/{$a->id}/activate-account";

        $refused = $this->as($by)->postJson($url)->assertStatus(409);
        $this->assertSame('needs_confirmation', $refused->json('reason'));
        $this->assertStringContainsString('دورًا واحدًا', $refused->json('message'));
        $this->assertSame('operations_manager', $ops->fresh()->role);
        $this->assertSame(0, $this->emails());

        $this->as($by)->postJson($url, ['confirm_role_replace' => true, 'expected_role' => 'operations_manager'])->assertOk()->assertJsonPath('data.role_before', 'operations_manager');
        $this->assertSame('ambassador', $ops->fresh()->role);
        $this->assertSame(1, $this->emails());
    }

    public function test_a_confirmation_is_for_the_role_the_admin_saw_not_for_whatever_the_account_holds_later(): void
    {
        $user = $this->user('finance_manager');
        $a = $this->earlierApproved($user);
        $by = $this->activator();
        $url = "/api/admin/ambassador-applications/{$a->id}/activate-account";

        // the admin confirmed against «operations_manager» but the account now holds another role
        $this->as($by)->postJson($url, ['confirm_role_replace' => true, 'expected_role' => 'operations_manager'])->assertStatus(409)->assertJsonPath('reason', 'needs_confirmation');
        $this->as($by)->postJson($url, ['confirm_role_replace' => true])->assertStatus(409);
        $this->assertSame('finance_manager', $user->fresh()->role);
        $this->assertSame(0, $this->emails());
    }

    public function test_an_admin_level_account_is_replaced_only_by_a_super_admin_and_nobody_replaces_their_own_role(): void
    {
        $admin = $this->user('admin');
        $a = $this->earlierApproved($admin);
        $url = "/api/admin/ambassador-applications/{$a->id}/activate-account";

        $this->as($this->activator())->postJson($url, ['confirm_role_replace' => true, 'expected_role' => 'admin'])->assertForbidden()->assertJsonPath('reason', 'forbidden_role');
        $this->assertSame('admin', $admin->fresh()->role);

        $this->as($this->user('super_admin'))->postJson($url, ['confirm_role_replace' => true, 'expected_role' => 'admin'])->assertOk();
        $this->assertSame('ambassador', $admin->fresh()->role);

        // nobody activates their own account (and so changes their own role)
        $self = $this->activator('student');
        $mine = $this->earlierApproved($self);
        $this->as($self)->postJson("/api/admin/ambassador-applications/{$mine->id}/activate-account")->assertForbidden()->assertJsonPath('reason', 'self_activation');
        $this->assertSame('student', $self->fresh()->role);
    }

    public function test_a_record_that_cannot_be_activated_is_refused_with_its_reason(): void
    {
        $by = $this->activator();
        $cases = [
            'no_account' => fn () => $this->application(['status' => 'approved', 'ambassador_status' => 'active']),
            'email_unverified' => fn () => $this->earlierApproved($this->user('student', ['email_verified_at' => null])),
            'account_inactive' => fn () => $this->earlierApproved($this->user('student', ['is_active' => false])),
            'status_not_active' => fn () => tap($this->earlierApproved($this->user('student')), fn ($r) => $r->update(['ambassador_status' => 'paused'])),
        ];

        foreach ($cases as $reason => $make) {
            $a = $make();
            $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account")->assertStatus(422)->assertJsonPath('reason', $reason);
            $this->assertNull($a->fresh()->account_activated_at, $reason);
        }
        $this->assertSame(0, $this->emails());
    }

    public function test_only_someone_holding_the_activation_permission_can_activate_and_see_the_panel(): void
    {
        $student = $this->user('student');
        $a = $this->earlierApproved($student);
        $url = "/api/admin/ambassador-applications/{$a->id}/activate-account";

        foreach (['admin', 'hr_manager', 'digital_ambassadors_manager', 'student'] as $role) {
            $this->as($this->user($role))->postJson($url)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->postJson($url)->assertUnauthorized();
        $this->assertSame('student', $student->fresh()->role);

        $plain = $this->as($this->user('hr_manager'))->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk()->json('data');
        $this->assertArrayNotHasKey('activation', $plain);
        $this->assertSame('pending_activation', $plain['ambassador_account_state']);

        $panel = $this->as($this->activator())->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk()->json('data.activation');
        $this->assertSame('pending_activation', $panel['state']);
        $this->assertSame('student', $panel['account']['role']);
        $this->assertTrue($panel['account']['email_verified']);
        $this->assertTrue($panel['can_activate']);
        $this->assertFalse($panel['requires_role_confirmation']);

        $this->as($this->user('super_admin'))->postJson($url)->assertOk();
    }

    public function test_the_panel_shows_the_state_of_the_message_from_the_email_log(): void
    {
        $a = $this->earlierApproved($this->user('student'));
        $by = $this->activator();
        $this->as($by)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account")->assertOk();

        $panel = $this->as($by)->getJson("/api/admin/ambassador-applications/{$a->id}")->json('data.activation');
        $this->assertSame('activated', $panel['email']['kind']);
        $this->assertSame('pending', $panel['email']['status']);

        NotificationLog::whereKey($a->fresh()->acceptance_email_log_id)->update(['status' => 'failed', 'error_message' => 'smtp refused']);
        $panel = $this->as($by)->getJson("/api/admin/ambassador-applications/{$a->id}")->json('data.activation');
        $this->assertSame('failed', $panel['email']['status']);
        $this->assertSame('smtp refused', $panel['email']['error']);
    }

    public function test_a_pending_message_then_the_activation_are_two_events_and_each_is_sent_once(): void
    {
        $a = $this->application();
        $this->approve($a)->assertOk();
        $this->assertSame(1, $this->emails(), 'the «accepted, register» notice');

        // the person registers with that address and verifies it; a staff member links and activates
        $student = $this->user('student', ['email' => $a->email]);
        $by = $this->activator();
        $this->artisan("ambassadors:link-accounts --application={$a->id} --user={$student->id} --confirm-ownership --apply")->assertSuccessful();

        $url = "/api/admin/ambassador-applications/{$a->id}/activate-account";
        $this->as($by)->postJson($url)->assertStatus(409)->assertJsonPath('reason', 'needs_ownership_confirmation');
        $this->as($by)->postJson($url, ['confirm_ownership' => true])->assertOk();
        $this->as($by)->postJson($url, ['confirm_ownership' => true])->assertOk();

        $this->assertSame(2, $this->emails(), 'the notice, then the activation: one each');
        $this->assertSame('activated', $a->fresh()->acceptance_email_kind);
    }

    // ═══ What the role change must not touch ═════════════════════════════════

    public function test_replacing_student_keeps_courses_certificates_and_invoices_readable_and_owned(): void
    {
        $student = $this->user('student');
        $stranger = $this->user('student');
        $course = Course::factory()->free()->create(['status' => 'published']);
        $registration = Registration::factory()->create(['user_id' => $student->id, 'course_id' => $course->id, 'status' => 'confirmed']);
        $certificate = Certificate::factory()->create(['user_id' => $student->id, 'course_id' => $course->id, 'status' => 'issued']);
        $theirs = Certificate::factory()->create(['user_id' => $stranger->id, 'course_id' => $course->id, 'status' => 'issued']);
        $order = Order::forceCreate(['user_id' => $student->id, 'course_id' => $course->id, 'order_number' => 'ORD-AMB-1', 'type' => 'course', 'subtotal' => 10, 'total' => 10, 'currency' => 'EUR', 'status' => 'paid']);

        $this->as($this->activator())->postJson('/api/admin/ambassador-applications/'.$this->earlierApproved($student)->id.'/activate-account')->assertOk();
        $this->assertSame('ambassador', $student->fresh()->role);

        $me = $student->fresh();
        $this->assertContains($registration->id, array_column($this->as($me)->getJson('/api/student/registrations')->assertOk()->json('data'), 'id'));
        $this->assertContains($certificate->id, array_column($this->as($me)->getJson('/api/student/certificates')->assertOk()->json('data'), 'id'));
        $this->as($me)->getJson("/api/student/certificates/{$certificate->id}")->assertOk();
        $this->assertContains($order->id, array_column($this->as($me)->getJson('/api/student/orders')->assertOk()->json('data'), 'id'));
        $this->as($me)->getJson('/api/student/dashboard')->assertOk();

        // each record is still checked against its owner
        $this->as($me)->getJson("/api/student/certificates/{$theirs->id}")->assertForbidden();
        $this->assertNotContains($theirs->id, array_column($this->as($me)->getJson('/api/student/certificates')->json('data'), 'id'));
    }

    public function test_the_english_institute_student_routes_follow_learning_not_the_student_role(): void
    {
        $ambassador = $this->user('ambassador');
        $status = $this->as($ambassador)->getJson('/api/institute/student/placement-test')->status();

        $this->assertNotSame(403, $status, 'an ambassador keeps the placement test (it answered '.$status.')');
    }
}
