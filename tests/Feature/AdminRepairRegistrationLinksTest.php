<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Registration;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * POST /api/admin/registrations/repair-links (the admin «repair links» button): a guest registration is linked only to the VERIFIED
 * account of its e-mail, compared as LOWER(TRIM(email)) (ProgramAccess::verifiedAccountIdForEmail), and every row is reached even when
 * linking takes rows out of the set being paged (chunkById).
 */
class AdminRepairRegistrationLinksTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/registrations/repair-links';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    private function course(): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(['status' => 'published', 'capacity' => 500, 'registration_open' => true]));
    }

    private function guestRow(Course $course, string $email): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => null, 'course_id' => $course->id, 'full_name' => 'Guest', 'email' => $email, 'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'is_active' => true, 'email_verified_at' => now()]);
    }

    public function test_only_a_verified_account_is_linked_whatever_the_case_or_spacing(): void
    {
        $course = $this->course();
        User::factory()->create(['email' => 'unproven@example.test', 'email_verified_at' => null]);
        $owner = User::factory()->create(['email' => 'proven@example.test', 'email_verified_at' => now()]);
        $unproven = $this->guestRow($course, 'unproven@example.test');
        $proven = $this->guestRow($course, '  Proven@EXAMPLE.test ');

        Sanctum::actingAs($this->admin());
        $this->postJson(self::URL)->assertOk()->assertJsonPath('linked_registrations', 1);

        $this->assertNull($unproven->fresh()->user_id);
        $this->assertSame($owner->id, (int) $proven->fresh()->user_id);
    }

    public function test_more_than_one_chunk_links_every_row(): void
    {
        $course = $this->course();
        $now = now()->format('Y-m-d H:i:s');
        $count = 230;   // the endpoint pages by 200

        DB::table('users')->insert(array_map(fn (int $i) => [
            'name' => "Learner {$i}", 'email' => "learner{$i}@example.test", 'password' => 'x', 'role' => 'student', 'is_active' => true,
            'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ], range(1, $count)));
        DB::table('registrations')->insert(array_map(fn (int $i) => [
            'user_id' => null, 'course_id' => $course->id, 'full_name' => "Learner {$i}", 'email' => "LEARNER{$i}@example.test",
            'phone' => '0500000000', 'status' => 'registered', 'created_at' => $now, 'updated_at' => $now,
        ], range(1, $count)));

        Sanctum::actingAs($this->admin());
        $this->postJson(self::URL)->assertOk()->assertJsonPath('linked_registrations', $count);

        $this->assertSame(0, Registration::query()->where('course_id', $course->id)->whereNull('user_id')->count());
        $this->assertSame($count, (int) DB::table('registrations')->join('users', 'users.id', '=', 'registrations.user_id')
            ->where('registrations.course_id', $course->id)->whereRaw('LOWER(users.email) = LOWER(registrations.email)')->count());
    }
}
