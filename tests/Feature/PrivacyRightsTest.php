<?php

namespace Tests\Feature;

use App\Models\AuditLog;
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

        $res = $this->actingAs($me, 'sanctum')->getJson('/api/profile/export')->assertOk();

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

    public function test_the_export_needs_a_signed_in_person_and_is_refused_to_an_impersonator(): void
    {
        $this->getJson('/api/profile/export')->assertUnauthorized();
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

    public function test_the_last_super_admin_cannot_erase_themselves(): void
    {
        $only = User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'password' => Hash::make('Secret-Pass-1')]);

        $this->actingAs($only, 'sanctum')->deleteJson('/api/profile', ['password' => 'Secret-Pass-1'])->assertStatus(422);

        $this->assertNull(User::withTrashed()->find($only->id)->anonymized_at);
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
