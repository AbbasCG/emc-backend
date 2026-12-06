<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Instructor;
use App\Models\Permission;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Models\UserPermissionAssignment;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GET /api/admin/programs-attendance/overview — the programs manager's attendance dashboard (r4 contract, decision 5).
 */
class ProgramAttendanceOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/programs-attendance/overview';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    }

    private function user(string $role = 'student'): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subMonth()]);
    }

    private function instructor(string $name = 'مدرب'): Instructor
    {
        $user = $this->user('instructor');

        return Instructor::query()->create(['user_id' => $user->id, 'name' => $name, 'title' => 'مدرب']);
    }

    private function program(string $type, ?Instructor $instructor = null, array $over = []): Course
    {
        return Course::withoutEvents(fn () => Course::factory()->create(array_merge([
            'status' => 'published', 'program_type' => $type, 'instructor_id' => $instructor?->id,
        ], $over)));
    }

    private function meeting(Course $course, int $sequence, Carbon $startsAt, int $hours = 2, string $status = 'scheduled'): ProgramOccurrence
    {
        return ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => strtoupper(Str::random(10)), 'sequence' => $sequence,
            'title' => "لقاء {$sequence}", 'starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHours($hours),
            'schedule_timezone' => 'Europe/Amsterdam', 'status' => $status, 'revision' => 0,
        ]);
    }

    private function enroll(Course $course, int $count): array
    {
        $users = [];
        for ($i = 0; $i < $count; $i++) {
            $user = $this->user();
            Registration::withoutEvents(fn () => Registration::query()->create([
                'user_id' => $user->id, 'course_id' => $course->id, 'full_name' => $user->name, 'email' => $user->email,
                'phone' => '0500000000', 'status' => 'registered',
            ]));
            $users[] = $user;
        }

        return $users;
    }

    private function mark(ProgramOccurrence $occurrence, User $user, string $status, string $source = 'sheet'): void
    {
        ProgramAttendance::query()->create([
            'occurrence_id' => $occurrence->id, 'user_id' => $user->id, 'status' => $status, 'source' => $source,
            'confirmed_at' => now(),
        ]);
    }

    private function invite(Course $course, User $user, bool $sent, bool $answered): void
    {
        DB::table('program_evaluation_invitations')->insert([
            'course_id' => $course->id, 'user_id' => $user->id, 'questions_snapshot' => '[]', 'token_hash' => hash('sha256', Str::random(40)),
            'sent_at' => $sent ? now() : null, 'answered_at' => $answered ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A workshop that ended yesterday: 5 registered, 4 joined through EMC. */
    private function workshop(?Instructor $instructor = null, ?Carbon $at = null): array
    {
        $course   = $this->program('workshop', $instructor);
        $occ      = $this->meeting($course, 1, $at ?? now()->subDay()->startOfHour());
        $students = $this->enroll($course, 5);
        foreach (array_slice($students, 0, 4) as $s) {
            $this->mark($occ, $s, 'present', 'emc');
        }

        return [$course, $occ, $students];
    }

    private function find(array $payload, int $courseId): array
    {
        return collect($payload['programs'])->firstWhere('course_id', $courseId) ?? $this->fail("program {$courseId} not listed");
    }

    public function test_the_gate_lets_programs_management_in_and_keeps_everybody_else_out(): void
    {
        $this->workshop();

        $delegate = $this->user('student');
        UserPermissionAssignment::query()->create([
            'user_id' => $delegate->id, 'permission_id' => Permission::query()->where('name', 'manage_programs')->value('id'),
            'state' => 'allow', 'scope_type' => 'global', 'source_type' => 'direct_admin',
        ]);

        foreach ([$this->user('programs_manager'), $this->user('admin'), $delegate] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson(self::URL)->assertOk()->assertJsonPath('totals.programs', 1);
        }

        foreach ([$this->user('instructor'), $this->user('student'), $this->user('hr_manager')] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson(self::URL)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_a_workshop_counts_registered_present_rate_and_not_joined(): void
    {
        $teacher = $this->instructor('مدرب الورشة');
        [$course, , $students] = $this->workshop($teacher);
        $this->invite($course, $students[0], true, true);
        $this->invite($course, $students[1], true, false);
        $this->invite($course, $students[2], true, false);
        $this->invite($course, $students[3], true, true);

        Sanctum::actingAs($this->user('programs_manager'));
        $payload = $this->getJson(self::URL)->assertOk()->json();

        $row = $this->find($payload, $course->id);
        $this->assertSame('workshop', $row['kind']);
        $this->assertSame(['id' => $teacher->id, 'name' => 'مدرب الورشة'], $row['instructor']);
        $this->assertSame(5, $row['registered']);
        $this->assertSame(4, $row['present']);
        $this->assertEquals(80.0, $row['attendance_rate']);
        $this->assertSame(1, $row['not_joined']);
        $this->assertSame([], $row['meetings']);
        $this->assertSame(0, $row['sheets_pending']);
        $this->assertTrue($row['ended']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $row['first_starts_at']);
        $this->assertSame(['sent' => 4, 'answered' => 2, 'response_rate' => 50.0], $row['evaluations']);
        $this->assertSame("/dashboard/admin/programs/{$course->id}", $row['details_path']);

        $this->assertSame(1, $payload['totals']['workshops_not_joined']);
        $this->assertSame(4, $payload['totals']['evaluations_sent']);
        $this->assertSame(2, $payload['totals']['evaluations_answered']);
        $this->assertEquals(50.0, $payload['totals']['response_rate']);
        $this->assertSame([['id' => $teacher->id, 'name' => 'مدرب الورشة']], $payload['instructors']);
        $this->assertSame(['page' => 1, 'per_page' => 20, 'total' => 1, 'last_page' => 1], $payload['pagination']);
    }

    public function test_a_course_lists_its_meetings_pending_sheets_and_absences(): void
    {
        $course   = $this->program('course');
        $first    = $this->meeting($course, 1, now()->subDays(2)->startOfHour());
        $second   = $this->meeting($course, 2, now()->subHour());                       // started, nobody saved it
        $this->meeting($course, 3, now()->subDays(1), 2, ProgramOccurrence::STATUS_CANCELLED); // cancelled: ignored
        $students = $this->enroll($course, 4);

        // the first meeting is confirmed: 2 present, 1 late, 1 absent
        $this->mark($first, $students[0], 'present');
        $this->mark($first, $students[1], 'present');
        $this->mark($first, $students[2], 'late');
        $this->mark($first, $students[3], 'absent');
        ProgramAttendanceSheet::query()->create(['occurrence_id' => $first->id, 'status' => 'approved', 'approved_at' => now()]);
        // the second one has a draft row only
        $this->mark($second, $students[0], 'absent');

        Sanctum::actingAs($this->user('programs_manager'));
        $payload = $this->getJson(self::URL)->assertOk()->json();
        $row     = $this->find($payload, $course->id);

        $this->assertSame('course', $row['kind']);
        $this->assertNull($row['instructor']);
        $this->assertSame(4, $row['registered']);
        $this->assertSame(3, $row['present']);
        $this->assertEquals(75.0, $row['attendance_rate']);
        $this->assertNull($row['not_joined']);
        $this->assertSame(1, $row['sheets_pending']);
        $this->assertFalse($row['ended']);
        $this->assertSame(['sent' => 0, 'answered' => 0, 'response_rate' => null], $row['evaluations']);

        $this->assertCount(2, $row['meetings'], 'the cancelled meeting is left out');
        [$m1, $m2] = $row['meetings'];
        $this->assertSame($first->id, $m1['occurrence_id']);
        $this->assertSame('approved', $m1['sheet_status']);
        $this->assertFalse($m1['awaiting_save']);
        $this->assertSame([3, 1, 0], [$m1['present'], $m1['absent'], $m1['unmarked']]);
        $this->assertSame($second->id, $m2['occurrence_id']);
        $this->assertSame('draft', $m2['sheet_status']);
        $this->assertTrue($m2['awaiting_save']);
        $this->assertSame([0, 1, 3], [$m2['present'], $m2['absent'], $m2['unmarked']]);

        $this->assertSame(2, $payload['totals']['absences']);
        $this->assertSame(1, $payload['totals']['sheets_pending']);
        $this->assertSame(0, $payload['totals']['workshops_not_joined']);
    }

    public function test_filters_period_type_and_instructor(): void
    {
        $a = $this->instructor('أ');
        $b = $this->instructor('ب');
        // 2026-12-10 00:30 Amsterdam = 2026-12-09 23:30 UTC: inside a 10..10 period although its UTC date is the 9th
        [$inside] = $this->workshop($a, Carbon::parse('2026-12-09 23:30:00', 'UTC'));
        [$outside] = $this->workshop($a, Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $course = $this->program('course', $b);
        $this->meeting($course, 1, Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->meeting($course, 2, Carbon::parse('2026-12-17 12:00:00', 'UTC'));

        Sanctum::actingAs($this->user('programs_manager'));

        $ids = fn (array $query) => collect($this->getJson(self::URL.'?'.http_build_query($query))->assertOk()->json('programs'))->pluck('course_id')->sort()->values()->all();
        $sorted = fn (array $v) => collect($v)->sort()->values()->all();

        $this->assertSame($sorted([$inside->id, $course->id]), $ids(['from' => '2026-12-10', 'to' => '2026-12-10']));
        $this->assertSame($sorted([$inside->id, $outside->id, $course->id]), $ids([]));
        $this->assertSame($sorted([$inside->id, $outside->id]), $ids(['program_type' => 'workshop']));
        $this->assertSame([$course->id], $ids(['program_type' => 'course']));
        $this->assertSame([$course->id], $ids(['instructor_id' => $b->id]));
        $this->assertSame([$inside->id], $ids(['instructor_id' => $a->id, 'to' => '2026-12-15']));

        $filtered = $this->getJson(self::URL.'?program_type=course&from=2026-12-01')->assertOk();
        $filtered->assertJsonPath('filters', ['from' => '2026-12-01', 'to' => null, 'program_type' => 'course', 'instructor_id' => null, 'focus' => null]);
        $this->getJson(self::URL.'?focus=everything')->assertUnprocessable()->assertJsonValidationErrors('focus');
        $filtered->assertJsonPath('totals.programs', 1);
        $this->assertCount(2, $filtered->json('instructors'), 'the instructor list does not shrink with the filters');

        $this->getJson(self::URL.'?from=10-12-2026')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson(self::URL.'?from=2026-12-10&to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(self::URL.'?program_type=webinar')->assertUnprocessable()->assertJsonValidationErrors('program_type');
        $this->getJson(self::URL.'?instructor_id=abc')->assertUnprocessable()->assertJsonValidationErrors('instructor_id');
    }

    /** r4 review (S6): people are counted with the roster's effective-user mapping, and `present` only counts registered people. */
    public function test_counts_use_the_effective_user_mapping_and_present_never_exceeds_registered(): void
    {
        $course = $this->program('workshop');
        $occ    = $this->meeting($course, 1, now()->subDay()->startOfHour());
        [$joined] = $this->enroll($course, 1);
        // registered by e-mail only (no user_id): the verified account with that e-mail is the participant
        $byEmail = $this->user();
        $byEmail->forceFill(['email_verified_at' => now()->subMonth()])->save();
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => null, 'course_id' => $course->id, 'full_name' => 'بالبريد', 'email' => strtoupper($byEmail->email),
            'phone' => '0500000000', 'status' => 'registered',
        ]));
        $this->mark($occ, $joined, 'present', 'emc');
        $this->mark($occ, $this->user(), 'present', 'emc');   // somebody no longer enrolled: not counted as present

        Sanctum::actingAs($this->user('programs_manager'));
        $row = $this->find($this->getJson(self::URL)->assertOk()->json(), $course->id);
        $this->assertSame(2, $row['registered']);
        $this->assertSame(1, $row['present']);
        $this->assertEquals(50.0, $row['attendance_rate']);
        $this->assertSame(1, $row['not_joined'], 'the e-mail-only registration is a person who did not join');

        $this->mark($occ, $byEmail, 'present', 'emc');
        $row = $this->find($this->getJson(self::URL)->assertOk()->json(), $course->id);
        $this->assertSame([2, 2, 0], [$row['registered'], $row['present'], $row['not_joined']]);
        $this->assertEquals(100.0, $row['attendance_rate']);
    }

    /** r5: the totals cover every match whatever the page or focus; `focus` narrows the list on the server, before pagination. */
    public function test_totals_ignore_page_and_focus_and_the_focus_narrows_the_list_before_pagination(): void
    {
        $expected = ['pending' => [], 'not_joined' => [], 'absences' => [], 'evaluations' => []];
        $all = [];
        for ($i = 0; $i < 45; $i++) {
            $at = now()->subDays(1)->subHours($i)->startOfHour();
            if ($i % 3 === 0) {                                  // 15 workshops: 5 registered, 4 joined → not_joined 1
                [$w, , $students] = $this->workshop(null, $at);
                $this->invite($w, $students[0], true, false);
                $expected['not_joined'][] = $w->id;
                $expected['evaluations'][] = $w->id;
                $all[] = $w->id;
                continue;
            }
            $course = $this->program('course');                  // 30 courses
            $occ    = $this->meeting($course, 1, $at);
            [$s1, $s2] = $this->enroll($course, 2);
            $this->mark($occ, $s1, 'present');
            if ($i % 2 === 0) {
                $this->mark($occ, $s2, 'absent');
                $expected['absences'][] = $course->id;
            }
            if ($i % 4 === 0) {
                ProgramAttendanceSheet::query()->create(['occurrence_id' => $occ->id, 'status' => 'approved', 'approved_at' => now()]);
            } else {
                $expected['pending'][] = $course->id;
            }
            if ($i % 5 === 0) {
                $this->invite($course, $s1, true, true);
                $expected['evaluations'][] = $course->id;
            }
            $all[] = $course->id;
        }

        Sanctum::actingAs($this->user('programs_manager'));
        $queries = function (string $query) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $json = $this->getJson(self::URL.'?'.$query)->assertOk()->json();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$json, $n];
        };
        $walk = function (?string $focus) use ($queries) {
            $ids = [];
            $pages = [];
            $page = 1;
            do {
                [$json, $n] = $queries(http_build_query(array_filter(['focus' => $focus, 'page' => $page])));
                $pages[] = [$json, $n];
                $ids = array_merge($ids, array_column($json['programs'], 'course_id'));
                $last = $json['pagination']['last_page'];
            } while (++$page <= $last);

            return [$ids, $pages];
        };
        $sorted = fn (array $v) => collect($v)->map(fn ($id) => (int) $id)->sort()->values()->all();

        [$ids, $pages] = $walk(null);
        $this->assertCount(3, $pages);
        $totals = $pages[0][0]['totals'];
        $this->assertSame(45, $totals['programs']);
        $this->assertSame($sorted($all), $sorted($ids), 'every program once across the pages');
        $this->assertSame(count($ids), count(array_unique($ids)));
        foreach ($pages as [$json, $n]) {
            $this->assertSame($totals, $json['totals'], 'the totals do not change with the page');
            $this->assertSame($pages[0][1], $n, 'the query count does not change with the page');
        }

        foreach ($expected as $focus => $want) {
            [$ids, $focusPages] = $walk($focus);
            $this->assertSame($sorted($want), $sorted($ids), "focus={$focus}: exactly the matching programs");
            $this->assertSame(count($ids), count(array_unique($ids)), "focus={$focus}: no duplicates");
            foreach ($focusPages as [$json, $n]) {
                $this->assertSame($totals, $json['totals'], "focus={$focus}: the totals do not change");
                $this->assertSame($focus, $json['filters']['focus']);
                $this->assertSame(count($want), $json['pagination']['total']);
                $this->assertSame((int) max(1, ceil(count($want) / 20)), $json['pagination']['last_page']);
                $this->assertLessThanOrEqual($pages[0][1], $n, "focus={$focus}: no extra queries");
            }
        }
        $this->assertGreaterThan(20, count($expected['pending']), 'the pending focus spans more than one page');
        $this->assertGreaterThan(20, count($expected['evaluations']));
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_programs(): void
    {
        $manager = $this->user('programs_manager');
        $seed    = function (int $n) {
            for ($i = 0; $i < $n; $i++) {
                $this->workshop($this->instructor());
                $course   = $this->program('course', $this->instructor());
                $m1       = $this->meeting($course, 1, now()->subDays(3));
                $this->meeting($course, 2, now()->subDays(1));
                [$s]      = $this->enroll($course, 1);
                $this->mark($m1, $s, 'absent');
                $this->invite($course, $s, true, false);
            }
        };
        $count = function () use ($manager) {
            Sanctum::actingAs($manager);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::URL)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $seed(1);   // 2 programs
        $small = $count();
        $seed(2);   // 6 programs
        $this->assertSame($small, $count());
    }
}
