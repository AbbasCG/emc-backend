<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * «منطقتي الزمنية»: PUT /api/profile/timezone, and the timezone in the account payload (/auth/me, login, /profile).
 */
class ProfileTimezoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function user(string $role = 'student', array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    public function test_a_person_saves_their_own_timezone_and_it_counts_as_confirmed(): void
    {
        $user = $this->user();
        $this->assertNull($user->fresh()->timezone);
        $this->assertNull($user->fresh()->timezone_confirmed_at);
        Sanctum::actingAs($user);

        $r = $this->putJson('/api/profile/timezone', ['timezone' => 'Asia/Riyadh'])->assertOk();

        $r->assertJsonPath('success', true)->assertJsonPath('timezone', 'Asia/Riyadh');
        $this->assertNotNull($r->json('timezone_confirmed_at'));
        $fresh = $user->fresh();
        $this->assertSame('Asia/Riyadh', $fresh->timezone);
        $this->assertNotNull($fresh->timezone_confirmed_at);

        // changing it later moves the confirmation too
        $this->putJson('/api/profile/timezone', ['timezone' => 'Europe/Amsterdam'])->assertOk()->assertJsonPath('timezone', 'Europe/Amsterdam');
        $this->assertSame('Europe/Amsterdam', $user->fresh()->timezone);
    }

    public function test_every_role_can_set_it_and_only_their_own_row_changes(): void
    {
        $other = $this->user('student', ['timezone' => 'Africa/Cairo']);

        foreach (['student', 'instructor', 'volunteer', 'programs_manager', 'admin'] as $role) {
            $u = $this->user($role);
            Sanctum::actingAs($u);
            $this->putJson('/api/profile/timezone', ['timezone' => 'Asia/Dubai'])->assertOk();
            $this->assertSame('Asia/Dubai', $u->fresh()->timezone, $role);
        }
        $this->assertSame('Africa/Cairo', $other->fresh()->timezone);
    }

    public function test_a_timezone_that_is_not_a_real_iana_identifier_is_refused(): void
    {
        $user = $this->user('student', ['timezone' => 'Asia/Riyadh']);
        Sanctum::actingAs($user);

        foreach (['', 'Mars/Olympus', 'GMT+3', 'Riyadh', '<script>'] as $bad) {
            $this->putJson('/api/profile/timezone', ['timezone' => $bad])->assertStatus(422)->assertJsonValidationErrors(['timezone']);
        }
        $this->putJson('/api/profile/timezone', [])->assertStatus(422)->assertJsonValidationErrors(['timezone']);
        $this->putJson('/api/profile/timezone', ['timezone' => ['Asia/Riyadh']])->assertStatus(422)->assertJsonValidationErrors(['timezone']);

        $this->assertSame('Asia/Riyadh', $user->fresh()->timezone, 'a refused value changes nothing');
    }

    public function test_it_needs_a_login(): void
    {
        $this->putJson('/api/profile/timezone', ['timezone' => 'Asia/Riyadh'])->assertStatus(401);
    }

    public function test_the_account_payload_carries_the_timezone_in_me_login_and_profile(): void
    {
        $user = $this->user('student', ['password' => Hash::make('Str0ng-Pass-9')]);

        // never chosen: null and null (the SPA then asks)
        Sanctum::actingAs($user);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.timezone', null)->assertJsonPath('data.user.timezone_confirmed_at', null);

        $this->putJson('/api/profile/timezone', ['timezone' => 'Asia/Riyadh'])->assertOk();

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.timezone', 'Asia/Riyadh');
        $this->assertNotNull($this->getJson('/api/auth/me')->json('data.user.timezone_confirmed_at'));
        $this->getJson('/api/profile')->assertOk()->assertJsonPath('user.timezone', 'Asia/Riyadh');

        $this->app['auth']->forgetGuards();
        $login = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'Str0ng-Pass-9'])->assertOk();
        $login->assertJsonPath('data.user.timezone', 'Asia/Riyadh');
        $this->assertNotNull($login->json('data.user.timezone_confirmed_at'));
    }

    public function test_another_persons_timezone_is_not_exposed_in_lists(): void
    {
        $viewer = $this->user('admin');
        $this->user('student', ['timezone' => 'Asia/Riyadh']);
        Sanctum::actingAs($viewer);

        // the resource only carries the field for the account holder; a list row of somebody else has no `timezone` key
        $payload = (new \App\Http\Resources\UserResource(User::query()->where('role', 'student')->firstOrFail()))->resolve(request());
        $this->assertArrayNotHasKey('timezone', $payload);
    }
}
