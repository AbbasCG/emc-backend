<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\VolunteerProfileLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * EMC-TCK-2026-081: a volunteer cannot edit their own profile data, and the lock holds on the API (not only on the page);
 * everybody else keeps editing their profile, and the volunteer keeps the profile picture.
 */
class VolunteerProfileLockTest extends TestCase
{
    use RefreshDatabase;

    private function volunteer(): User
    {
        return User::factory()->create([
            'role' => 'volunteer', 'is_active' => true,
            'name' => 'Vera Volunteer', 'email' => 'vera@example.com', 'phone' => '+31600000000', 'city' => 'Utrecht', 'country' => 'NL',
        ]);
    }

    private function unchanged(User $user): void
    {
        $fresh = User::query()->findOrFail($user->id);
        $this->assertSame('Vera Volunteer', $fresh->name);
        $this->assertSame('vera@example.com', $fresh->email);
        $this->assertSame('+31600000000', $fresh->phone);
        $this->assertSame('Utrecht', $fresh->city);
        $this->assertSame('NL', $fresh->country);
    }

    public function test_a_volunteer_cannot_change_any_profile_field_and_nothing_is_written(): void
    {
        $user = $this->volunteer();

        foreach ([
            'name' => 'Someone Else',
            'email' => 'other@example.com',
            'phone' => '+31611111111',
            'city' => 'Rotterdam',
            'country' => 'BE',
            'instructor_bio' => 'bio text',
        ] as $field => $value) {
            $this->actingAs($user, 'sanctum')
                ->patchJson('/api/profile', [$field => $value])
                ->assertForbidden()
                ->assertJson(['success' => false, 'code' => 'volunteer_profile_locked', 'fields' => [$field]]);
        }

        $this->unchanged($user);
    }

    public function test_a_key_that_is_present_counts_whatever_its_value(): void
    {
        $user = $this->volunteer();

        foreach ([['name' => null], ['phone' => ''], ['city' => []], ['country' => 0]] as $payload) {
            $this->actingAs($user, 'sanctum')
                ->patchJson('/api/profile', $payload)
                ->assertForbidden()
                ->assertJson(['code' => 'volunteer_profile_locked']);
        }

        $this->unchanged($user);
    }

    public function test_a_volunteer_is_refused_on_put_with_a_full_payload_too(): void
    {
        $user = $this->volunteer();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/profile', ['name' => 'X Y', 'email' => 'x@example.com', 'phone' => '1', 'city' => 'A', 'country' => 'B'])
            ->assertForbidden()
            ->assertJson(['code' => 'volunteer_profile_locked']);

        $this->unchanged($user);
    }

    public function test_the_lock_fields_list_is_what_the_profile_endpoint_can_write(): void
    {
        // a guard against the list drifting from the validation rules: a writable field missing from the lock would be a hole
        $rules = (new \ReflectionClass(\App\Http\Controllers\ProfileController::class))->getFileName();
        $source = file_get_contents($rules);
        foreach (VolunteerProfileLock::LOCKED_FIELDS as $field) {
            $this->assertStringContainsString("'{$field}'", $source, "{$field} must still be a profile field");
        }
        preg_match("/validate\(\[(.*?)\]\);/s", $source, $m);
        preg_match_all("/'([a-z_]+)'\s*=>/", $m[1] ?? '', $keys);
        $this->assertEqualsCanonicalizing(VolunteerProfileLock::LOCKED_FIELDS, $keys[1], 'every field PUT /profile writes is locked for a volunteer');
    }

    public function test_a_volunteer_can_still_upload_a_profile_picture(): void
    {
        Storage::fake('public');
        $user = $this->volunteer();

        $this->actingAs($user, 'sanctum')
            ->post('/api/profile/avatar', ['avatar' => UploadedFile::fake()->image('me.png', 120, 120)], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertNotNull($user->fresh()->avatar);
    }

    public function test_a_request_that_touches_no_locked_field_is_not_refused_for_a_volunteer(): void
    {
        $user = $this->volunteer();

        $this->actingAs($user, 'sanctum')->patchJson('/api/profile', [])->assertOk();

        $this->unchanged($user);
    }

    public function test_the_mobile_profile_endpoint_is_locked_for_a_volunteer_too(): void
    {
        $user = $this->volunteer();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/mobile/profile', ['name' => 'Someone Else', 'phone' => '+31611111111'])
            ->assertForbidden()
            ->assertJson(['code' => 'volunteer_profile_locked']);

        $this->unchanged($user);
    }

    public function test_a_non_volunteer_still_edits_their_profile(): void
    {
        foreach (['student', 'teacher', 'hr_manager', 'admin', 'partner'] as $role) {
            $user = User::factory()->create(['role' => $role, 'is_active' => true, 'name' => 'Old Name']);

            $this->actingAs($user, 'sanctum')
                ->patchJson('/api/profile', ['name' => "New {$role}", 'city' => 'Leiden'])
                ->assertOk()
                ->assertJson(['success' => true]);

            $fresh = $user->fresh();
            $this->assertSame("New {$role}", $fresh->name, $role);
            $this->assertSame('Leiden', $fresh->city, $role);
        }
    }

    public function test_a_non_volunteer_still_edits_through_the_mobile_endpoint(): void
    {
        $user = User::factory()->create(['role' => 'student', 'is_active' => true]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/mobile/profile', ['name' => 'Mobile Name', 'phone' => '+31622222222'])
            ->assertOk();

        $this->assertSame('Mobile Name', $user->fresh()->name);
    }
}
