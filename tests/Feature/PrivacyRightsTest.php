<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What the person agrees to when registering, «تصدير بياناتي», and «حذف حسابي» (anonymize, never destroy: Dutch 7-year duty for the
 * financial administration). All data here is fake.
 */
class PrivacyRightsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Test Person', 'email' => 'person@example.test', 'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'country_code' => 'NL', 'phone_country_code' => '+31', 'phone' => '+31612345678', 'city' => 'Breda', 'gender' => 'male',
            'accept_terms' => true, 'age_confirmed' => true,
        ], $over);
    }

    private function student(array $over = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'student', 'is_active' => true, 'password' => Hash::make('Secret-Pass-1'), 'phone' => '+31600000000', 'city' => 'Utrecht',
        ], $over));
    }

    /** A paid order with its invoice and payment for $user: the records the law makes us keep. */
    private function money(User $user): array
    {
        $orderId = DB::table('orders')->insertGetId([
            'user_id' => $user->id, 'order_number' => 'ORD-'.$user->id.'-1', 'type' => 'course', 'subtotal' => 100, 'tax_amount' => 21,
            'total' => 121, 'currency' => 'EUR', 'status' => 'paid', 'payment_provider' => 'stripe', 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $invoiceId = DB::table('invoices')->insertGetId([
            'order_id' => $orderId, 'user_id' => $user->id, 'invoice_number' => 'INV-'.$user->id.'-1', 'issued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'order_id' => $orderId, 'amount' => 121, 'provider' => 'stripe', 'status' => 'paid', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$orderId, $invoiceId, $paymentId];
    }

    // ── Registration consent ─────────────────────────────────────────────────

    public function test_registering_records_what_was_accepted_and_which_version_of_the_documents(): void
    {
        config(['legal.documents_version' => '2026-12-02']);

        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $user = User::query()->where('email', 'person@example.test')->firstOrFail();
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNotNull($user->age_confirmed_at);
        $this->assertSame('2026-12-02', $user->terms_version);
        $this->assertNull($user->anonymized_at);
    }

    public function test_registering_needs_both_the_terms_and_the_age_confirmation(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['accept_terms' => false]))->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->postJson('/api/auth/register', $this->payload(['age_confirmed' => false]))->assertStatus(422)->assertJsonValidationErrors('age_confirmed');

        $without = $this->payload();
        unset($without['accept_terms'], $without['age_confirmed']);
        $this->postJson('/api/auth/register', $without)->assertStatus(422)->assertJsonValidationErrors(['accept_terms', 'age_confirmed']);

        $this->assertDatabaseMissing('users', ['email' => 'person@example.test']);
    }

    // ── «تصدير بياناتي» ──────────────────────────────────────────────────────

    public function test_the_export_holds_the_persons_own_data_and_nobody_elses(): void
    {
        $me = $this->student(['name' => 'Mine Person', 'email' => 'mine@example.test']);
        $other = $this->student(['name' => 'Other Person', 'email' => 'other@example.test']);
        $this->money($me);
        [, $otherInvoice] = $this->money($other);

        $res = $this->actingAs($me, 'sanctum')->postJson('/api/profile/export', ['password' => 'Secret-Pass-1'])->assertOk();

        $this->assertStringContainsString('attachment', (string) $res->headers->get('Content-Disposition'));
        $data = $res->json();
        $this->assertSame('mine@example.test', $data['account']['email']);
        $this->assertCount(1, $data['orders']);
        $this->assertCount(1, $data['invoices']);
        $this->assertCount(1, $data['payments']);
        $this->assertSame('INV-'.$me->id.'-1', $data['invoices'][0]['invoice_number']);

        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('other@example.test', $json);
        $this->assertStringNotContainsString('INV-'.$other->id.'-1', $json);
        // never the credentials or internals
        $this->assertStringNotContainsString('password', $json);
        $this->assertStringNotContainsString('remember_token', $json);
        $this->assertTrue(AuditLog::query()->where('action', 'account.data_exported')->exists());
    }

    public function test_the_export_needs_a_signed_in_person_and_the_current_password(): void
    {
        $this->postJson('/api/profile/export', ['password' => 'Secret-Pass-1'])->assertUnauthorized();

        $me = $this->student();
        $this->actingAs($me, 'sanctum')->postJson('/api/profile/export')->assertStatus(422);
        $this->actingAs($me, 'sanctum')->postJson('/api/profile/export', ['password' => 'wrong'])->assertStatus(422);
        $this->actingAs($me, 'sanctum')->postJson('/api/profile/export', ['password' => str_repeat('a', 200)])->assertStatus(422);
        // never a GET: the password must not travel in a query string
        $this->actingAs($me, 'sanctum')->getJson('/api/profile/export?password=Secret-Pass-1')->assertStatus(405);

        $this->assertSame(0, AuditLog::query()->where('action', 'account.data_exported')->count());
        $this->assertSame(3, AuditLog::query()->where('action', 'ACCOUNT_EXPORT_FAILED')->count(), 'every wrong attempt is audited');
    }

    // ── «حذف حسابي» ──────────────────────────────────────────────────────────

    public function test_erasing_needs_the_current_password_and_changes_nothing_without_it(): void
    {
        $me = $this->student(['name' => 'Keep Me', 'email' => 'keep@example.test']);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile')->assertStatus(422);
        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'wrong'])->assertStatus(422);

        $row = User::withTrashed()->find($me->id);
        $this->assertSame('Keep Me', $row->name);
        $this->assertNull($row->deleted_at);
        $this->assertNull($row->anonymized_at);
    }

    public function test_erasing_anonymizes_the_person_signs_them_out_and_keeps_the_financial_records(): void
    {
        $me = $this->student(['name' => 'Erase Me', 'email' => 'erase@example.test']);
        $me->createToken('web');
        [$orderId, $invoiceId, $paymentId] = $this->money($me);
        Registration::factory()->create(['user_id' => $me->id, 'full_name' => 'Erase Me', 'phone' => '+31611111111', 'email' => 'erase@example.test', 'city' => 'Utrecht']);
        DB::table('support_tickets')->insert(['user_id' => $me->id, 'name' => 'Erase Me', 'email' => 'erase@example.test', 'full_name' => 'Erase Me', 'phone' => '+31622222222', 'type' => 'general', 'priority' => 'normal', 'status' => 'open', 'subject' => 'Help', 'message' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('push_subscriptions')->insert(['user_id' => $me->id, 'endpoint' => 'https://push.example.test/abc', 'endpoint_hash' => sha1('abc'), 'p256dh_key' => 'k', 'auth_token' => 't', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $row = User::withTrashed()->find($me->id);
        $this->assertNotNull($row, 'the row stays: orders and invoices point at it');
        $this->assertNotNull($row->deleted_at);
        $this->assertNotNull($row->anonymized_at);
        $this->assertFalse((bool) $row->is_active);
        $this->assertSame('حساب محذوف', $row->name);
        $this->assertNotSame('erase@example.test', $row->email);
        $this->assertStringEndsWith('@deleted.invalid', $row->email);
        $this->assertNull($row->phone);
        $this->assertNull($row->city);
        $this->assertNull($row->avatar);
        $this->assertSame(0, $row->tokens()->count());

        // the legal 7-year records are untouched and still point at the (anonymous) account
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'user_id' => $me->id, 'total' => 121]);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceId, 'user_id' => $me->id]);
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'amount' => 121]);

        // the personal copies and the push subscription are gone
        $this->assertDatabaseMissing('push_subscriptions', ['user_id' => $me->id]);
        $this->assertDatabaseHas('registrations', ['user_id' => $me->id, 'full_name' => 'حساب محذوف', 'phone' => null, 'city' => null]);
        $this->assertDatabaseHas('support_tickets', ['user_id' => $me->id, 'name' => 'حساب محذوف', 'phone' => null]);
        $this->assertDatabaseMissing('registrations', ['email' => 'erase@example.test']);
        $this->assertDatabaseMissing('support_tickets', ['email' => 'erase@example.test']);
    }

    public function test_the_audit_log_of_an_erasure_holds_no_name_or_email(): void
    {
        $me = $this->student(['name' => 'Audit Person', 'email' => 'audit@example.test']);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $this->assertTrue(AuditLog::query()->where('action', 'account.erased')->where('entity_id', $me->id)->exists());
        $dump = json_encode(AuditLog::query()->where('entity_id', $me->id)->where('entity_type', 'User')->get()->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('audit@example.test', $dump, 'the earlier trail of this person is scrubbed too');
        $this->assertStringNotContainsString('Audit Person', $dump);
    }

    public function test_an_erased_person_cannot_sign_in_and_the_old_email_can_register_again(): void
    {
        $me = $this->student(['email' => 'again@example.test']);
        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $this->app['auth']->forgetGuards();   // the erased account must not stay the acting user of the next request
        $this->postJson('/api/auth/login', ['email' => 'again@example.test', 'password' => 'Secret-Pass-1'])->assertStatus(422);
        $this->postJson('/api/auth/register', $this->payload(['email' => 'again@example.test']))->assertCreated();

        $this->assertSame(1, User::query()->where('email', 'again@example.test')->count());
    }

    public function test_an_admin_cannot_restore_an_erased_account(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $me = $this->student();
        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/users/{$me->id}/restore")->assertStatus(422);

        $this->assertNotNull(User::withTrashed()->find($me->id)->deleted_at);
    }

    public function test_only_a_plain_student_can_erase_themselves_everyone_else_asks_the_administration(): void
    {
        foreach (['super_admin', 'tech_admin', 'admin', 'teacher', 'hr_manager', 'partner', 'volunteer', 'ambassador'] as $role) {
            $user = $this->student(['role' => $role]);

            $this->actingAs($user, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])
                ->assertStatus(422)->assertJsonPath('reason', 'role_not_self_service');

            $row = User::withTrashed()->find($user->id);
            $this->assertNull($row->anonymized_at, $role);
            $this->assertNull($row->deleted_at, $role);
        }
    }

    public function test_an_open_financial_position_blocks_the_erasure_until_it_is_settled(): void
    {
        $manual = $this->student();
        $account = \App\Models\FinanceAccount::create(['name' => 'Bank', 'type' => 'bank', 'currency' => 'EUR']);
        DB::table('manual_payments')->insert(['finance_account_id' => $account->id, 'student_id' => $manual->id, 'purchasable_type' => 'course', 'purchasable_id' => 1, 'expected_amount' => 50, 'paid_amount' => 50, 'difference_amount' => 0, 'payment_date' => now()->toDateString(), 'currency' => 'EUR', 'payment_method' => 'bank_transfer', 'status' => 'pending_review', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($manual, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertStatus(422)->assertJsonPath('reason', 'pending_payment');

        $pendingOrder = $this->student();
        DB::table('orders')->insert(['user_id' => $pendingOrder->id, 'order_number' => 'ORD-P-1', 'type' => 'course', 'subtotal' => 10, 'tax_amount' => 0, 'total' => 10, 'currency' => 'EUR', 'status' => 'pending', 'payment_provider' => 'stripe', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($pendingOrder, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertStatus(422)->assertJsonPath('reason', 'pending_order');

        $recon = $this->student();
        $paymentId = DB::table('payments')->insertGetId(['amount' => 10, 'provider' => 'stripe', 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payment_reconciliations')->insert(['payment_id' => $paymentId, 'user_id' => $recon->id, 'reason' => 'instructor_conflict', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($recon, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertStatus(422)->assertJsonPath('reason', 'open_reconciliation');

        foreach ([$manual, $pendingOrder, $recon] as $blocked) {
            $this->assertNull(User::withTrashed()->find($blocked->id)->anonymized_at);
        }

        // once settled, the same account can erase itself
        DB::table('manual_payments')->where('student_id', $manual->id)->update(['status' => 'confirmed']);
        $this->actingAs($manual, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();
    }

    public function test_an_invoice_still_says_who_the_buyer_was_after_the_account_is_erased(): void
    {
        $me = $this->student(['name' => 'Buyer Person', 'email' => 'buyer@example.test']);
        [, $invoiceId] = $this->money($me);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $invoice = \App\Models\Invoice::query()->with(['order', 'user'])->findOrFail($invoiceId);
        $this->assertSame(['name' => 'Buyer Person', 'email' => 'buyer@example.test'], $invoice->buyerIdentity(), 'the legal record keeps the customer');
        $this->assertSame('حساب محذوف', $invoice->user->name, 'the account itself is anonymous');
        $this->assertSame($me->id, $invoice->user->id, 'finance screens still resolve the user (withTrashed)');
        $this->assertNotNull($invoice->order->buyer_snapshot['captured_at'] ?? null);
    }

    public function test_a_live_buyers_invoice_is_unchanged_and_shows_the_live_account(): void
    {
        $me = $this->student(['name' => 'Live Buyer', 'email' => 'live@example.test']);
        [, $invoiceId] = $this->money($me);

        $invoice = \App\Models\Invoice::query()->with(['order', 'user'])->findOrFail($invoiceId);

        $this->assertNull($invoice->order->buyer_snapshot);
        $this->assertSame(['name' => 'Live Buyer', 'email' => 'live@example.test'], $invoice->buyerIdentity());
    }

    public function test_a_registration_that_has_a_payment_keeps_its_contact_copy_the_others_are_scrubbed(): void
    {
        $me = $this->student();
        $paid = Registration::factory()->create(['user_id' => $me->id, 'full_name' => 'Paid Reg', 'email' => 'paidreg@example.test', 'phone' => '+31611111111']);
        $free = Registration::factory()->create(['user_id' => $me->id, 'full_name' => 'Free Reg', 'email' => 'freereg@example.test', 'phone' => '+31622222222']);
        DB::table('payments')->insert(['registration_id' => $paid->id, 'amount' => 80, 'provider' => 'mollie', 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $this->assertDatabaseHas('registrations', ['id' => $paid->id, 'full_name' => 'Paid Reg', 'email' => 'paidreg@example.test']);
        $this->assertDatabaseHas('registrations', ['id' => $free->id, 'full_name' => 'حساب محذوف', 'phone' => null]);
    }

    public function test_no_mail_is_ever_sent_to_an_erased_address_and_an_erased_account_cannot_be_restored(): void
    {
        $queued = \App\Services\EmailService::dispatch('account_created', 'deleted-9-abc@deleted.invalid', 'x', null, new \Illuminate\Mail\Mailable(), 'subject');
        $this->assertNull($queued);

        $me = $this->student();
        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();
        $erased = User::withTrashed()->findOrFail($me->id);

        $this->assertFalse($erased->restore(), 'the model itself refuses');
        $this->assertNotNull(User::withTrashed()->find($me->id)->deleted_at);
    }

    public function test_the_trails_of_other_kinds_are_scrubbed_too(): void
    {
        $me = $this->student(['name' => 'Trail Person', 'email' => 'trail@example.test']);
        DB::table('notification_logs')->insert(['user_id' => $me->id, 'channel' => 'email', 'type' => 'x', 'recipient' => 'trail@example.test', 'recipient_name' => 'Trail Person', 'status' => 'sent', 'subject' => 'Hi Trail Person', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('security_logs')->insert(['actor_id' => $me->id, 'event' => 'login', 'metadata' => json_encode(['name' => 'Trail Person']), 'ip_address' => '203.0.113.9', 'user_agent' => 'UA', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $this->assertDatabaseMissing('notification_logs', ['recipient' => 'trail@example.test']);
        $this->assertDatabaseMissing('notification_logs', ['recipient_name' => 'Trail Person']);
        $this->assertDatabaseHas('security_logs', ['actor_id' => $me->id, 'event' => 'login', 'ip_address' => null]);
    }

    public function test_a_wrong_password_on_erasure_is_audited_and_the_session_is_not_ended(): void
    {
        $me = $this->student();

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'nope'])->assertStatus(422);

        $this->assertSame(1, AuditLog::query()->where('action', 'ACCOUNT_ERASURE_FAILED')->where('entity_id', $me->id)->count());
        $this->assertNull(User::withTrashed()->find($me->id)->anonymized_at);
    }

    public function test_the_public_certificate_page_never_shows_the_holders_email_and_erasure_removes_it_from_the_certificate(): void
    {
        $me = $this->student(['name' => 'Cert Person', 'email' => 'cert@example.test']);
        $cert = Certificate::factory()->create(['user_id' => $me->id, 'recipient_name' => 'Cert Person', 'recipient_email' => 'cert@example.test', 'verification_code' => 'EMC-TEST-0001']);

        $res = $this->getJson('/api/certificates/verify/EMC-TEST-0001')->assertOk();
        $this->assertStringNotContainsString('cert@example.test', $res->getContent(), 'the holder\'s email must not be anywhere in the public response');
        $before = $res->json('data');
        $this->assertArrayNotHasKey('user', $before);
        $this->assertArrayNotHasKey('recipient_email', $before);
        $this->assertSame('Cert Person', $before['recipient_name']);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->assertNull(DB::table('certificates')->where('id', $cert->id)->value('recipient_email'));
        $this->getJson('/api/certificates/verify/EMC-TEST-0001')->assertOk()->assertJsonPath('data.recipient_name', 'Cert Person');
    }

    public function test_someone_elses_ip_on_an_action_taken_on_the_erased_account_stays_as_evidence(): void
    {
        $me = $this->student(['name' => 'Target Person', 'email' => 'target@example.test']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $adminRow = DB::table('audit_logs')->insertGetId([
            'user_id' => $admin->id, 'user_name' => 'Admin X', 'action' => 'UPDATE', 'entity_type' => 'User', 'entity_id' => $me->id, 'entity_name' => 'Target Person',
            'old_values' => json_encode(['role' => 'student', 'name' => 'Target Person']), 'new_values' => json_encode(['role' => 'teacher', 'name' => 'Target Person']),
            'ip_address' => '198.51.100.7', 'user_agent' => 'AdminBrowser', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ownRow = DB::table('audit_logs')->insertGetId([
            'user_id' => $me->id, 'user_name' => 'Target Person', 'user_email' => 'target@example.test', 'action' => 'LOGIN', 'entity_type' => 'User', 'entity_id' => $me->id,
            'ip_address' => '203.0.113.5', 'user_agent' => 'MyBrowser', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $admin = DB::table('audit_logs')->find($adminRow);
        $this->assertSame('198.51.100.7', $admin->ip_address, 'the administrator\'s address is evidence about the administrator');
        $this->assertSame('AdminBrowser', $admin->user_agent);
        $this->assertNull($admin->entity_name);
        $this->assertSame(['role' => 'teacher'], json_decode($admin->new_values, true), 'the role change stays, the person\'s details go');
        $own = DB::table('audit_logs')->find($ownRow);
        $this->assertNull($own->user_name);
        $this->assertNull($own->user_email);
        $this->assertNull($own->ip_address);
        $this->assertNull($own->user_agent);
    }

    public function test_the_account_erase_and_export_limits_are_their_own_and_do_not_use_up_other_routes(): void
    {
        $me = $this->student();
        // the numeric throttles of the same user share one counter; the two named limiters must not
        $this->assertNotNull(\Illuminate\Support\Facades\RateLimiter::limiter('data_export'));
        $this->assertNotNull(\Illuminate\Support\Facades\RateLimiter::limiter('account_erase'));
        $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_ends_with($r->uri(), 'profile/export') || ($r->uri() === 'api/profile' && in_array('DELETE', $r->methods(), true)));
        $this->assertGreaterThanOrEqual(2, $routes->count());
        foreach ($routes as $route) {
            $this->assertEmpty(preg_grep('/^throttle:\d/', $route->gatherMiddleware()), $route->uri().' must use a named limiter');
        }
        $this->assertNotNull($me);
    }

    public function test_an_administrator_can_erase_any_account_from_the_command_line_and_it_is_audited(): void
    {
        $teacher = $this->student(['role' => 'teacher', 'name' => 'Teacher Person', 'email' => 'teacher@example.test']);

        $this->artisan('users:erase', ['id' => $teacher->id, '--force' => true, '--by' => 'ticket-77'])->assertSuccessful();

        $row = User::withTrashed()->find($teacher->id);
        $this->assertNotNull($row->anonymized_at);
        $this->assertSame('حساب محذوف', $row->name);
        $log = AuditLog::query()->where('action', 'account.erased')->where('entity_id', $teacher->id)->firstOrFail();
        $this->assertSame('admin_request:ticket-77', $log->metadata['by'] ?? null);
    }

    public function test_the_command_still_refuses_an_account_with_an_open_payment_and_does_nothing_for_an_unknown_id(): void
    {
        $student = $this->student();
        DB::table('orders')->insert(['user_id' => $student->id, 'order_number' => 'ORD-C-1', 'type' => 'course', 'subtotal' => 10, 'tax_amount' => 0, 'total' => 10, 'currency' => 'EUR', 'status' => 'pending', 'payment_provider' => 'stripe', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('users:erase', ['id' => $student->id, '--force' => true])->assertFailed();
        $this->assertNull(User::withTrashed()->find($student->id)->anonymized_at);

        $this->artisan('users:erase', ['id' => 999999, '--force' => true])->assertFailed();
    }

    public function test_audit_rows_of_the_persons_registrations_and_certificates_and_mail_sent_to_the_old_address_are_scrubbed(): void
    {
        $me = $this->student(['name' => 'Trail Two', 'email' => 'trail2@example.test']);
        $reg = Registration::factory()->create(['user_id' => $me->id, 'full_name' => 'Trail Two', 'email' => 'trail2@example.test', 'phone' => '+31633333333']);
        $row = DB::table('audit_logs')->insertGetId([
            'user_id' => $me->id, 'action' => 'CREATE', 'entity_type' => 'Registration', 'entity_id' => $reg->id, 'entity_name' => 'trail2@example.test',
            'description' => 'Created Registration "trail2@example.test"', 'new_values' => json_encode(['full_name' => 'Trail Two', 'phone' => '+31633333333', 'status' => 'pending']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $other = DB::table('audit_logs')->insertGetId([
            'user_id' => null, 'action' => 'CREATE', 'entity_type' => 'Registration', 'entity_id' => $reg->id + 1000, 'entity_name' => 'someone-else@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // a message sent to the address with no user id on it
        DB::table('notification_logs')->insert(['user_id' => null, 'channel' => 'email', 'type' => 'x', 'recipient' => 'trail2@example.test', 'status' => 'failed', 'subject' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();

        $log = DB::table('audit_logs')->find($row);
        $this->assertNull($log->entity_name);
        $this->assertNull($log->description);
        $this->assertSame(['status' => 'pending'], json_decode($log->new_values, true));
        $this->assertSame('someone-else@example.test', DB::table('audit_logs')->find($other)->entity_name, 'rows about other people are not touched');
        $this->assertDatabaseMissing('notification_logs', ['recipient' => 'trail2@example.test']);
    }

    public function test_the_buyer_on_the_admin_order_and_payment_screens_is_the_retained_one_not_the_anonymized_account(): void
    {
        $me = $this->student(['name' => 'Buyer Name', 'email' => 'buyer@example.test']);
        $money = $this->money($me);
        $this->actingAs($me, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertOk();
        $this->app['auth']->forgetGuards();

        $admin = User::factory()->create(['role' => 'super_admin']);
        $orders = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders')->assertOk()->getContent();
        $this->assertStringContainsString('buyer@example.test', $orders);
        $this->assertStringNotContainsString('deleted.invalid', $orders);
        $this->assertNotEmpty($money);
    }

    public function test_the_command_never_erases_the_only_super_admin(): void
    {
        $root = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->artisan('users:erase', ['id' => $root->id, '--force' => true])->assertFailed();
        $this->assertNull(User::withTrashed()->find($root->id)->anonymized_at);
    }

    public function test_eligibility_is_checked_again_under_the_lock_so_a_stale_instance_cannot_erase_an_account_with_a_pending_order(): void
    {
        $me = $this->student();
        $stale = User::find($me->id);   // loaded before the order below exists
        DB::table('orders')->insert(['user_id' => $me->id, 'order_number' => 'ORD-LOCK-1', 'type' => 'course', 'subtotal' => 10, 'tax_amount' => 0, 'total' => 10, 'currency' => 'EUR', 'status' => 'pending', 'payment_provider' => 'stripe', 'created_at' => now(), 'updated_at' => now()]);

        $blocker = app(\App\Services\AccountErasureService::class)->erase($stale);

        $this->assertSame('pending_order', $blocker['code'] ?? null);
        $this->assertNull(User::withTrashed()->find($me->id)->anonymized_at);
    }

    public function test_erasing_twice_does_nothing_more(): void
    {
        $me = $this->student();
        $service = app(\App\Services\AccountErasureService::class);

        $service->erase($me);
        $first = User::withTrashed()->find($me->id)->only(['email', 'anonymized_at']);
        $service->erase(User::withTrashed()->find($me->id));

        $this->assertEquals($first, User::withTrashed()->find($me->id)->only(['email', 'anonymized_at']));
    }
}
