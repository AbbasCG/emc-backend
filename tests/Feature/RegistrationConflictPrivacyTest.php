<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Instructor;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Services\ProgramOccurrenceService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * POST /api/register and POST /api/courses/{id}/register: the 409 «already registered» shows the registration only to its owner (the
 * account it belongs to, or a verified account of its address), and the learner-facing answer never carries the instructor's e-mail.
 */
class RegistrationConflictPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function workshop(): Course
    {
        $course = Course::withoutEvents(fn () => Course::factory()->create([
            'status' => 'published', 'program_type' => 'one_session', 'session_format' => 'workshop_single_session',
            'meeting_link' => 'https://meet.example.test/room/conflict', 'capacity' => 20, 'registration_open' => true,
        ]));
        ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => app(ProgramOccurrenceService::class)->newCode(), 'sequence' => 1,
            'starts_at' => '2026-12-12 12:00:00', 'ends_at' => '2026-12-12 13:00:00', 'schedule_timezone' => 'Europe/Amsterdam',
            'status' => 'scheduled', 'revision' => 0,
        ]);

        return $course;
    }

    private function student(array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()->subDay()], $over));
    }

    private function guestRow(Course $course, string $email): Registration
    {
        return Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => null, 'course_id' => $course->id, 'full_name' => 'Private Person', 'email' => $email,
            'phone' => '0599999999', 'city' => 'Hidden City', 'notes' => 'private note', 'status' => 'registered',
        ]));
    }

    private function assertBare(\Illuminate\Testing\TestResponse $res): void
    {
        $res->assertStatus(409)->assertJsonPath('code', 'ALREADY_REGISTERED')->assertJsonMissingPath('registration');
        foreach (['Private Person', '0599999999', 'Hidden City', 'private note'] as $secret) {
            $this->assertStringNotContainsString($secret, $res->getContent());
        }
    }

    public function test_a_guest_typing_someone_elses_address_gets_a_bare_conflict(): void
    {
        $course = $this->workshop();
        $this->guestRow($course, 'victim@example.test');

        $this->assertBare($this->postJson('/api/register', [
            'course_id' => $course->id, 'full_name' => 'Curious', 'email' => ' Victim@Example.test ', 'phone' => '+31600000000',
        ]));
    }

    public function test_an_unverified_account_gets_a_bare_conflict_for_a_guest_row_of_its_address(): void
    {
        $course = $this->workshop();
        $this->guestRow($course, 'unproven@example.test');
        Sanctum::actingAs($this->student(['email' => 'unproven@example.test', 'email_verified_at' => null]));

        $this->assertBare($this->postJson("/api/courses/{$course->id}/register", []));
    }

    public function test_the_owner_still_gets_its_registration_on_a_conflict(): void
    {
        $course = $this->workshop();
        $user = $this->student();
        Sanctum::actingAs($user);
        $this->postJson("/api/courses/{$course->id}/register", [])->assertCreated();

        $this->postJson("/api/courses/{$course->id}/register", [])->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_REGISTERED')->assertJsonPath('registration.status', 'registered')
            ->assertJsonPath('registration.user_id', $user->id);

        // a verified account of the address owns the guest row too (the rule of Registration::scopeForStudentVerified)
        $other = $this->workshop();
        $verified = $this->student(['email' => 'proven@example.test']);
        $row = $this->guestRow($other, 'proven@example.test');
        Sanctum::actingAs($verified);
        $this->postJson("/api/courses/{$other->id}/register", [])->assertStatus(409)->assertJsonPath('registration.id', $row->id);
    }

    public function test_the_registration_answer_never_carries_the_instructor_email(): void
    {
        $course = $this->workshop();
        $teacher = User::factory()->create(['role' => 'instructor', 'is_active' => true, 'email' => 'teacher.private@example.test', 'email_verified_at' => now()]);
        $profile = Instructor::query()->create(['user_id' => $teacher->id, 'name' => $teacher->name, 'title' => 'مدرب']);
        Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());

        Sanctum::actingAs($this->student());
        $res = $this->postJson("/api/courses/{$course->id}/register", [])->assertCreated();

        $res->assertJsonPath('course.instructor.name', $teacher->name)->assertJsonPath('course.instructor.email', null);
        $this->assertStringNotContainsString('teacher.private@example.test', $res->getContent());
    }

    public function test_a_row_of_another_account_with_the_callers_address_gets_a_bare_conflict_and_the_owner_gets_its_own_row(): void
    {
        $course = $this->workshop();
        $caller = $this->student(['email' => 'shared@example.test']);
        $other = $this->student();
        $foreign = Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $other->id, 'course_id' => $course->id, 'full_name' => 'Private Person', 'email' => 'shared@example.test',
            'phone' => '0599999999', 'city' => 'Hidden City', 'notes' => 'private note', 'status' => 'registered',
        ]));

        Sanctum::actingAs($caller);
        $this->assertBare($this->postJson("/api/courses/{$course->id}/register", []));

        // with its own row too (created later, so a higher id), the caller gets ITS row, never the other account's
        $own = Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $caller->id, 'course_id' => $course->id, 'full_name' => $caller->name, 'email' => $caller->email,
            'phone' => '0500000000', 'status' => 'registered',
        ]));
        $this->assertGreaterThan($foreign->id, $own->id);
        $res = $this->postJson("/api/courses/{$course->id}/register", [])->assertStatus(409)->assertJsonPath('registration.id', $own->id);
        $this->assertStringNotContainsString('0599999999', $res->getContent());
    }

    public function test_the_paid_registration_answer_never_carries_the_instructor_email(): void
    {
        $course = $this->workshop();
        Course::withoutEvents(fn () => $course->forceFill(['type' => 'paid', 'is_paid' => true, 'price' => 30, 'currency' => 'EUR', 'finance_approval_status' => 'approved'])->save());
        $teacher = User::factory()->create(['role' => 'instructor', 'is_active' => true, 'email' => 'paid.teacher@example.test', 'email_verified_at' => now()]);
        $profile = Instructor::query()->create(['user_id' => $teacher->id, 'name' => $teacher->name, 'title' => 'مدرب']);
        Course::withoutEvents(fn () => $course->forceFill(['instructor_id' => $profile->id])->save());

        // the nested registration.course is built without the instructor e-mail even when course.instructor.user is loaded
        $registration = Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => null, 'course_id' => $course->id, 'full_name' => 'X', 'email' => 'x@example.test', 'phone' => '0500000000', 'status' => 'pending_payment',
        ]))->load('course.instructor.user');
        $json = (new \App\Http\Resources\RegistrationResource($registration))->response()->getContent();
        $this->assertStringContainsString($teacher->name, $json);
        $this->assertStringNotContainsString('paid.teacher@example.test', $json);

        // the paid 201 (registration pending payment + checkout): neither the top-level course nor registration.course carries it
        Sanctum::actingAs($this->student());
        $res = $this->postJson("/api/courses/{$course->id}/register", ['payment_provider' => 'fake'])->assertCreated()->assertJsonPath('type', 'paid');
        $res->assertJsonPath('course.instructor.name', $teacher->name)->assertJsonPath('course.instructor.email', null);
        $this->assertStringNotContainsString('paid.teacher@example.test', $res->getContent());
    }
}
