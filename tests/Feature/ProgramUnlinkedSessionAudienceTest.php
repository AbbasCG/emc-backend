<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\ClassGroupStudent;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\Registration;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A meeting with no EMC join path (no program meeting yet) keeps its legacy link, but ONLY for its own audience:
 *   - the instructor assigned to THAT course and staff; another instructor or teacher gets nothing;
 *   - a learner whose registration grants access; a pending-payment / no-show registration gets nothing;
 *   - a session scoped to a class group: that group's active members only; a hidden session: nobody but staff.
 */
class ProgramUnlinkedSessionAudienceTest extends TestCase
{
    use RefreshDatabase;

    private const COURSE_LINK  = 'https://meet.example.test/program-room-secret-111';
    private const SESSION_LINK = 'https://meet.example.test/class-room-secret-222';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    /** @return array{0: User, 1: Instructor} */
    private function instructor(): array
    {
        $user = User::factory()->create(['role' => 'instructor', 'is_active' => true, 'email_verified_at' => now()->subDay()]);

        return [$user, Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب'])];
    }

    private function course(Instructor $profile): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create([
            'status' => 'published', 'program_type' => 'course', 'type' => 'free', 'is_paid' => false, 'price' => 0, 'capacity' => 20,
            'registration_open' => true, 'instructor_id' => $profile->id, 'meeting_link' => self::COURSE_LINK,
        ]));
    }

    private function learner(Course $course, string $status = 'registered'): User
    {
        $user = User::factory()->create(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()->subDay()]);
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email, 'phone' => '0500000000', 'status' => $status,
        ]));

        return $user;
    }

    private function group(Course $course, Instructor $profile, string $name): ClassGroup
    {
        return ClassGroup::create([
            'course_id' => $course->id, 'instructor_id' => $profile->id, 'level_code' => 'B1', 'name' => $name, 'capacity' => 10, 'status' => 'active',
        ]);
    }

    private function join(User $user, ClassGroup $group): void
    {
        ClassGroupStudent::create(['class_group_id' => $group->id, 'user_id' => $user->id, 'status' => 'assigned', 'assigned_at' => now()]);
    }

    private function meeting(Course $course, array $over = []): CourseSession
    {
        return CourseSession::create(array_merge([
            'course_id' => $course->id, 'title' => 'لقاء', 'start_at' => now()->addHours(24), 'end_at' => now()->addHours(25),
            'meeting_link' => self::SESSION_LINK, 'status' => 'scheduled', 'is_visible' => true,
        ], $over));
    }

    public function test_a_program_with_no_meeting_hands_its_link_to_its_own_instructor_and_access_granting_learners_only(): void
    {
        [$owner, $profile] = $this->instructor();
        [$otherInstructor] = $this->instructor();
        $course  = $this->course($profile);
        $member  = $this->learner($course);
        $pending = $this->learner($course, 'pending_payment');

        $catalogLink = function (User $viewer) use ($course): ?string {
            Sanctum::actingAs($viewer);

            return $this->getJson("/api/courses/{$course->slug}")->assertOk()->json('data.meeting_link');
        };
        $this->assertSame(self::COURSE_LINK, $catalogLink($owner), 'the assigned instructor');
        $this->assertSame(self::COURSE_LINK, $catalogLink($member), 'an access-granting registration');
        $this->assertNull($catalogLink($otherInstructor), 'an instructor of another course is nobody here');
        $this->assertNull($catalogLink($pending), 'a registration waiting for payment');

        $dashboardLink = function (User $viewer) use ($course): ?string {
            Sanctum::actingAs($viewer);
            $row = collect($this->getJson('/api/student/dashboard')->assertOk()->json('data.current_courses'))->firstWhere('id', $course->id);
            $this->assertNotNull($row);

            return $row['meeting_link'];
        };
        $this->assertSame(self::COURSE_LINK, $dashboardLink($member));
        $this->assertNull($dashboardLink($pending), 'the dashboard card of an unpaid registration carries no link');
    }

    public function test_an_unlinked_session_of_another_class_group_or_a_hidden_one_never_hands_out_its_link(): void
    {
        [, $profile] = $this->instructor();
        $course  = $this->course($profile);
        $groupA  = $this->group($course, $profile, 'A');
        $groupB  = $this->group($course, $profile, 'B');
        $learner = $this->learner($course);
        $this->join($learner, $groupA);

        $own     = $this->meeting($course, ['title' => 'لقاء الفصل أ', 'class_group_id' => $groupA->id, 'start_at' => now()->subMinutes(5)]);
        $foreign = $this->meeting($course, ['title' => 'لقاء الفصل ب', 'class_group_id' => $groupB->id, 'start_at' => now()->subMinutes(5),
            'location' => 'رابط: '.self::SESSION_LINK]);
        $hidden  = $this->meeting($course, ['title' => 'لقاء مخفي', 'is_visible' => false, 'start_at' => now()->subMinutes(5)]);

        Sanctum::actingAs($learner);
        $this->postJson("/api/student/sessions/{$own->id}/open-link")->assertOk()->assertJsonPath('meeting_url', self::SESSION_LINK);
        $this->postJson("/api/student/sessions/{$foreign->id}/open-link")->assertForbidden();
        $this->postJson("/api/student/sessions/{$hidden->id}/open-link")->assertForbidden();
        $this->assertSame(1, \App\Models\SessionLinkOpen::query()->count(), 'only the own session was opened');

        // the learning page and the calendar may list the other group's session, never with its link (nor the link in its free text)
        $learn = $this->getJson("/api/student/courses/{$course->id}/learn")->assertOk();
        $rows  = collect($learn->json('data.sessions'));
        $this->assertSame(self::SESSION_LINK, $rows->firstWhere('id', $own->id)['meeting_link']);
        if (($row = $rows->firstWhere('id', $foreign->id)) !== null) {
            $this->assertNull($row['meeting_link']);
        }
        $calendar = $this->getJson('/api/calendar/events?start_date='.now()->subDay()->toDateString().'&end_date='.now()->addDays(3)->toDateString())->assertOk();
        $event    = collect($calendar->json('data'))->firstWhere('id', 'course_session_'.$foreign->id);
        if ($event !== null) {
            $this->assertStringNotContainsString('class-room-secret-222', json_encode($event));
        }
        $ownEvent = collect($calendar->json('data'))->firstWhere('id', 'course_session_'.$own->id);
        $this->assertNotNull($ownEvent);
        $this->assertSame(self::SESSION_LINK, $ownEvent['meeting_link']);
    }

    public function test_the_reminder_of_a_class_scoped_session_reaches_that_class_only(): void
    {
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\SendLoggedEmailJob::class]);
        [, $profile] = $this->instructor();
        $course = $this->course($profile);
        $groupA = $this->group($course, $profile, 'A');
        $groupB = $this->group($course, $profile, 'B');
        $inA    = $this->learner($course);
        $inB    = $this->learner($course);
        $this->join($inA, $groupA);
        $this->join($inB, $groupB);
        $this->meeting($course, ['class_group_id' => $groupB->id]);
        $this->meeting($course, ['title' => 'لقاء مخفي', 'is_visible' => false]);

        $this->artisan('emc:send-session-reminders')->assertSuccessful();

        $to = collect(\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendLoggedEmailJob::class))->map(fn ($job) => $job->toEmail)->all();
        $this->assertSame([$inB->email], $to, 'one reminder, to the class-B member; none for the hidden session');
    }
}
