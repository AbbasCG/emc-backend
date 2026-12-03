<?php

namespace Tests\Feature;

use App\Models\TeamProfile;
use App\Models\User;
use App\Services\VolunteerApprovalService;
use App\Services\VolunteerConversionService;
use App\Support\VolunteerProfileLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The profile lock (VolunteerProfileLock) also covers a CONVERTED volunteer: an account with an ACTIVE team_profiles row of
 * member_type 'volunteer' (what VolunteerConversionService creates), whatever its users.role is. Nothing else locks: not another
 * member_type, not an inactive row, not somebody else's row.
 */
class ConvertedVolunteerProfileLockTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $role = 'department_member', string $name = 'Mona Member', string $email = 'mona@example.com'): User
    {
        return User::factory()->create([
            'role' => $role, 'is_active' => true,
            'name' => $name, 'email' => $email, 'phone' => '+31600000000', 'city' => 'Utrecht', 'country' => 'NL',
        ]);
    }

    private function teamProfile(User $user, ?string $memberType = 'volunteer', bool $active = true, ?string $source = 'volunteer_request'): TeamProfile
    {
        return TeamProfile::create([
            'user_id' => $user->id, 'name_ar' => $user->name, 'position_ar' => 'عضو إدارة', 'role_key' => 'department_member',
            'member_type' => $memberType, 'source' => $source, 'is_active' => $active,
        ]);
    }

    /** @return list<string> the SQL of every team_profiles query run while $callback executes */
    private function teamProfileQueries(callable $callback): array
    {
        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            if (str_contains($query->sql, 'team_profiles')) {
                $seen[] = $query->sql;
            }
        });
        $callback();

        return $seen;
    }

    private function converted(): User
    {
        $user = $this->member();
        $this->teamProfile($user);

        return $user;
    }

    private function unchanged(User $user): void
    {
        $fresh = User::query()->findOrFail($user->id);
        $this->assertSame('Mona Member', $fresh->name);
        $this->assertSame('mona@example.com', $fresh->email);
        $this->assertSame('+31600000000', $fresh->phone);
        $this->assertSame('Utrecht', $fresh->city);
        $this->assertSame('NL', $fresh->country);
    }

    public function test_a_converted_volunteer_is_refused_on_patch_and_put_profile_for_each_locked_field(): void
    {
        $user = $this->converted();

        foreach ([
            'name' => 'Someone Else', 'email' => 'other@example.com', 'phone' => '+31611111111',
            'city' => 'Rotterdam', 'country' => 'BE', 'instructor_bio' => 'bio text',
        ] as $field => $value) {
            $this->actingAs($user, 'sanctum')->patchJson('/api/profile', [$field => $value])
                ->assertForbidden()
                ->assertJson(['success' => false, 'code' => 'volunteer_profile_locked', 'fields' => [$field]]);
            $this->actingAs($user, 'sanctum')->putJson('/api/profile', [$field => $value])
                ->assertForbidden()
                ->assertJson(['code' => 'volunteer_profile_locked', 'fields' => [$field]]);
        }

        $this->unchanged($user);
    }

    public function test_a_converted_volunteer_is_refused_on_the_mobile_profile_endpoint(): void
    {
        $user = $this->converted();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/mobile/profile', ['name' => 'Someone Else', 'phone' => '+31611111111'])
            ->assertForbidden()
            ->assertJson(['code' => 'volunteer_profile_locked', 'fields' => ['name', 'phone']]);
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/mobile/profile', ['phone' => '+31611111111'])
            ->assertForbidden();

        $this->unchanged($user);
    }

    public function test_a_converted_volunteer_can_still_upload_a_profile_picture(): void
    {
        Storage::fake('public');
        $user = $this->converted();

        $this->actingAs($user, 'sanctum')
            ->post('/api/profile/avatar', ['avatar' => UploadedFile::fake()->image('me.png', 120, 120)], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertNotNull($user->fresh()->avatar);
    }

    public function test_a_request_that_touches_no_locked_field_passes_for_a_converted_volunteer(): void
    {
        $user = $this->converted();

        $this->actingAs($user, 'sanctum')->patchJson('/api/profile', [])->assertOk();
        $this->unchanged($user);
    }

    public function test_a_member_without_a_volunteer_team_profile_edits_freely(): void
    {
        $user = $this->member();

        $this->actingAs($user, 'sanctum')->patchJson('/api/profile', ['name' => 'New Name', 'city' => 'Leiden'])
            ->assertOk()->assertJson(['success' => true]);
        $this->actingAs($user, 'sanctum')->putJson('/api/mobile/profile', ['phone' => '+31633333333'])->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('New Name', $fresh->name);
        $this->assertSame('Leiden', $fresh->city);
        $this->assertSame('+31633333333', $fresh->phone);
    }

    public function test_an_inactive_volunteer_team_profile_does_not_lock(): void
    {
        $user = $this->member();
        // inactive never locks, whatever member_type or source says
        $this->teamProfile($user, 'volunteer', false, 'volunteer_request');

        $this->assertFalse(VolunteerProfileLock::appliesTo($user));
        $this->actingAs($user, 'sanctum')->patchJson('/api/profile', ['name' => 'Free Now'])->assertOk();
        $this->assertSame('Free Now', $user->fresh()->name);
    }

    public function test_a_row_of_another_member_type_without_a_volunteer_source_does_not_lock(): void
    {
        foreach (['staff', null, ''] as $i => $type) {
            foreach ([null, 'admin_panel'] as $j => $source) {
                $user = User::factory()->create(['role' => 'department_member', 'is_active' => true, 'name' => "Staff {$i}{$j}"]);
                $this->teamProfile($user, $type, true, $source);

                $this->assertFalse(VolunteerProfileLock::appliesTo($user), 'type='.var_export($type, true).' source='.var_export($source, true));
                $this->actingAs($user, 'sanctum')->patchJson('/api/profile', ['name' => "Renamed {$i}{$j}"])->assertOk();
            }
        }
    }

    public function test_a_kept_existing_row_with_a_volunteer_source_locks_whatever_its_member_type(): void
    {
        // VolunteerConversionService keeps an existing team row as it is (member_type may stay NULL or 'staff')
        foreach ([null, 'staff'] as $i => $type) {
            foreach (['volunteer_request', 'volunteer_hr_profile'] as $j => $source) {
                $user = User::factory()->create(['role' => 'department_member', 'is_active' => true, 'name' => "Kept {$i}{$j}"]);
                $this->teamProfile($user, $type, true, $source);

                $this->assertTrue(VolunteerProfileLock::appliesTo($user), 'type='.var_export($type, true)." source={$source}");
                $this->actingAs($user, 'sanctum')->patchJson('/api/profile', ['name' => 'X'])->assertForbidden();
                // and an inactive copy of the same row does not
                TeamProfile::query()->where('user_id', $user->id)->update(['is_active' => false]);
                $this->assertFalse(VolunteerProfileLock::appliesTo($user->fresh()));
            }
        }
    }

    public function test_the_lock_follows_the_team_profile_row_is_active_and_member_type(): void
    {
        // model-level; every check on a fresh instance, as every request has its own
        $user = $this->member();
        $profile = $this->teamProfile($user, 'volunteer', true, null);
        $this->assertTrue(VolunteerProfileLock::appliesTo($user->fresh()));

        $profile->update(['is_active' => false]);
        $this->assertFalse(VolunteerProfileLock::appliesTo($user->fresh()));
        $this->actingAs($user->fresh(), 'sanctum')->patchJson('/api/profile', ['name' => 'X'])->assertOk();

        $profile->update(['is_active' => true]);
        $this->assertTrue(VolunteerProfileLock::appliesTo($user->fresh()));
        $this->actingAs($user->fresh(), 'sanctum')->patchJson('/api/profile', ['name' => 'Y'])->assertForbidden();

        $profile->update(['member_type' => 'staff']);
        $this->assertFalse(VolunteerProfileLock::appliesTo($user->fresh()));
    }

    public function test_unlinking_the_user_through_the_admin_endpoint_lifts_the_lock(): void
    {
        $user = $this->converted();
        $profile = TeamProfile::query()->where('user_id', $user->id)->firstOrFail();
        $this->actingAs($user, 'sanctum')->patchJson('/api/profile', ['name' => 'X'])->assertForbidden();

        // POST /api/admin/team-profiles/{id}/unlink-user: group middleware role:admin,super_admin,tech_admin,operations_manager
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/team-profiles/{$profile->id}/unlink-user")
            ->assertOk()->assertJson(['success' => true]);
        $this->assertNull($profile->fresh()->user_id);

        $this->assertFalse(VolunteerProfileLock::appliesTo($user->fresh()));
        $this->actingAs($user->fresh(), 'sanctum')->patchJson('/api/profile', ['name' => 'Free'])->assertOk();
    }

    public function test_a_learner_role_with_the_active_volunteer_row_is_locked_too(): void
    {
        // student is one of VolunteerConversionService::LEARNER_ROLES, the roles conversion starts from
        $student = $this->member('student');
        $this->teamProfile($student);

        $this->assertTrue(VolunteerProfileLock::appliesTo($student));
        $this->actingAs($student, 'sanctum')->patchJson('/api/profile', ['name' => 'X'])->assertForbidden();
        $this->actingAs($student, 'sanctum')->getJson('/api/profile')->assertJsonPath('user.profile_locked', true);
        $this->unchanged($student);
    }

    public function test_roles_that_conversion_leaves_untouched_are_never_locked_by_the_team_row(): void
    {
        foreach (['instructor', 'teacher', 'admin', 'super_admin', 'tech_admin', 'hr_manager', 'department_manager', 'partner'] as $i => $role) {
            $user = User::factory()->create(['role' => $role, 'is_active' => true, 'name' => "Old {$role}", 'email' => "r{$i}@example.com"]);
            $this->teamProfile($user);

            $this->assertFalse(VolunteerProfileLock::appliesTo($user), $role);
            $this->actingAs($user, 'sanctum')->patchJson('/api/profile', ['name' => "New {$role}", 'instructor_bio' => 'bio'])
                ->assertOk();
            $this->assertSame("New {$role}", $user->fresh()->name, $role);
            $this->actingAs($user, 'sanctum')->getJson('/api/profile')->assertJsonPath('user.profile_locked', false);
            $this->actingAs($user, 'sanctum')->getJson('/api/auth/me')->assertJsonPath('data.user.profile_locked', false);
        }
    }

    public function test_lockable_roles_mirror_what_conversion_produces(): void
    {
        // pins VolunteerProfileLock::LOCKABLE_ROLES against VolunteerConversionService (its constants are private on purpose)
        $service = new \ReflectionClass(VolunteerConversionService::class);
        $expected = [
            $service->getReflectionConstant('ROLE')->getValue(),
            ...$service->getReflectionConstant('LEARNER_ROLES')->getValue(),
        ];
        $this->assertEqualsCanonicalizing(array_unique($expected), VolunteerProfileLock::LOCKABLE_ROLES);

        // and the source values the lock trusts are the ones the two services really write
        $conversion = file_get_contents($service->getFileName());
        $approval = file_get_contents((new \ReflectionClass(VolunteerApprovalService::class))->getFileName());
        $this->assertMatchesRegularExpression("/'source'\s*=>\s*'volunteer_request'/", $conversion);
        $this->assertMatchesRegularExpression("/'source'\s*=>\s*'volunteer_hr_profile'/", $approval);
        $this->assertEqualsCanonicalizing(['volunteer_request', 'volunteer_hr_profile'], VolunteerProfileLock::VOLUNTEER_SOURCES);
    }

    public function test_requests_that_cannot_be_locked_never_query_team_profiles(): void
    {
        $volunteer = $this->member('volunteer', 'Vera', 'vera@example.com');
        $instructor = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->teamProfile($instructor);

        // a locked field written by a role volunteer: refused without looking at team_profiles
        $this->assertSame([], $this->teamProfileQueries(function () use ($volunteer) {
            $this->actingAs($volunteer, 'sanctum')->patchJson('/api/profile', ['name' => 'X'])->assertForbidden();
        }));
        // a locked field written by roles the lock never covers: saved, still no team_profiles query
        foreach ([$instructor, $admin] as $user) {
            $this->assertSame([], $this->teamProfileQueries(function () use ($user) {
                $this->actingAs($user, 'sanctum')->patchJson('/api/profile', ['name' => 'Fine'])->assertOk();
            }), $user->role);
        }
        // no locked field in the request: the lock itself looks at nothing, even for a lockable account
        $converted = $this->converted();
        $this->assertSame([], $this->teamProfileQueries(function () use ($converted) {
            $request = Request::create('/api/profile', 'PATCH', ['avatar_note' => 'x']);
            $this->assertNull(VolunteerProfileLock::refusal($request, $converted));
        }));
        // and a refused write by a converted volunteer costs exactly the one indexed exists-query
        $this->assertCount(1, $this->teamProfileQueries(function () use ($converted) {
            $this->actingAs($converted, 'sanctum')->patchJson('/api/profile', ['name' => 'X'])->assertForbidden();
        }));
    }

    public function test_role_volunteer_is_still_locked_without_any_team_profile(): void
    {
        $user = $this->member('volunteer');

        $this->assertTrue(VolunteerProfileLock::appliesTo($user));
        $this->actingAs($user, 'sanctum')->patchJson('/api/profile', ['name' => 'X'])->assertForbidden();
        $this->unchanged($user);
    }

    public function test_somebody_elses_volunteer_team_profile_never_locks_another_account(): void
    {
        $volunteer = $this->converted();
        $other = User::factory()->create(['role' => 'department_member', 'is_active' => true, 'name' => 'Other Member']);

        $this->assertTrue(VolunteerProfileLock::appliesTo($volunteer));
        $this->assertFalse(VolunteerProfileLock::appliesTo($other));
        $this->actingAs($other, 'sanctum')->patchJson('/api/profile', ['name' => 'Other Renamed'])->assertOk();
        $this->assertSame('Other Renamed', $other->fresh()->name);
    }

    public function test_an_admin_account_without_such_a_row_is_not_locked_whatever_else_it_has(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        // a volunteer_profiles row (what hour credits create for anyone) is not a signal
        DB::table('volunteer_profiles')->insert(['user_id' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertFalse(VolunteerProfileLock::appliesTo($admin));
        $this->actingAs($admin, 'sanctum')->patchJson('/api/profile', ['name' => 'Boss'])->assertOk();
    }

    public function test_profile_locked_is_exposed_on_get_profile_and_auth_me(): void
    {
        $converted = $this->converted();
        $roleVolunteer = $this->member('volunteer', 'Vera', 'vera@example.com');
        $plain = User::factory()->create(['role' => 'department_member', 'is_active' => true]);
        $inactive = User::factory()->create(['role' => 'department_member', 'is_active' => true]);
        $this->teamProfile($inactive, 'volunteer', false);

        foreach ([[$converted, true], [$roleVolunteer, true], [$plain, false], [$inactive, false]] as [$user, $expected]) {
            $this->actingAs($user, 'sanctum')->getJson('/api/profile')
                ->assertOk()->assertJsonPath('user.profile_locked', $expected)->assertJsonPath('user.role', $user->role);
            $this->actingAs($user, 'sanctum')->getJson('/api/auth/me')
                ->assertOk()->assertJsonPath('data.user.profile_locked', $expected);
            $this->actingAs($user, 'sanctum')->getJson('/api/mobile/profile')
                ->assertOk()->assertJsonPath('data.profile_locked', $expected);
        }
    }
}
