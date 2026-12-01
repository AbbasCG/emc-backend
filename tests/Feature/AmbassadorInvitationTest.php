<?php

namespace Tests\Feature;

use App\Jobs\SendLoggedEmailJob;
use App\Models\AmbassadorAccountInvitation;
use App\Models\AmbassadorApplication;
use App\Models\AuditLog;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\AmbassadorProfileService;
use Database\Seeders\ImpersonatePermissionSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\GrantsTicketReviewPermissions;
use Tests\TestCase;

/**
 * «إنشاء حساب سفير وإرسال دعوة» and «إرسال رسالة توثيق البريد» (single and for a selection) for approved ambassadors.
 * All addresses are fake (example.test); mail goes to a fake queue and is only RENDERED by the tests, never sent.
 */
class AmbassadorInvitationTest extends TestCase
{
    use GrantsTicketReviewPermissions;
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

    private function activator(string $role = 'hr_manager'): User
    {
        $u = $this->user($role);
        $this->assignPermission($u, self::ACTIVATE, 'allow');

        return $u->fresh();
    }

    /** An ambassador approved earlier and active, NOT linked to any account. */
    private function unlinked(array $over = []): AmbassadorApplication
    {
        $a = AmbassadorApplication::create(array_merge([
            'uuid' => (string) Str::uuid(), 'status' => 'approved', 'is_draft' => false, 'full_name' => 'سفيرة '.Str::random(4),
            'email' => 'amb'.Str::random(8).'@example.test', 'mobile_phone' => '+31612345678', 'nationality' => 'يمني', 'gender' => 'female',
            'country' => 'اليمن', 'city' => 'صنعاء', 'university_name' => 'جامعة صنعاء', 'faculty' => 'كلية الحاسبات', 'major' => 'علوم الحاسوب',
            'study_year' => 'الثالثة', 'motivation_why' => 'أريد المساهمة.', 'contribution_what' => 'فعاليات.', 'expected_gain' => 'مهارات.',
            'ambassador_status' => 'active',
        ], $over));
        $a->update(['ambassador_number' => AmbassadorProfileService::numberFor($a)]);

        return $a->fresh();
    }

    /** An approved ambassador linked to an EXISTING account (verified or not). */
    private function linked(array $userOver = [], array $appOver = []): array
    {
        $user = $this->user('student', $userOver);

        return [$this->unlinked(array_merge(['email' => $user->email, 'user_id' => $user->id], $appOver)), $user];
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);

        return $this;
    }

    private function mails(string $type = null): int
    {
        return $type === null
            ? Queue::pushed(SendLoggedEmailJob::class)->count()
            : NotificationLog::query()->where('type', $type)->count();
    }

    /** The plain token, read the only place it exists: the rendered message. */
    private function tokenInLastMail(): string
    {
        $job = Queue::pushed(SendLoggedEmailJob::class)->last();
        $this->assertNotNull($job, 'a message was queued');
        $this->assertSame(1, preg_match('/#t=([A-Za-z0-9]{64})/', $job->mailable->render(), $m), 'the message carries the link');

        return $m[1];
    }

    private function invite(AmbassadorApplication $a, ?User $by = null)
    {
        return $this->as($by ?? $this->activator())->postJson("/api/admin/ambassador-applications/{$a->id}/invite-account");
    }

    private function accept(string $token, string $password = 'Str0ng-Pass-9', ?string $confirm = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/ambassador-invitations/accept', ['token' => $token, 'password' => $password, 'password_confirmation' => $confirm ?? $password]);
    }

    // ═══ 1. Create the account and invite ════════════════════════════════════

    public function test_inviting_creates_an_ambassador_account_links_it_keeps_it_suspended_and_sends_one_arabic_message_without_a_password(): void
    {
        $actor = $this->activator();
        $a = $this->unlinked();

        $this->invite($a, $actor)->assertOk()->assertJsonPath('data.already', false);

        $user = User::query()->where('email', $a->email)->firstOrFail();
        $this->assertSame('ambassador', $user->role);
        $this->assertFalse((bool) $user->is_active, 'no sign-in until the invitation is completed');
        $this->assertNull($user->email_verified_at, 'the email is NOT verified yet');
        $this->assertSame($a->full_name, $user->name);

        $fresh = $a->fresh();
        $this->assertSame($user->id, $fresh->user_id, 'linked to the application');
        $this->assertNull($fresh->account_activated_at, 'the ambassador profile stays off');
        $this->assertSame('pending_invitation', \App\Services\AmbassadorActivationService::stateOf($fresh));
        $this->assertSame('invitation', $fresh->acceptance_email_kind);
        $this->assertLessThanOrEqual(24, strlen((string) $fresh->acceptance_email_kind), 'must fit the varchar(24) column (SQLite does not enforce it, MariaDB does)');

        $this->assertSame(1, AmbassadorAccountInvitation::query()->count());
        $this->assertSame(1, $this->mails());
        $job = Queue::pushed(SendLoggedEmailJob::class)->first();
        $this->assertSame($a->email, $job->toEmail);
        $html = $job->mailable->render();
        $this->assertStringContainsString('تم إنشاء حسابك كسفير', $html);
        $this->assertStringContainsString('مرة واحدة فقط', $html);
        $this->assertStringContainsString('/ambassador-invitation#t=', $html, 'the token travels in the URL fragment, never the query');
        $this->assertStringNotContainsString('كلمة المرور المؤقتة', $html);

        // the log records who triggered it and never the link
        $log = NotificationLog::query()->where('type', 'ambassador_account_invitation')->firstOrFail();
        $this->assertSame($actor->id, (int) $log->triggered_by_user_id);
        $this->assertStringNotContainsString('#t=', json_encode($log->payload));
        $this->assertSame($log->id, (int) AmbassadorAccountInvitation::firstOrFail()->email_log_id);

        $audit = AuditLog::query()->where('action', 'ambassador.account_invited')->firstOrFail();
        $this->assertSame($actor->id, (int) $audit->user_id, 'the audit log says who did it');
        $this->assertSame($a->id, (int) $audit->entity_id);
    }

    public function test_only_the_hash_of_the_token_is_stored(): void
    {
        $this->invite($a = $this->unlinked())->assertOk();
        $token = $this->tokenInLastMail();

        $inv = AmbassadorAccountInvitation::firstOrFail();
        $this->assertSame(hash('sha256', $token), $inv->token_hash);
        foreach (['ambassador_account_invitations', 'ambassador_applications', 'users', 'notification_logs', 'audit_logs'] as $table) {
            $this->assertStringNotContainsString($token, json_encode(DB::table($table)->get()), "the token must not be stored in {$table}");
        }
    }

    public function test_pressing_twice_or_two_requests_at_once_create_one_account_one_invitation_and_one_message(): void
    {
        $actor = $this->activator();
        $a = $this->unlinked();

        $this->invite($a, $actor)->assertOk()->assertJsonPath('data.already', false);
        $this->invite($a, $actor)->assertOk()->assertJsonPath('data.already', true);
        $this->invite($a, $this->activator('admin'))->assertOk()->assertJsonPath('data.already', true);

        $this->assertSame(1, User::query()->where('email', $a->email)->count());
        $this->assertSame(1, AmbassadorAccountInvitation::query()->count());
        $this->assertSame(1, $this->mails());
    }

    public function test_an_existing_account_with_the_email_is_shown_for_review_and_nothing_is_created(): void
    {
        $existing = $this->user('student', ['email' => 'Same.Person@Example.test', 'email_verified_at' => null]);
        $a = $this->unlinked(['email' => 'same.person@example.test']);
        $actor = $this->activator();
        $usersBefore = User::withTrashed()->count();

        $r = $this->invite($a, $actor)->assertStatus(409)->assertJsonPath('reason', 'account_exists');
        $r->assertJsonPath('accounts.0.id', $existing->id)->assertJsonPath('accounts.0.email_verified', false)->assertJsonPath('accounts.0.role', 'student');

        $this->assertSame($usersBefore, User::withTrashed()->count());
        $this->assertNull($a->fresh()->user_id);
        $this->assertSame(0, $this->mails());
        $this->assertSame(0, AmbassadorAccountInvitation::query()->count());

        // and the details screen offers the review, not the button
        $panel = $this->as($this->activator())->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk()->json('data.activation');
        $this->assertFalse($panel['can_invite']);
        $this->assertSame($existing->id, $panel['email_matches'][0]['id']);
    }

    public function test_a_deleted_account_with_the_email_also_blocks_a_new_account(): void
    {
        $gone = $this->user('student', ['email' => 'former@example.test']);
        $gone->delete();
        $a = $this->unlinked(['email' => 'former@example.test']);

        $this->invite($a)->assertStatus(409)->assertJsonPath('reason', 'account_exists')->assertJsonPath('accounts.0.deleted', true);
        $this->assertSame(0, $this->mails());
    }

    public function test_an_ambiguous_match_is_refused_with_all_the_candidates(): void
    {
        $this->user('student', ['email' => 'dup@example.test']);
        $this->user('student', ['email' => 'DUP@example.test']);
        $a = $this->unlinked(['email' => 'dup@example.test']);

        $this->invite($a)->assertStatus(409)->assertJsonPath('reason', 'ambiguous_match')->assertJsonCount(2, 'accounts');
        $this->assertSame(0, $this->mails());
    }

    public function test_an_account_created_by_a_racing_request_between_the_check_and_the_insert_is_refused_not_duplicated(): void
    {
        $a = $this->unlinked(['email' => 'racer@example.test']);
        $inserted = false;
        User::creating(function (User $u) use (&$inserted) {
            if (! $inserted && $u->email === 'racer@example.test') {
                $inserted = true;
                DB::table('users')->insert(['name' => 'سباق', 'email' => 'racer@example.test', 'password' => 'x', 'role' => 'student', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->invite($a)->assertStatus(409)->assertJsonPath('reason', 'account_exists');

        // (in the test both inserts share one connection, so the rollback also removes the «other request's» row; in production it stays)
        $this->assertNull($a->fresh()->user_id);
        $this->assertSame(0, $this->mails());
        $this->assertSame(0, AmbassadorAccountInvitation::query()->count());
    }

    public function test_only_an_approved_active_unlinked_ambassador_is_invited_and_only_by_someone_with_the_permission(): void
    {
        $notApproved = $this->unlinked(['status' => 'new', 'ambassador_status' => null, 'ambassador_number' => null]);
        $paused = $this->unlinked(['ambassador_status' => 'paused']);
        [$linked] = $this->linked();

        $this->invite($notApproved)->assertStatus(422)->assertJsonPath('reason', 'status_not_active');
        $this->invite($paused)->assertStatus(422)->assertJsonPath('reason', 'status_not_active');
        $this->invite($linked)->assertStatus(409)->assertJsonPath('reason', 'already_linked');

        $plain = $this->unlinked();
        $this->invite($plain, $this->user('hr_manager'))->assertForbidden();                 // no permission
        $this->invite($plain, $this->user('student'))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/admin/ambassador-applications/{$plain->id}/invite-account")->assertUnauthorized();

        $this->assertSame(0, $this->mails());
        $this->assertSame(0, User::query()->where('email', $plain->email)->count());
    }

    public function test_a_message_the_central_pause_holds_back_is_recorded_not_lost_and_can_be_sent_again(): void
    {
        $actor = $this->activator();
        \App\Models\EmailSetting::query()->updateOrCreate(['key' => 'ambassador_account_invitation'], ['enabled' => true, 'paused' => true]);
        $a = $this->unlinked();

        $this->invite($a, $actor)->assertOk();

        $this->assertSame(0, $this->mails(), 'nothing is queued while the type is paused');
        $log = NotificationLog::query()->where('type', 'ambassador_account_invitation')->firstOrFail();
        $this->assertSame('skipped_disabled', $log->status, 'the Email Logs say why it was not sent');
        $panel = $this->as($actor)->getJson("/api/admin/ambassador-applications/{$a->id}")->json('data.activation.invitation');
        $this->assertSame('skipped_disabled', $panel['email']['status']);

        // once the pause is lifted the admin sends the link again
        \App\Models\EmailSetting::query()->where('key', 'ambassador_account_invitation')->update(['paused' => false]);
        $this->travel(2)->minutes();
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/resend-invitation")->assertOk();
        $this->assertSame(1, $this->mails());
    }

    // ═══ 2. The person completes the invitation ══════════════════════════════

    public function test_completing_the_invitation_sets_the_password_verifies_the_email_activates_the_profile_and_lets_them_sign_in(): void
    {
        $actor = $this->activator();
        $a = $this->unlinked();
        $this->invite($a, $actor)->assertOk();
        $token = $this->tokenInLastMail();
        $user = User::query()->where('email', $a->email)->firstOrFail();

        // before: cannot sign in (inactive, and nobody knows the random password)
        $this->postJson('/api/auth/login', ['email' => $a->email, 'password' => 'Str0ng-Pass-9'])->assertStatus(422);

        $this->accept($token)->assertOk()->assertJsonPath('success', true);

        $user->refresh();
        $this->assertTrue(Hash::check('Str0ng-Pass-9', $user->password));
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue((bool) $user->is_active);
        $this->assertSame('ambassador', $user->role);

        $a->refresh();
        $this->assertNotNull($a->account_activated_at);
        $this->assertSame($actor->id, (int) $a->account_activated_by, 'recorded as activated through the invitation the admin sent');
        $this->assertSame('activated', \App\Services\AmbassadorActivationService::stateOf($a));
        $this->assertNotNull(AmbassadorAccountInvitation::firstOrFail()->used_at);

        $this->assertSame(1, AuditLog::query()->where('action', 'ambassador.invitation_accepted')->count());
        $this->assertSame(1, $this->mails(), 'completing it sends nothing more');

        // after: signs in and reaches the ambassador profile
        $login = $this->postJson('/api/auth/login', ['email' => $a->email, 'password' => 'Str0ng-Pass-9'])->assertOk();
        $this->as($user->fresh())->getJson('/api/ambassador/profile')->assertOk();
    }

    public function test_the_link_works_once_a_second_use_is_refused_and_changes_nothing(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        $token = $this->tokenInLastMail();

        $this->accept($token, 'First-Pass-123')->assertOk();
        $hash = User::query()->where('email', $a->email)->value('password');

        $this->accept($token, 'Second-Pass-456')->assertStatus(410)->assertJsonPath('reason', 'used');
        $this->assertSame($hash, User::query()->where('email', $a->email)->value('password'), 'the second use did not change the password');
        $this->assertSame(1, AuditLog::query()->where('action', 'ambassador.invitation_accepted')->count());
    }

    public function test_an_expired_link_is_refused_and_leaves_the_account_suspended(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        $token = $this->tokenInLastMail();

        $this->travel(config('ambassadors.invitation_ttl_hours') + 1)->hours();

        $this->accept($token)->assertStatus(410)->assertJsonPath('reason', 'expired');
        $user = User::query()->where('email', $a->email)->firstOrFail();
        $this->assertFalse((bool) $user->is_active);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($a->fresh()->account_activated_at);

        $this->postJson('/api/ambassador-invitations/inspect', ['token' => $token])->assertStatus(410)->assertJsonPath('data.status', 'expired');
    }

    public function test_an_unknown_or_malformed_token_gets_the_same_refusal_and_inspect_leaks_nothing_until_it_is_valid(): void
    {
        $a = $this->unlinked(['full_name' => 'نورة الأحمدي', 'email' => 'noura.ahmadi@example.test']);
        $this->invite($a)->assertOk();
        $token = $this->tokenInLastMail();

        $this->accept(Str::random(64))->assertStatus(410)->assertJsonPath('reason', 'invalid');
        $this->accept('short')->assertStatus(410)->assertJsonPath('reason', 'invalid');
        $this->postJson('/api/ambassador-invitations/inspect', ['token' => Str::random(64)])->assertStatus(410)->assertExactJson(['success' => false, 'data' => ['status' => 'invalid']]);

        $ok = $this->postJson('/api/ambassador-invitations/inspect', ['token' => $token])->assertOk()->assertJsonPath('data.status', 'valid');
        $this->assertSame('نورة الأحمدي', $ok->json('data.name'));
        $masked = $ok->json('data.email_masked');
        $this->assertStringNotContainsString('noura.ahmadi', $masked);
        $this->assertStringContainsString('@', $masked);
        $this->assertSame(['status', 'name', 'email_masked'], array_keys($ok->json('data')), 'nothing else about the person or the record');

        $this->postJson('/api/ambassador-invitations/accept', [])->assertStatus(422);
    }

    public function test_a_weak_or_mismatched_password_is_refused_and_does_not_burn_the_link(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        $token = $this->tokenInLastMail();

        $this->accept($token, 'short')->assertStatus(422);
        $this->accept($token, 'Str0ng-Pass-9', 'Different-Pass-1')->assertStatus(422);
        $this->assertNull(AmbassadorAccountInvitation::firstOrFail()->used_at);

        $this->accept($token)->assertOk();
    }

    public function test_the_link_stops_working_when_the_ambassador_is_paused_or_the_record_deleted(): void
    {
        $paused = $this->unlinked();
        $this->invite($paused)->assertOk();
        $t1 = $this->tokenInLastMail();
        $paused->update(['ambassador_status' => 'paused']);
        $this->accept($t1)->assertStatus(410)->assertJsonPath('reason', 'invalid');
        $this->assertFalse((bool) User::query()->where('email', $paused->email)->value('is_active'));

        $deleted = $this->unlinked();
        $this->invite($deleted)->assertOk();
        $t2 = $this->tokenInLastMail();
        $this->as($this->user('super_admin'))->deleteJson("/api/admin/ambassador-applications/{$deleted->id}")->assertOk();
        $this->accept($t2)->assertStatus(410);
    }

    // ═══ 3. A fresh link ═════════════════════════════════════════════════════

    public function test_a_new_link_replaces_the_old_one_is_rate_limited_and_never_after_completion(): void
    {
        $actor = $this->activator();
        $a = $this->unlinked();
        $this->invite($a, $actor)->assertOk();
        $old = $this->tokenInLastMail();

        // right after the first message: refused (no second message for a double click)
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/resend-invitation")->assertStatus(429)->assertJsonPath('reason', 'throttled');
        $this->assertSame(1, $this->mails());

        $this->travel(2)->minutes();
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/resend-invitation")->assertOk();
        $this->assertSame(2, $this->mails());
        $new = $this->tokenInLastMail();
        $this->assertNotSame($old, $new);

        $this->accept($old)->assertStatus(410)->assertJsonPath('reason', 'invalid');   // replaced
        $this->accept($new)->assertOk();

        $this->travel(2)->minutes();
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/resend-invitation")->assertStatus(409)->assertJsonPath('reason', 'already_completed');
        $this->assertSame(2, $this->mails());
    }

    public function test_an_expired_invitation_can_be_sent_again_and_then_works(): void
    {
        $actor = $this->activator();
        $a = $this->unlinked();
        $this->invite($a, $actor)->assertOk();
        $expired = $this->tokenInLastMail();
        $this->travel(config('ambassadors.invitation_ttl_hours') + 1)->hours();

        $this->accept($expired)->assertStatus(410);
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/resend-invitation")->assertOk();
        $this->accept($this->tokenInLastMail())->assertOk();
    }

    public function test_resending_requires_the_permission_and_an_existing_invitation(): void
    {
        $a = $this->unlinked();
        $this->as($this->activator())->postJson("/api/admin/ambassador-applications/{$a->id}/resend-invitation")->assertStatus(409)->assertJsonPath('reason', 'no_invitation');
        $this->invite($a)->assertOk();
        $this->as($this->user('hr_manager'))->postJson("/api/admin/ambassador-applications/{$a->id}/resend-invitation")->assertForbidden();
    }

    // ═══ The existing link / activation rules around it ══════════════════════

    public function test_while_the_invitation_is_open_the_account_cannot_be_linked_elsewhere_or_activated_by_hand(): void
    {
        $actor = $this->activator('admin');
        $a = $this->unlinked();
        $this->invite($a, $actor)->assertOk();
        $other = $this->user('student', ['email' => 'someone.else@example.test']);

        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/link-account", ['user_id' => $other->id, 'confirm_ownership' => true])
            ->assertStatus(409)->assertJsonPath('reason', 'invitation_pending');
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account", ['confirm_ownership' => true])
            ->assertStatus(409)->assertJsonPath('reason', 'invitation_pending');

        $panel = $this->as($actor)->getJson("/api/admin/ambassador-applications/{$a->id}")->assertOk()->json('data.activation');
        $this->assertSame('pending_invitation', $panel['state']);
        $this->assertFalse($panel['can_link']);
        $this->assertFalse($panel['can_activate']);
        $this->assertContains('invitation_pending', $panel['blockers']);
        $this->assertSame('open', $panel['invitation']['state']);
        $this->assertSame($actor->name, $panel['invitation']['created_by']);
        $this->assertFalse($panel['can_invite']);

        // the list says the same without a query per row
        $row = collect($this->as($actor)->getJson('/api/admin/ambassador-applications')->assertOk()->json('data'))->firstWhere('id', $a->id);
        $this->assertSame('pending_invitation', $row['ambassador_account_state']);
    }

    public function test_the_details_show_the_message_state_from_the_email_log(): void
    {
        $actor = $this->activator();
        $a = $this->unlinked();
        $this->invite($a, $actor)->assertOk();
        $log = NotificationLog::query()->where('type', 'ambassador_account_invitation')->firstOrFail();

        $get = fn () => $this->as($actor)->getJson("/api/admin/ambassador-applications/{$a->id}")->json('data.activation.invitation');
        $this->assertSame('pending', $get()['email']['status']);
        $log->update(['status' => 'sent']);
        $this->assertSame('sent', $get()['email']['status']);
        $log->update(['status' => 'failed', 'error_message' => 'SMTP rejected']);
        $this->assertSame('failed', $get()['email']['status']);
        $this->assertSame('SMTP rejected', $get()['email']['error']);
    }

    // ═══ «إرسال رسالة توثيق البريد» ═══════════════════════════════════════════

    private function verifyOne(AmbassadorApplication $a, ?User $by = null)
    {
        return $this->as($by ?? $this->activator())->postJson("/api/admin/ambassador-applications/{$a->id}/send-email-verification");
    }

    public function test_sending_a_verification_changes_neither_the_role_nor_the_profile_and_records_who_sent_it(): void
    {
        $actor = $this->activator();
        [$a, $user] = $this->linked(['email_verified_at' => null]);

        $this->verifyOne($a, $actor)->assertOk();

        $this->assertSame(1, $this->mails('email_verification'));
        $log = NotificationLog::query()->where('type', 'email_verification')->firstOrFail();
        $this->assertSame($user->email, $log->recipient);
        $this->assertSame($actor->id, (int) $log->triggered_by_user_id);
        $this->assertSame('student', $user->fresh()->role, 'the role is untouched');
        $this->assertNull($a->fresh()->account_activated_at, 'the profile is not activated');
        $this->assertSame(1, AuditLog::query()->where('action', 'ambassador.verification_sent')->count());

        $panel = $this->as($actor)->getJson("/api/admin/ambassador-applications/{$a->id}")->json('data.activation.verification');
        $this->assertSame('pending', $panel['last']['status']);
        $this->assertSame($actor->name, $panel['last']['by']);
        $this->assertFalse($panel['can_send'], 'a message was just sent');
        $this->assertSame('recently_sent', $panel['reason']);
    }

    public function test_pressing_again_does_not_send_a_second_verification(): void
    {
        [$a] = $this->linked(['email_verified_at' => null]);

        $this->verifyOne($a)->assertOk();
        $this->verifyOne($a)->assertStatus(409)->assertJsonPath('reason', 'recently_sent');
        $this->verifyOne($a, $this->activator('admin'))->assertStatus(409)->assertJsonPath('reason', 'recently_sent');

        $this->assertSame(1, $this->mails('email_verification'));
    }

    public function test_verified_inactive_unlinked_invited_paused_and_privileged_accounts_are_not_sent_to(): void
    {
        [$verified] = $this->linked();
        [$inactive] = $this->linked(['email_verified_at' => null, 'is_active' => false]);
        $unlinked = $this->unlinked();
        [$paused] = $this->linked(['email_verified_at' => null], ['ambassador_status' => 'paused']);
        $invited = $this->unlinked();
        $this->invite($invited)->assertOk();
        [$privileged] = $this->linked(['email_verified_at' => null, 'role' => 'super_admin']);

        $expect = [
            [$verified, 'already_verified'], [$inactive, 'account_inactive'], [$unlinked, 'no_account'], [$paused, 'ambassador_not_active'],
            [$invited, 'invitation_pending'],
        ];
        foreach ($expect as [$app, $reason]) {
            $this->verifyOne($app)->assertStatus(409)->assertJsonPath('reason', $reason);
        }
        $this->verifyOne($privileged)->assertStatus(409)->assertJsonPath('reason', 'forbidden_target');   // not a super admin actor

        $this->assertSame(0, $this->mails('email_verification'));
    }

    public function test_a_record_nobody_is_linked_to_can_send_verification_to_the_one_account_that_uses_its_email_without_linking_it(): void
    {
        $actor = $this->activator();
        $existing = $this->user('student', ['email' => 'only.one@example.test', 'email_verified_at' => null]);
        $a = $this->unlinked(['email' => 'Only.One@example.test']);

        $panel = $this->as($actor)->getJson("/api/admin/ambassador-applications/{$a->id}")->json('data.activation');
        $this->assertTrue($panel['verification']['can_send']);
        $this->assertFalse($panel['can_invite'], 'an account exists: nothing is created');

        $this->verifyOne($a, $actor)->assertOk();

        $this->assertSame(1, $this->mails('email_verification'));
        $this->assertSame($existing->email, NotificationLog::query()->where('type', 'email_verification')->value('recipient'));
        $this->assertNull($a->fresh()->user_id, 'sending links nothing');
        $this->assertSame('student', $existing->fresh()->role);
    }

    public function test_two_matching_accounts_are_ambiguous_and_a_verified_match_needs_nothing(): void
    {
        $this->user('student', ['email' => 'amb1@example.test', 'email_verified_at' => null]);
        $this->user('student', ['email' => 'AMB1@example.test', 'email_verified_at' => null]);
        $ambiguous = $this->unlinked(['email' => 'amb1@example.test']);
        $this->user('student', ['email' => 'done@example.test']);
        $verified = $this->unlinked(['email' => 'done@example.test']);

        $this->verifyOne($ambiguous)->assertStatus(409)->assertJsonPath('reason', 'ambiguous_match');
        $this->verifyOne($verified)->assertStatus(409)->assertJsonPath('reason', 'already_verified');
        $this->assertSame(0, $this->mails('email_verification'));
    }

    public function test_a_held_back_verification_setting_is_reported(): void
    {
        [$a] = $this->linked(['email_verified_at' => null]);
        \App\Models\EmailSetting::query()->updateOrCreate(['key' => 'email_verification'], ['enabled' => true, 'paused' => true]);

        $this->verifyOne($a)->assertStatus(409)->assertJsonPath('reason', 'disabled');
        $this->assertSame(0, $this->mails('email_verification'));
    }

    public function test_after_the_owner_verifies_the_existing_link_and_activation_rules_continue(): void
    {
        $actor = $this->activator('admin');
        [$a, $user] = $this->linked(['email_verified_at' => null]);

        // unverified: activation is blocked
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account", ['confirm_ownership' => true])->assertStatus(422)->assertJsonPath('reason', 'email_unverified');

        $this->verifyOne($a, $actor)->assertOk();
        // the owner follows the signed link from the message
        $url = URL::temporarySignedRoute('email.verify', now()->addDay(), ['id' => $user->id, 'hash' => \App\Services\EmailVerificationService::hashFor($user)]);
        $this->app['auth']->forgetGuards();
        $this->getJson($url)->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);

        // ownership of the account is still the admin's to confirm (the application was not submitted from inside it)
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account")->assertStatus(409)->assertJsonPath('reason', 'needs_ownership_confirmation');
        $this->as($actor)->postJson("/api/admin/ambassador-applications/{$a->id}/activate-account", ['confirm_ownership' => true])->assertOk();
        $this->assertSame('ambassador', $user->fresh()->role);
    }

    // ── Bulk ─────────────────────────────────────────────────────────────────

    /** A selection with every kind of record: 3 eligible, and one of each excluded reason. @return array{ids: int[], eligible: int[]} */
    private function selection(): array
    {
        [$e1] = $this->linked(['email_verified_at' => null]);
        [$e2] = $this->linked(['email_verified_at' => null]);
        [$e3] = $this->linked(['email_verified_at' => null]);
        [$verified] = $this->linked();
        [$inactive] = $this->linked(['email_verified_at' => null, 'is_active' => false]);
        $unlinked = $this->unlinked();
        $invited = $this->unlinked();
        $this->invite($invited)->assertOk();

        return [
            'ids' => [$e1->id, $verified->id, $e2->id, $inactive->id, $unlinked->id, $e3->id, $invited->id, 999999],
            'eligible' => [$e1->id, $e2->id, $e3->id],
        ];
    }

    private function batch(array $ids, string $mode, ?string $requestId = null, ?User $by = null)
    {
        return $this->as($by ?? $this->activator())->postJson('/api/admin/ambassador-applications/verification-batch', array_filter([
            'mode' => $mode, 'ids' => $ids, 'request_id' => $requestId,
        ], fn ($v) => $v !== null));
    }

    public function test_the_preview_counts_who_is_eligible_and_why_the_others_are_excluded_and_sends_nothing(): void
    {
        $s = $this->selection();
        $mailsBefore = $this->mails();

        $d = $this->batch($s['ids'], 'preview')->assertOk()->json('data');

        $this->assertSame(8, $d['total']);
        $this->assertSame(3, $d['eligible']);
        $this->assertSame(5, $d['excluded']);
        $this->assertEqualsCanonicalizing($s['eligible'], $d['eligible_ids']);
        $this->assertSame(['already_verified' => 1, 'account_inactive' => 1, 'no_account' => 1, 'invitation_pending' => 1, 'not_found' => 1], $d['by_reason']);
        foreach ($d['excluded_items'] as $item) {
            $this->assertNotSame('', $item['label']);
        }
        $this->assertSame($mailsBefore, $this->mails(), 'a preview sends nothing');
        $this->assertSame(0, $this->mails('email_verification'));
    }

    public function test_the_bulk_send_mails_only_the_eligible_changes_nothing_else_and_a_replay_sends_nothing_new(): void
    {
        $s = $this->selection();
        $requestId = (string) Str::uuid();
        $actor = $this->activator();

        $first = $this->batch($s['ids'], 'send', $requestId, $actor)->assertOk()->json('data');
        $this->assertSame(3, $first['sent']);
        $this->assertSame(5, $first['excluded']);
        $this->assertFalse($first['replayed']);
        $this->assertSame(3, $this->mails('email_verification'));
        $this->assertEqualsCanonicalizing($s['eligible'], collect($first['results'])->where('sent', true)->pluck('id')->all());

        foreach ($s['eligible'] as $id) {
            $a = AmbassadorApplication::query()->find($id);
            $this->assertSame('student', $a->user->role, 'no role change');
            $this->assertNull($a->account_activated_at, 'no activation');
        }

        // the SAME request again (a double click, a retry): nothing new, the remembered answer
        $again = $this->batch($s['ids'], 'send', $requestId, $actor)->assertOk()->json('data');
        $this->assertTrue($again['replayed']);
        $this->assertSame(3, $again['sent']);
        $this->assertSame(3, $this->mails('email_verification'));

        // a NEW request for the same people: they were just mailed, so none is eligible and nothing is sent
        $other = $this->batch($s['ids'], 'send', (string) Str::uuid(), $actor)->assertOk()->json('data');
        $this->assertSame(0, $other['sent']);
        $this->assertSame(3, $this->mails('email_verification'));
        foreach ($s['eligible'] as $id) {
            $this->assertSame('recently_sent', collect($other['results'])->firstWhere('id', $id)['reason']);
        }

        // the replay was not a second batch: two real ones are on record, each with who ran it
        $this->assertSame(2, AuditLog::query()->where('action', 'ambassador.verification_batch')->count());
        $this->assertSame(3, AuditLog::query()->where('action', 'ambassador.verification_sent')->count());
    }

    public function test_the_bulk_send_decides_again_at_send_time(): void
    {
        [$a1] = $this->linked(['email_verified_at' => null]);
        [$a2, $u2] = $this->linked(['email_verified_at' => null]);

        $preview = $this->batch([$a1->id, $a2->id], 'preview')->assertOk()->json('data');
        $this->assertSame(2, $preview['eligible']);

        $u2->forceFill(['email_verified_at' => now()])->save();   // verified between the preview and the send

        $sent = $this->batch([$a1->id, $a2->id], 'send', (string) Str::uuid())->assertOk()->json('data');
        $this->assertSame(1, $sent['sent']);
        $this->assertSame('already_verified', collect($sent['results'])->firstWhere('id', $a2->id)['reason']);
    }

    public function test_the_bulk_endpoint_needs_the_permission_a_request_id_and_a_bounded_selection(): void
    {
        [$a] = $this->linked(['email_verified_at' => null]);

        $this->batch([$a->id], 'send', (string) Str::uuid(), $this->user('hr_manager'))->assertForbidden();
        $this->batch([$a->id], 'send')->assertStatus(422);                                   // no request_id
        $this->batch([$a->id], 'send', 'short')->assertStatus(422);
        $this->batch([], 'preview')->assertStatus(422);
        $this->batch(range(1, config('ambassadors.verification_batch_max') + 1), 'preview')->assertStatus(422);
        $this->as($this->activator())->postJson('/api/admin/ambassador-applications/verification-batch', ['mode' => 'nope', 'ids' => [$a->id]])->assertStatus(422);
        $this->assertSame(0, $this->mails('email_verification'));
    }

    // ═══ Registry ════════════════════════════════════════════════════════════

    // ═══ 5. Cancelling, releasing and stale invitations ══════════════════════

    public function test_cancelling_revokes_the_link_deletes_the_never_used_account_and_frees_the_record(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        $token = $this->tokenInLastMail();
        $userId = (int) User::query()->where('email', $a->email)->value('id');

        $this->as($this->activator())->postJson("/api/admin/ambassador-applications/{$a->id}/cancel-invitation")
            ->assertOk()->assertJsonPath('data.account_deleted', true);

        $this->assertNull(User::withTrashed()->find($userId), 'the account nobody ever used does not keep the email');
        $this->assertNull($a->fresh()->user_id);
        $this->assertNull($a->fresh()->acceptance_email_kind);
        $this->accept($token)->assertStatus(410);
        $this->assertTrue(AuditLog::query()->where('action', 'ambassador.invitation_cancelled')->exists());

        // the record can be invited again, with the SAME email
        $this->invite($a)->assertOk()->assertJsonPath('data.already', false);
        $this->assertSame(1, User::query()->where('email', $a->email)->count());
    }

    public function test_cancelling_needs_the_permission_an_open_invitation_and_never_touches_a_completed_one(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        $this->as($this->user('hr_manager'))->postJson("/api/admin/ambassador-applications/{$a->id}/cancel-invitation")->assertForbidden();
        $this->assertSame(1, AmbassadorAccountInvitation::query()->whereNull('revoked_at')->count());

        $this->accept($this->tokenInLastMail())->assertOk();
        $this->as($this->activator())->postJson("/api/admin/ambassador-applications/{$a->id}/cancel-invitation")
            ->assertStatus(409)->assertJsonPath('reason', 'already_completed');
        $this->assertTrue((bool) User::query()->where('email', $a->email)->value('is_active'));

        [$linked] = $this->linked();   // linked by hand: there is no invitation to cancel
        $this->as($this->activator())->postJson("/api/admin/ambassador-applications/{$linked->id}/cancel-invitation")
            ->assertStatus(409)->assertJsonPath('reason', 'no_invitation');
        $this->assertNotNull($linked->fresh()->user_id);
    }

    public function test_an_account_that_was_used_is_kept_when_the_invitation_is_cancelled(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        User::query()->where('email', $a->email)->update(['last_login_at' => now()]);

        $this->as($this->activator())->postJson("/api/admin/ambassador-applications/{$a->id}/cancel-invitation")
            ->assertOk()->assertJsonPath('data.account_deleted', false);

        $this->assertNotNull(User::query()->where('email', $a->email)->first(), 'an account with a sign-in history is never deleted');
        $this->assertNull($a->fresh()->user_id);
    }

    public function test_deleting_the_record_does_not_leave_an_unused_account_holding_the_email(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();

        $this->as($this->user('super_admin'))->deleteJson("/api/admin/ambassador-applications/{$a->id}")->assertOk();

        $this->assertSame(0, User::withTrashed()->where('email', $a->email)->count());
        $this->assertSame(0, AmbassadorAccountInvitation::query()->whereNull('revoked_at')->whereNull('used_at')->count());
    }

    public function test_a_deleted_invited_account_no_longer_blocks_the_record(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        User::query()->where('email', $a->email)->first()->delete();   // someone removed it from the users page

        $this->assertFalse(\App\Services\AmbassadorInvitationService::hasOpenInvitation($a->fresh()), 'a link for an account that is gone is not an open invitation');
    }

    public function test_completing_is_refused_when_the_account_was_activated_by_hand_meanwhile(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        $token = $this->tokenInLastMail();
        User::query()->where('email', $a->email)->update(['is_active' => true]);

        $this->accept($token)->assertStatus(410)->assertJsonPath('reason', 'invalid');
        $this->assertNull($a->fresh()->account_activated_at);
    }

    public function test_the_stored_kind_fits_its_column_and_the_message_states_the_validity_this_link_really_has(): void
    {
        config(['ambassadors.invitation_ttl_hours' => 5]);
        $a = $this->unlinked();
        $this->invite($a)->assertOk();

        $this->assertSame('invitation', $a->fresh()->acceptance_email_kind);
        $this->assertLessThanOrEqual(24, strlen((string) $a->fresh()->acceptance_email_kind), 'the column is varchar(24); SQLite would not notice an overflow');
        $html = Queue::pushed(SendLoggedEmailJob::class)->last()->mailable->render();
        $this->assertStringContainsString('5 ساعات', $html);
    }

    public function test_the_batch_result_names_only_accepted_ambassadors(): void
    {
        $never = $this->unlinked(['ambassador_status' => 'paused']);
        $d = $this->as($this->activator())->postJson('/api/admin/ambassador-applications/verification-batch', ['mode' => 'preview', 'ids' => [$never->id]])
            ->assertOk()->json('data');

        $this->assertSame('ambassador_not_active', $d['excluded_items'][0]['reason']);
        $this->assertNull($d['excluded_items'][0]['name'], 'the id of someone who is not an active ambassador reveals nothing about them');
    }

    public function test_only_who_manages_accounts_sees_who_sent_the_invitation(): void
    {
        $a = $this->unlinked();
        $this->invite($a)->assertOk();
        $svc = app(\App\Services\AmbassadorInvitationService::class);

        $this->assertNotNull($svc->panel($a->fresh(), $this->user('super_admin'))['created_by']);
        $this->assertNull($svc->panel($a->fresh(), $this->user('student'))['created_by']);
    }

    public function test_the_public_invitation_routes_are_exempt_from_csrf_like_the_other_unauthenticated_posts(): void
    {
        $this->assertContains('api/ambassador-invitations/inspect', \App\Support\PublicIntakePaths::CSRF_EXEMPT);
        $this->assertContains('api/ambassador-invitations/accept', \App\Support\PublicIntakePaths::CSRF_EXEMPT);
    }

    public function test_the_invitation_is_a_known_mandatory_email_type(): void
    {
        $this->assertTrue(\App\Support\EmailNotificationTypes::isMandatory('ambassador_account_invitation'));
    }
}
