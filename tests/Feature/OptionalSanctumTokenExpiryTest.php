<?php

namespace Tests\Feature;

use App\Models\AmbassadorApplication;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * `optional.sanctum` lets a guest through but treats a valid bearer token as a sign-in. An EXPIRED token (the global
 * `sanctum.expiration`, or the token's own `expires_at`) must be no sign-in at all, exactly as Sanctum's own guard treats it on an
 * `auth:sanctum` route: the request carries on as a guest. Probed through the ambassador draft route, which records who is signed in.
 */
class OptionalSanctumTokenExpiryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(RoleSeeder::class);
    }

    private function draftAs(string $plainToken, string $email): ?int
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($plainToken)->postJson('/api/ambassador-applications/draft', [
            'draft_token' => 'tok-'.Str::random(20), 'full_name' => 'Noura Test', 'email' => $email, 'mobile_phone' => '+31612345678', 'nationality' => 'Yemeni',
            'gender' => 'female', 'country' => 'Yemen', 'city' => 'Sanaa', 'university_name' => 'Sanaa University',
            'motivation_why' => 'draft', 'contribution_what' => 'draft', 'expected_gain' => 'draft',
        ])->assertOk();

        return AmbassadorApplication::where('email', $email)->value('created_by');
    }

    public function test_a_valid_token_is_a_sign_in_and_an_expired_one_is_a_guest(): void
    {
        config(['sanctum.expiration' => 60]);
        $user = User::factory()->create(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()]);

        $fresh = $user->createToken('web')->plainTextToken;
        $this->assertSame($user->id, $this->draftAs($fresh, 'valid.token@example.test'));

        $old = $user->createToken('old');
        PersonalAccessToken::whereKey($old->accessToken->id)->update(['created_at' => now()->subMinutes(61)]);
        $this->assertNull($this->draftAs($old->plainTextToken, 'expired.global@example.test'), 'older than sanctum.expiration: a guest');
    }

    public function test_a_token_past_its_own_expires_at_is_a_guest(): void
    {
        config(['sanctum.expiration' => null]);
        $user = User::factory()->create(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()]);

        $expired = $user->createToken('short', ['*'], now()->subMinute())->plainTextToken;
        $this->assertNull($this->draftAs($expired, 'expired.own@example.test'));

        $live = $user->createToken('long', ['*'], now()->addHour())->plainTextToken;
        $this->assertSame($user->id, $this->draftAs($live, 'live.own@example.test'));
    }

    public function test_an_expired_token_browses_an_optional_route_as_a_guest_and_an_auth_route_still_refuses_it(): void
    {
        config(['sanctum.expiration' => 60]);
        $user = User::factory()->create(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()]);
        $old = $user->createToken('old');
        PersonalAccessToken::whereKey($old->accessToken->id)->update(['created_at' => now()->subMinutes(120)]);

        $this->app['auth']->forgetGuards();
        $this->withToken($old->plainTextToken)->getJson('/api/workshops')->assertOk();            // optional: carries on as a guest
        $this->app['auth']->forgetGuards();
        $this->withToken($old->plainTextToken)->getJson('/api/me')->assertUnauthorized();          // required: Sanctum itself refuses it
    }
}
