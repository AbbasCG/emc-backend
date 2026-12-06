<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * registrations:link-users and emc:repair-enrollments link a guest registration to an account by e-mail only when that account
 * PROVED the address (email_verified_at), the rule of ProgramAccess::effectiveUserIds; both compare LOWER(TRIM(email)).
 */
class LinkGuestRegistrationsCommandsTest extends TestCase
{
    use RefreshDatabase;

    private function course(): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(['status' => 'published', 'capacity' => 20, 'registration_open' => true]));
    }

    private function guestRow(Course $course, string $email): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => null, 'course_id' => $course->id, 'full_name' => 'Guest', 'email' => $email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    /** @return array{0: Registration, 1: Registration, 2: User} the row of the unverified address, the row of the verified one, its owner */
    private function fixture(): array
    {
        $course = $this->course();
        User::factory()->create(['email' => 'unproven@example.test', 'email_verified_at' => null]);
        $verified = User::factory()->create(['email' => 'proven@example.test', 'email_verified_at' => now()]);

        return [$this->guestRow($course, 'unproven@example.test'), $this->guestRow($course, '  Proven@Example.test '), $verified];
    }

    public function test_link_users_links_only_verified_accounts(): void
    {
        [$unproven, $proven, $owner] = $this->fixture();

        $this->artisan('registrations:link-users')->assertSuccessful();

        $this->assertNull($unproven->fresh()->user_id);
        $this->assertSame($owner->id, (int) $proven->fresh()->user_id);
    }

    public function test_repair_enrollments_links_only_verified_accounts_and_normalises_the_address(): void
    {
        [$unproven, $proven, $owner] = $this->fixture();

        $this->artisan('emc:repair-enrollments', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($proven->fresh()->user_id, 'a dry run changes nothing');

        $this->artisan('emc:repair-enrollments')->assertSuccessful();

        $this->assertNull($unproven->fresh()->user_id);
        $this->assertSame($owner->id, (int) $proven->fresh()->user_id);
    }
}
