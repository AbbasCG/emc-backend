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
        return $this->application(array_merge(['email' => $user->email, 'created_by' => $user->id], $over));
    }

    /** A pending application whose email merely MATCHES a verified account (submitted anonymously, or by somebody else). */
    private function anonymousApplicationFor(User $user, array $over = []): AmbassadorApplication
    {
        return $this->application(array_merge(['email' => $user->email, 'created_by' => null], $over));
    }

    /** An application approved earlier, active, linked to $user, not activated (how the existing ambassadors look). Proven by default. */
    private function earlierApproved(User $user, bool $proven = true): AmbassadorApplication
    {
        $a = $this->application(['status' => 'approved', 'email' => $user->email, 'user_id' => $user->id, 'ambassador_status' => 'active', 'created_by' => $proven ? $user->id : null]);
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
        $this->assertSame('pending_activation', AmbassadorActivationService::stateOf($a), '«بانتظار التفعيل»');
        $this->assertSame('approved', $a->status, 'the acceptance decision is kept');
        $this->assertSame(0, AuditLog::where('action', 'ambassador.account_activated')->count());

        $kinds = NotificationLog::where('type', 'ambassador_status_changed')->get()->map(fn ($l) => $l->payload['kind'] ?? null)->all();
        $this->assertNotContains('activated', $kinds, 'no «تم تفعيل ملفك» for an account nobody proved they own');
        $this->assertSame(['pending_activation'], $kinds, 'only the «accepted, awaiting activation» notice');
    }

    public function test_an_application_submitted_while_signed_in_as_somebody_else_does_not_activate_the_matching_account_either(): void
    {
        $victim = $this->user('student', ['email_verified_at' => now()->subYear()]);
        $attacker = $this->user('student');
        $a = $this->anonymousApplicationFor($victim, ['created_by' => $attacker->id]);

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
        $a = $this->application(['email' => $other->email, 'created_by' => $mine->id]);

        $this->approve($a)->assertOk();

        $a = $a->fresh();
        $this->assertSame($mine->id, $a->user_id, 'linked to the account the applicant was signed in to');
        $this->assertSame('ambassador', $mine->fresh()->role);
        $this->assertSame('student', $other->fresh()->role, 'the typed address does not drag another account in');
    }

    public function test_a_draft_saved_signed_in_but_submitted_anonymously_carries_no_proof(): void
    {
        if (! checkdnsrr('gmail.com', 'MX')) {
            $this->markTestSkipped('The form validates the email domain with a DNS lookup; no network here.');
        }
        Storage::fake();
        $student = $this->user('student');
        $email = 'draft.owner.test@gmail.com';

        $this->as($student)->postJson('/api/ambassador-applications/draft', ['draft_token' => 'tok-'.Str::random(20), 'full_name' => 'Noura Test', 'email' => $email, 'mobile_phone' => '+31612345678', 'nationality' => 'Yemeni', 'gender' => 'female', 'country' => 'Yemen', 'city' => 'Sanaa', 'university_name' => 'Sanaa University', 'motivation_why' => 'draft', 'contribution_what' => 'draft', 'expected_gain' => 'draft'])->assertOk();
        $this->assertSame($student->id, AmbassadorApplication::where('email', $email)->value('created_by'), 'the draft was saved signed in');

        $this->app['auth']->forgetGuards();
        $this->post('/api/ambassador-applications', [
            'full_name' => 'Noura Test', 'email' => $email, 'mobile_phone' => '+31612345678', 'nationality' => 'Yemeni', 'gender' => 'female',
            'country' => 'Yemen', 'city' => 'Sanaa', 'university_name' => 'Sanaa University', 'study_year' => '3',
            'motivation_why' => str_repeat('motivation ', 8), 'contribution_what' => str_repeat('contribution ', 6), 'expected_gain' => str_repeat('skills ', 6),
            'agree_terms' => '1', 'cv_file' => $this->pdfCv(),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertNull(AmbassadorApplication::where('email', $email)->value('created_by'), 'the submission itself was anonymous: no proof');
        $this->assertSame(1, AmbassadorApplication::where('email', $email)->count(), 'the draft was finalized, not duplicated');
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
        $this->assertStringContainsString('بالبريد نفسه', $html);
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
        $this->artisan("ambassadors:link-accounts --application={$a->id} --user={$student->id} --apply")->assertSuccessful();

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
