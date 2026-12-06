<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Instructor;
use App\Models\InstructorCourseInvitation;
use App\Models\Permission;
use App\Models\ProgramAttendance;
use App\Models\ProgramAttendanceSheet;
use App\Models\ProgramOccurrence;
use App\Models\ProgramSuggestionView;
use App\Models\Registration;
use App\Models\User;
use App\Models\UserPermissionAssignment;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PMD-1: the programs manager dashboard (GET /api/admin/programs-dashboard/summary, .../programs/{course}/performance) and the `tz`
 * period of the attendance / suggestion overviews.
 */
class ProgramsManagerDashboardTest extends TestCase
{
    use RefreshDatabase;

    private const SUMMARY  = '/api/admin/programs-dashboard/summary';
    private const OVERVIEW = '/api/admin/programs-attendance/overview';
    private const IMPACT   = '/api/admin/programs-suggestions/overview';
    private const LINK     = 'https://meet.example.test/secret-room';
    private const NOW      = '2026-12-09 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    private function user(string $role = 'student'): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'email_verified_at' => now()->subMonth()]);
    }

    private function instructor(string $name = 'مدرب'): Instructor
    {
        return Instructor::query()->create(['user_id' => $this->user('instructor')->id, 'name' => $name, 'title' => 'مدرب']);
    }

    private function program(string $kind, array $over = []): Course
    {
        $shape = $kind === 'workshop'
            ? ['program_type' => 'one_session', 'session_format' => 'workshop_single_session']
            : ['program_type' => 'course'];

        return Course::withoutEvents(fn () => Course::factory()->create(array_merge(['status' => 'published'], $shape, $over)));
    }

    private function meeting(Course $course, string|CarbonImmutable $startsAt, int $minutes = 120, string $status = 'scheduled'): ProgramOccurrence
    {
        $start = $startsAt instanceof CarbonImmutable ? $startsAt : $this->at($startsAt);

        return ProgramOccurrence::query()->create([
            'course_id' => $course->id, 'code' => strtoupper(Str::random(10)),
            'sequence' => (int) ProgramOccurrence::query()->where('course_id', $course->id)->max('sequence') + 1,
            'title' => null, 'starts_at' => $start, 'ends_at' => $start->addMinutes($minutes),
            'schedule_timezone' => 'Europe/Amsterdam', 'status' => $status, 'revision' => 0,
        ]);
    }

    /** @return list<User> */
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
            'occurrence_id' => $occurrence->id, 'user_id' => $user->id, 'status' => $status, 'source' => $source, 'confirmed_at' => now(),
        ]);
    }

    private function approve(ProgramOccurrence $occurrence): void
    {
        ProgramAttendanceSheet::query()->create(['occurrence_id' => $occurrence->id, 'status' => 'approved', 'approved_at' => now()]);
    }

    private function invite(Course $course, User $user, bool $sent, bool $answered, array $over = []): int
    {
        return (int) DB::table('program_evaluation_invitations')->insertGetId(array_merge([
            'course_id' => $course->id, 'user_id' => $user->id, 'questions_snapshot' => '[]', 'token_hash' => hash('sha256', Str::random(40)),
            'sent_at' => $sent ? now() : null, 'answered_at' => $answered ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ], $over));
    }

    private function manager(): User
    {
        $manager = $this->user('programs_manager');
        Sanctum::actingAs($manager);

        return $manager;
    }

    private function summary(array $query = []): array
    {
        return $this->getJson(self::SUMMARY.($query ? '?'.http_build_query($query) : ''))->assertOk()->json();
    }

    // ── KPIs = overview totals ───────────────────────────────────────────────

    public function test_the_quick_cards_equal_the_overview_totals_for_the_same_filters_in_both_timezones(): void
    {
        $upcoming = [];
        for ($i = 0; $i < 25; $i++) {
            $at = $this->at('2026-12-02 10:00:00')->addHours($i * 13);   // 2026-12-02 .. 2026-12-15
            if ($i % 3 === 0) {
                $course = $this->program('workshop');
                $occ    = $this->meeting($course, $at);
                $people = $this->enroll($course, 3);
                $this->mark($occ, $people[0], 'present', 'emc');
                $this->mark($occ, $people[1], 'present', 'emc');
                $this->invite($course, $people[0], true, true);
                $this->invite($course, $people[1], true, false);
                if ($at->greaterThan(now())) {
                    $upcoming[] = $course->id;
                }
                continue;
            }
            $course = $this->program('course');
            $m1     = $this->meeting($course, $at);
            $m2     = $this->meeting($course, $at->addDays(7));
            [$s1, $s2] = $this->enroll($course, 2);
            $this->mark($m1, $s1, 'present');
            $this->mark($m1, $s2, 'absent');
            if ($i % 2 === 0) {
                $this->approve($m1);
            }
            if ($i % 4 === 0) {
                $this->invite($course, $s1, true, $i % 8 === 0);
            }
            if ($at->greaterThan(now()) || $m2->starts_at->greaterThan(now())) {
                $upcoming[] = $course->id;
            }
        }

        $this->manager();
        $all = $this->getJson(self::OVERVIEW)->assertOk()->json();
        $this->assertSame(25, $all['totals']['programs']);
        $this->assertSame(2, $all['pagination']['last_page'], 'more than one page of the overview');

        $sets = [
            [],
            ['from' => '2026-12-03', 'to' => '2026-12-10'],
            ['from' => '2026-12-03', 'to' => '2026-12-10', 'tz' => 'Asia/Riyadh'],
            ['from' => '2026-12-03', 'to' => '2026-12-10', 'tz' => 'Europe/Amsterdam'],
            ['from' => '2026-12-05', 'program_type' => 'course', 'tz' => 'America/New_York'],
            ['to' => '2026-12-08', 'program_type' => 'workshop', 'tz' => 'Asia/Riyadh'],
        ];
        foreach ($sets as $filters) {
            $q        = http_build_query($filters);
            $overview = $this->getJson(self::OVERVIEW.'?'.$q)->assertOk()->json();
            $focused  = $this->getJson(self::OVERVIEW.'?'.http_build_query($filters + ['focus' => 'upcoming']))->assertOk()->json();
            $kpis     = $this->summary($filters)['kpis'];
            $t        = $overview['totals'];

            $this->assertSame($t['registered'], $kpis['confirmed_registrations']['count'], $q);
            $this->assertSame([$t['present'], $t['registered'], $t['attendance_rate']], [$kpis['attendance']['present'], $kpis['attendance']['registered'], $kpis['attendance']['rate']], $q);
            $this->assertSame([$t['evaluations_answered'], $t['evaluations_sent'], $t['response_rate']], [$kpis['evaluation_response']['answered'], $kpis['evaluation_response']['sent'], $kpis['evaluation_response']['rate']], $q);
            $this->assertSame($focused['pagination']['total'], $kpis['upcoming_programs']['count'], "upcoming card = the upcoming focus ({$q})");
            $this->assertSame($t, $focused['totals'], 'the upcoming focus narrows the list only');
            $this->assertSame('upcoming', $focused['filters']['focus']);
            $this->assertStringContainsString('÷', $kpis['attendance']['definition_ar']);
        }

        $this->assertSame(count($upcoming), $this->summary()['kpis']['upcoming_programs']['count']);
        $this->assertGreaterThan(0, count($upcoming));
        $this->assertLessThan(25, count($upcoming));
    }

    // ── last finished ────────────────────────────────────────────────────────

    public function test_last_finished_is_the_latest_ended_program_and_a_workshop_reports_automatic_presence(): void
    {
        $older = $this->program('course');
        $this->meeting($older, '2026-12-01 10:00:00');
        $this->meeting($this->program('workshop'), '2026-12-20 10:00:00');   // not finished

        $teacher  = $this->instructor('مدرّبة الورشة');
        $workshop = $this->program('workshop', ['instructor_id' => $teacher->id, 'title' => 'ورشة منتهية']);
        $occ      = $this->meeting($workshop, '2026-12-08 10:00:00');
        $people   = $this->enroll($workshop, 5);
        foreach (array_slice($people, 0, 3) as $p) {
            $this->mark($occ, $p, 'present', 'emc');
        }
        $this->mark($occ, $people[3], 'present', 'direct');                  // present, but not through the EMC join
        $this->invite($workshop, $people[0], true, true, ['sent_at' => '2026-12-08 13:00:00']);
        $this->invite($workshop, $people[1], true, false, ['sent_at' => '2026-12-08 13:00:00']);

        $this->manager();
        $last = $this->summary()['last_finished'];

        $this->assertSame($workshop->id, $last['course_id']);
        $this->assertSame('workshop', $last['kind']);
        $this->assertSame(['id' => $teacher->id, 'name' => 'مدرّبة الورشة'], $last['instructor']);
        $this->assertSame('2026-12-08T10:00:00Z', $last['first_starts_at']);
        $this->assertSame('2026-12-08T12:00:00Z', $last['last_ends_at']);
        $this->assertSame(5, $last['registered']);
        $this->assertSame(['present_auto' => 3, 'not_joined' => 1], $last['workshop']);
        $this->assertNull($last['course']);
        $this->assertSame(2, $last['evaluation']['sent']);
        $this->assertSame(1, $last['evaluation']['answered']);
        $this->assertEquals(50.0, $last['evaluation']['rate']);
        $this->assertSame('open', $last['evaluation']['state']);
        $this->assertSame('مفتوح', $last['evaluation']['state_label_ar']);
        $this->assertSame('2027-01-07T13:00:00Z', $last['evaluation']['ends_at'], 'legacy first opening + 30 days (the control card\'s end)');
        $this->assertSame("/dashboard/admin/programs/{$workshop->id}", $last['details_path']);

        // the period applies to last_finished: only the older course is inside it
        $this->assertSame($older->id, $this->summary(['from' => '2026-12-01', 'to' => '2026-12-02'])['last_finished']['course_id']);
        $this->assertNull($this->summary(['from' => '2026-12-20'])['last_finished']);
        // and the workshop's performance block
        $perf = $this->getJson("/api/admin/programs-dashboard/programs/{$workshop->id}/performance")->assertOk()->json();
        $this->assertSame(['registered' => 5, 'present_auto' => 3, 'not_joined' => 1], array_intersect_key($perf['workshop'], array_flip(['registered', 'present_auto', 'not_joined'])));
        $this->assertNull($perf['course']);
    }

    public function test_a_course_with_an_unapproved_ended_meeting_is_partial_and_retention_counts_approved_meetings_only(): void
    {
        $course = $this->program('course', ['title' => 'دورة']);
        $m1 = $this->meeting($course, '2026-12-01 10:00:00');
        $m2 = $this->meeting($course, '2026-12-04 10:00:00');
        $m3 = $this->meeting($course, '2026-12-08 18:00:00');
        [$s1, $s2, $s3, $s4] = $this->enroll($course, 4);

        foreach ([[$s1, 'present'], [$s2, 'present'], [$s3, 'present'], [$s4, 'absent']] as [$u, $st]) {
            $this->mark($m1, $u, $st);
        }
        $this->approve($m1);
        $this->mark($m2, $s1, 'present');                                    // a draft: never counted
        foreach ([[$s1, 'present'], [$s2, 'late'], [$s3, 'absent'], [$s4, 'present']] as [$u, $st]) {
            $this->mark($m3, $u, $st);
        }
        $this->approve($m3);
        // someone not (or no longer) registered, marked present at both approved meetings: never part of any count
        $ghost = $this->user();
        $this->mark($m1, $ghost, 'present');
        $this->mark($m3, $ghost, 'present');

        $this->manager();
        $summary = $this->summary();
        $last    = $summary['last_finished'];
        $this->assertSame($course->id, $last['course_id']);
        $this->assertNull($last['workshop']);
        $this->assertTrue($last['course']['partial']);
        $this->assertSame(1, $last['course']['sheets_pending']);
        $this->assertSame(4, $last['course']['unique_attendees'], 's1..s3 at the first, s4 at the third');
        [$r1, $r2, $r3] = $last['course']['meetings'];
        $this->assertSame([$m1->id, true, 3, 1], [$r1['occurrence_id'], $r1['confirmed'], $r1['present'], $r1['absent']]);
        $this->assertSame([$m2->id, false, null, null], [$r2['occurrence_id'], $r2['confirmed'], $r2['present'], $r2['absent']]);
        $this->assertSame([$m3->id, true, 3, 1], [$r3['occurrence_id'], $r3['confirmed'], $r3['present'], $r3['absent']]);
        $this->assertSame('2026-12-04T10:00:00Z', $r2['starts_at']);

        $sheet = collect($summary['attention']['items'])->firstWhere('type', 'sheet_pending');
        $this->assertNotNull($sheet);
        $this->assertSame(['high', $course->id, 'course', $m2->id, '2026-12-04T12:00:00Z'], [$sheet['severity'], $sheet['course_id'], $sheet['kind'], $sheet['occurrence_id'], $sheet['due_at']]);
        $this->assertSame(['path' => "/dashboard/admin/programs/{$course->id}", 'tab' => 'attendance', 'occurrence_id' => $m2->id], $sheet['target']);

        $perf = $this->getJson("/api/admin/programs-dashboard/programs/{$course->id}/performance?tz=Asia/Riyadh")->assertOk()->json();
        $this->assertSame(['course_id' => $course->id, 'slug' => $course->slug, 'title' => 'دورة', 'kind' => 'course'], $perf['program']);
        $this->assertSame('Asia/Riyadh', $perf['filters']['tz']);
        $this->assertNull($perf['workshop']);
        $c = $perf['course'];
        $this->assertSame(4, $c['registered']);
        $this->assertSame([['occurrence_id' => $m3->id, 'sequence' => 3, 'base' => 3, 'retained' => 2, 'rate' => 66.7]], $c['retention'], 'm3 against m1: the unapproved m2 is skipped');
        $this->assertSame([4, 2, 2, 3, true], [$c['unique_attendees'], $c['attended_all_confirmed'], $c['confirmed_meetings'], $c['total_meetings'], $c['partial']]);
        $this->assertSame([0, null, 0], array_column($c['meetings'], 'unmarked'));
        $this->assertArrayHasKey('unique_attendees', $perf['definitions']);
        $this->assertArrayHasKey('joined_after', $perf['definitions'], 'the suggestion-impact definitions are reused');
    }

    // ── timezone ─────────────────────────────────────────────────────────────

    public function test_the_period_is_made_of_local_days_of_the_viewer_timezone(): void
    {
        $teacher = $this->instructor();
        $late = $this->program('workshop', ['instructor_id' => $teacher->id]);
        $this->meeting($late, '2026-12-10 22:30:00');                        // 2026-12-11 01:30 in Riyadh, 23:30 on the 10th in Amsterdam
        $this->enroll($late, 2);
        ProgramSuggestionView::query()->create(['course_id' => $late->id, 'user_id' => $this->user()->id, 'first_seen_at' => now(), 'last_seen_at' => now(), 'times' => 1]);

        $this->manager();
        $day = ['from' => '2026-12-11', 'to' => '2026-12-11'];

        $riyadh = $this->summary($day + ['tz' => 'Asia/Riyadh']);
        $this->assertSame(2, $riyadh['kpis']['confirmed_registrations']['count']);
        $this->assertSame(['from' => '2026-12-11', 'to' => '2026-12-11', 'tz' => 'Asia/Riyadh', 'program_type' => null, 'instructor_id' => null], $riyadh['filters']);
        $this->assertSame(['start_utc' => '2026-12-10T21:00:00Z', 'end_utc' => '2026-12-11T20:59:59Z'], $riyadh['range']);
        $this->assertSame('2026-12-09T12:00:00Z', $riyadh['now']);
        $amsterdam = $this->summary($day + ['tz' => 'Europe/Amsterdam']);
        $this->assertSame(0, $amsterdam['kpis']['confirmed_registrations']['count']);
        $this->assertSame('Europe/Amsterdam', $this->summary($day)['filters']['tz'], 'no tz = Europe/Amsterdam');

        $ids = fn (array $q) => array_column($this->getJson(self::OVERVIEW.'?'.http_build_query($q))->assertOk()->json('programs'), 'course_id');
        $this->assertSame([$late->id], $ids($day + ['tz' => 'Asia/Riyadh']));
        $this->assertSame([], $ids($day + ['tz' => 'Europe/Amsterdam']));
        $this->assertSame([], $ids($day), 'without tz: Amsterdam days, as before');
        $this->assertSame('Asia/Riyadh', $this->getJson(self::OVERVIEW.'?tz=Asia/Riyadh')->json('filters.tz'));
        $this->assertArrayNotHasKey('tz', $this->getJson(self::OVERVIEW)->json('filters'), 'no tz sent: the old filters, unchanged');

        // the suggestion overview: same days, plus the instructor filter; nothing new is echoed when neither is sent
        $this->assertSame(1, $this->getJson(self::IMPACT.'?'.http_build_query($day + ['tz' => 'Asia/Riyadh']))->assertOk()->json('totals.workshops'));
        $this->assertSame(0, $this->getJson(self::IMPACT.'?'.http_build_query($day))->assertOk()->json('totals.workshops'));
        $this->assertSame(1, $this->getJson(self::IMPACT.'?instructor_id='.$teacher->id)->assertOk()->json('totals.workshops'));
        $this->assertSame(0, $this->getJson(self::IMPACT.'?instructor_id='.$this->instructor()->id)->assertOk()->json('totals.workshops'));
        $this->assertSame(['from' => null, 'to' => null], $this->getJson(self::IMPACT)->json('filters'));
        $this->assertSame(['from' => '2026-12-11', 'to' => '2026-12-11', 'tz' => 'Asia/Riyadh', 'instructor_id' => $teacher->id],
            $this->getJson(self::IMPACT.'?'.http_build_query($day + ['tz' => 'Asia/Riyadh', 'instructor_id' => $teacher->id]))->json('filters'));

        // a legacy (backward-compatible) id a browser can still send is accepted and means the same zone
        $calcutta = $this->summary($day + ['tz' => 'Asia/Calcutta']);
        $this->assertSame($this->summary($day + ['tz' => 'Asia/Kolkata'])['range'], $calcutta['range']);
        $this->assertSame('Asia/Calcutta', $calcutta['filters']['tz']);
        foreach ([self::OVERVIEW, self::IMPACT, "/api/admin/programs-dashboard/programs/{$late->id}/performance"] as $url) {
            $this->getJson($url.'?tz=Asia/Calcutta')->assertOk();
        }
        foreach (['Europe/Kiev', 'Asia/Saigon', 'Asia/Rangoon'] as $legacy) {
            $this->getJson(self::SUMMARY.'?tz='.$legacy)->assertOk();
        }

        // the period is bounded: 2000-01-01 .. 2100-12-31
        foreach ([self::SUMMARY, self::OVERVIEW, self::IMPACT] as $url) {
            $this->getJson($url.'?from=1999-12-31')->assertUnprocessable()->assertJsonValidationErrors('from');
            $this->getJson($url.'?to=2101-01-01')->assertUnprocessable()->assertJsonValidationErrors('to');
            $this->getJson($url.'?from=2000-01-01&to=2100-12-31')->assertOk();
        }

        // invalid tz → 422 everywhere
        foreach ([self::SUMMARY, self::OVERVIEW, self::IMPACT, "/api/admin/programs-dashboard/programs/{$late->id}/performance"] as $url) {
            $this->getJson($url.'?tz=Mars/Olympus')->assertUnprocessable()->assertJsonValidationErrors('tz');
            $this->getJson($url.'?tz=not-a-zone')->assertUnprocessable()->assertJsonValidationErrors('tz');
        }
    }

    public function test_a_period_across_the_spring_dst_change_uses_the_real_offsets(): void
    {
        $before = $this->program('workshop');
        $this->meeting($before, '2027-03-26 23:30:00');                      // 2027-03-27 00:30 CET: inside
        $last = $this->program('workshop');
        $this->meeting($last, '2027-03-28 21:30:00');                        // 2027-03-28 23:30 CEST: inside
        $after = $this->program('workshop');
        $this->meeting($after, '2027-03-28 22:30:00');                       // 2027-03-29 00:30 CEST: outside
        $early = $this->program('workshop');
        $this->meeting($early, '2027-03-26 22:30:00');                       // 2027-03-26 23:30 CET: outside

        $this->manager();
        $q = ['from' => '2027-03-27', 'to' => '2027-03-28', 'tz' => 'Europe/Amsterdam'];
        $this->assertSame(['start_utc' => '2027-03-26T23:00:00Z', 'end_utc' => '2027-03-28T21:59:59Z'], $this->summary($q)['range']);
        $ids = collect($this->getJson(self::OVERVIEW.'?'.http_build_query($q))->assertOk()->json('programs'))->pluck('course_id')->sort()->values()->all();
        $this->assertSame(collect([$before->id, $last->id])->sort()->values()->all(), $ids);
    }

    // ── now / next ───────────────────────────────────────────────────────────

    public function test_now_and_next_with_readiness_and_never_the_meeting_link(): void
    {
        $teacher = $this->instructor('مدرّب مباشر');
        $live = $this->program('workshop', ['instructor_id' => $teacher->id, 'meeting_link' => self::LINK, 'title' => 'ورشة الآن']);
        $occ  = $this->meeting($live, '2026-12-09 11:30:00', 90);
        $this->enroll($live, 2);
        $draft = $this->program('course', ['status' => 'draft', 'meeting_link' => self::LINK]);
        $this->meeting($draft, '2026-12-09 11:00:00', 120);                  // running, but not published: never «live»
        $cancelled = $this->program('workshop', ['meeting_link' => self::LINK]);
        $this->meeting($cancelled, '2026-12-09 13:00:00', 60, ProgramOccurrence::STATUS_CANCELLED);

        $next = $this->program('course', ['status' => 'draft', 'title' => 'دورة قادمة']);
        $nextOcc = $this->meeting($next, '2026-12-09 15:00:00');
        InstructorCourseInvitation::query()->create([
            'course_id' => $next->id, 'email' => 'new-teacher@example.test', 'token_hash' => hash('sha256', 'x'), 'state' => 'pending',
            'expires_at' => now()->addDays(2), 'open_course_id' => $next->id, 'open_email' => 'new-teacher@example.test',
        ]);
        $laterWorkshop = $this->program('workshop', ['meeting_link' => self::LINK]);
        $laterOcc = $this->meeting($laterWorkshop, '2026-12-10 10:00:00');

        $this->manager();
        $res = $this->getJson(self::SUMMARY.'?from=2030-01-01')->assertOk();   // the period never applies here
        $this->assertStringNotContainsString('secret-room', $res->getContent());
        $this->assertStringNotContainsString('@', $res->getContent(), 'no e-mail anywhere');
        ['live' => $l, 'next' => $n] = $res->json('now_next');

        $this->assertSame([$live->id, $live->slug, 'ورشة الآن', 'workshop'], [$l['course_id'], $l['slug'], $l['title'], $l['kind']]);
        $this->assertSame(['id' => $teacher->id, 'name' => 'مدرّب مباشر'], $l['instructor']);
        $this->assertSame([
            'id' => $occ->id, 'code' => $occ->code, 'sequence' => 1, 'title' => null, 'starts_at' => '2026-12-09T11:30:00Z', 'ends_at' => '2026-12-09T13:00:00Z',
            'join_opens_at' => '2026-12-09T11:20:00Z', 'join_closes_at' => '2026-12-09T13:00:00Z', 'status' => 'scheduled',
        ], $l['occurrence']);
        $this->assertSame(2, $l['registered']);
        $this->assertTrue($l['readiness']['ready']);
        $this->assertSame(['join_link', 'instructor', 'published', 'registration'], array_column($l['readiness']['checks'], 'key'));
        $this->assertSame('مسجّلون مؤكَّدون: 2', $l['readiness']['checks'][3]['label_ar']);
        $this->assertStringEndsWith('/programs/'.rawurlencode($live->slug), $l['share_url']);
        $this->assertSame("/dashboard/admin/programs/{$live->id}", $l['details_path']);

        $this->assertSame([$next->id, $nextOcc->id, 'course'], [$n['course_id'], $n['occurrence']['id'], $n['kind']]);
        $this->assertFalse($n['readiness']['ready']);
        $this->assertSame(['join_link' => false, 'instructor' => false, 'published' => false, 'registration' => false],
            array_column($n['readiness']['checks'], 'ok', 'key'));
        $this->assertSame('دعوة المدرّب بانتظار القبول', $n['readiness']['checks'][1]['label_ar']);
        $this->assertNull($n['share_url'], 'an unpublished program has no public page');

        // type + instructor filters apply
        $byType = $this->summary(['program_type' => 'workshop'])['now_next'];
        $this->assertSame([$live->id, $laterOcc->id], [$byType['live']['course_id'], $byType['next']['occurrence']['id']]);
        $courses = $this->summary(['program_type' => 'course'])['now_next'];
        $this->assertNull($courses['live']);
        $this->assertSame($nextOcc->id, $courses['next']['occurrence']['id']);
        $mine = $this->summary(['instructor_id' => $teacher->id])['now_next'];
        $this->assertSame($live->id, $mine['live']['course_id']);
        $this->assertNull($mine['next']);
    }

    // ── attention ────────────────────────────────────────────────────────────

    public function test_attention_lists_missing_links_instructor_invitations_and_failed_evaluation_mail_in_order(): void
    {
        $teacher = $this->instructor();
        $p1 = $this->program('course');                                     // no instructor, invitation pending, no link
        $m1 = $this->meeting($p1, '2026-12-09 17:00:00');
        InstructorCourseInvitation::query()->create([
            'course_id' => $p1->id, 'email' => 'invitee@example.test', 'token_hash' => hash('sha256', 'p1'), 'state' => 'pending',
            'expires_at' => now()->addDays(2), 'open_course_id' => $p1->id, 'open_email' => 'invitee@example.test',
        ]);
        $p2 = $this->program('workshop', ['instructor_id' => $teacher->id]);
        $m2 = $this->meeting($p2, '2026-12-10 18:00:00');                    // in 30 h: medium
        $p3 = $this->program('course', ['instructor_id' => $teacher->id]);
        $this->meeting($p3, '2026-12-13 16:00:00');                          // in 100 h: outside the 72 h window
        $p4 = $this->program('course', ['instructor_id' => $teacher->id, 'meeting_link' => self::LINK]);
        $this->meeting($p4, '2026-12-09 17:00:00');                          // has a link
        $p5 = $this->program('course', ['status' => 'draft', 'meeting_link' => self::LINK]);
        $this->meeting($p5, '2026-12-19 10:00:00');                          // no instructor, never invited: medium (10 days)

        // an ended workshop: deliberate withholds (paused / cancelled / an opt-out source), one mail that failed, one fine, one failed
        // but answered since, one that failed and was withheld afterwards (its latest outcome is the withhold): ONE real failure
        $e = $this->program('workshop', ['instructor_id' => $teacher->id, 'meeting_link' => self::LINK]);
        $this->meeting($e, '2026-12-05 10:00:00');
        [$u1, $u2, $u3, $u4, $u5, $u6, $u7] = $this->enroll($e, 7);
        $this->invite($e, $u1, true, false, ['mail_withheld_at' => '2026-12-09 10:00:00', 'mail_withheld_reason' => 'evaluation_paused']);
        $this->invite($e, $u2, true, false);
        $this->invite($e, $u3, true, false);
        $this->invite($e, $u4, true, true);
        $this->invite($e, $u5, true, false, ['mail_withheld_at' => '2026-12-09 10:30:00', 'mail_withheld_reason' => 'evaluation_cancelled']);
        $this->invite($e, $u6, true, false, ['mail_withheld_at' => '2026-12-09 10:45:00', 'mail_withheld_reason' => 'user_disabled']);
        $this->invite($e, $u7, true, false, ['mail_withheld_at' => '2026-12-09 11:00:00', 'mail_withheld_reason' => 'evaluation_cancelled']);
        $ledger = function (Course $course, User $u, string $status, ?string $failedAt) {
            $log = DB::table('notification_logs')->insertGetId([
                'user_id' => $u->id, 'channel' => 'email', 'type' => 'program_evaluation_invite', 'recipient' => $u->email, 'status' => $status,
                'failed_at' => $failedAt, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('program_notifications')->insert([
                'course_id' => $course->id, 'type' => 'program_evaluation_invite', 'recipient_user_id' => $u->id, 'recipient_email' => $u->email,
                'dedupe_key' => "evaluation:{$course->id}:{$u->id}", 'status' => 'queued', 'notification_log_id' => $log, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $ledger($e, $u1, 'skipped_disabled', null);                          // what ProgramEvaluationControlService::withhold() leaves
        $ledger($e, $u2, 'failed', '2026-12-09 09:00:00');                   // the one real failure
        $ledger($e, $u3, 'sent', null);
        $ledger($e, $u4, 'failed', '2026-12-09 11:00:00');                   // answered since
        $ledger($e, $u5, 'skipped_disabled', null);
        $ledger($e, $u6, 'skipped_user_preference', null);
        $ledger($e, $u7, 'failed', '2026-12-09 11:30:00');                   // withheld since (evaluation cancelled)

        // another ended workshop whose invitations were ONLY withheld on purpose (cancelled, an opt-out source): no attention item
        $quiet = $this->program('workshop', ['instructor_id' => $teacher->id, 'meeting_link' => self::LINK]);
        $this->meeting($quiet, '2026-12-06 10:00:00');
        [$q1, $q2] = $this->enroll($quiet, 2);
        $this->invite($quiet, $q1, true, false, ['mail_withheld_at' => '2026-12-09 10:00:00', 'mail_withheld_reason' => 'evaluation_cancelled']);
        $this->invite($quiet, $q2, true, false, ['mail_withheld_at' => '2026-12-09 10:00:00', 'mail_withheld_reason' => 'user_disabled']);
        $ledger($quiet, $q1, 'skipped_disabled', null);
        $ledger($quiet, $q2, 'skipped_user_preference', null);

        $this->manager();
        $attention = $this->summary()['attention'];
        $this->assertSame(5, $attention['total']);
        $this->assertSame(
            [['evaluation_send_failed', $e->id], ['instructor_invitation_pending', $p1->id], ['missing_join_link', $p1->id], ['missing_join_link', $p2->id], ['instructor_invitation_pending', $p5->id]],
            array_map(fn ($i) => [$i['type'], $i['course_id']], $attention['items']),
        );
        [$eval, $inv, $link1, $link2, $inv5] = $attention['items'];

        $this->assertSame(['high', 1, '2026-12-09T09:00:00Z', 'evaluations'], [$eval['severity'], $eval['count'], $eval['due_at'], $eval['target']['tab']], 'only the real delivery failure');
        $this->assertSame('تعذّر إرسال 1 من دعوات التقييم', $eval['label_ar']);
        $this->assertNotContains($quiet->id, array_column($attention['items'], 'course_id'), 'a deliberate withhold is never a failure');
        $this->assertSame(['high', '2026-12-09T17:00:00Z', null, 'دعوة المدرّب بانتظار القبول'], [$inv['severity'], $inv['due_at'], $inv['occurrence_id'], $inv['label_ar']]);
        $this->assertSame(['high', $m1->id, '2026-12-09T17:00:00Z', null, $m1->id], [$link1['severity'], $link1['occurrence_id'], $link1['occurrence_starts_at'], $link1['target']['tab'], $link1['target']['occurrence_id']]);
        $this->assertSame(['medium', $m2->id, 'workshop'], [$link2['severity'], $link2['occurrence_id'], $link2['kind']]);
        $this->assertSame(['medium', 'لم يُحدَّد مدرّب للبرنامج'], [$inv5['severity'], $inv5['label_ar']]);

        // the period never applies; type does
        $this->assertSame(5, $this->summary(['from' => '2030-01-01'])['attention']['total']);
        $this->assertSame([$e->id, $p2->id], array_column($this->summary(['program_type' => 'workshop'])['attention']['items'], 'course_id'));

        // at most 20 items, `total` counts them all
        $q = $this->program('course', ['instructor_id' => $teacher->id]);
        for ($i = 0; $i < 21; $i++) {
            $this->meeting($q, $this->at('2026-12-08 13:00:00')->addMinutes($i));
        }
        $capped = $this->summary()['attention'];
        $this->assertSame(26, $capped['total']);
        $this->assertCount(20, $capped['items']);
    }

    public function test_sheet_pending_only_looks_back_a_bounded_number_of_days_and_never_lists_workshops(): void
    {
        $old    = $this->program('course');
        $this->meeting($old, $this->at(self::NOW)->subDays(40));            // ended 40 days ago, no sheet: history, not listed
        $recent = $this->program('course');
        $occ    = $this->meeting($recent, $this->at(self::NOW)->subDays(3)); // ended 3 days ago, no sheet: listed
        $workshop = $this->program('workshop');
        $this->meeting($workshop, $this->at(self::NOW)->subDays(2));         // a workshop has no sheet
        $withRow = $this->program('course');                                 // a course with a workshop row is a workshop
        DB::table('workshops')->insert(['course_id' => $withRow->id, 'title' => 'ورشة', 'slug' => 'w-'.$withRow->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->meeting($withRow, $this->at(self::NOW)->subDays(2));

        $this->manager();
        $sheets = collect($this->summary()['attention']['items'])->where('type', 'sheet_pending')->values();
        $this->assertSame([[$recent->id, $occ->id]], $sheets->map(fn ($i) => [$i['course_id'], $i['occurrence_id']])->all());

        config(['program_journey.dashboard_sheet_lookback_days' => 60]);
        $this->assertSame(2, collect($this->summary()['attention']['items'])->where('type', 'sheet_pending')->count(), 'the lookback is configurable');
    }

    // ── gate, query count ────────────────────────────────────────────────────

    public function test_the_gate_is_the_overview_gate(): void
    {
        $course = $this->program('course');
        $this->meeting($course, '2026-12-08 10:00:00');
        $this->enroll($course, 2);
        $perf = "/api/admin/programs-dashboard/programs/{$course->id}/performance";

        $delegate = $this->user('student');
        UserPermissionAssignment::query()->create([
            'user_id' => $delegate->id, 'permission_id' => Permission::query()->where('name', 'manage_programs')->value('id'),
            'state' => 'allow', 'scope_type' => 'global', 'source_type' => 'direct_admin',
        ]);
        foreach ([$this->user('programs_manager'), $delegate] as $actor) {
            Sanctum::actingAs($actor);
            $this->assertStringNotContainsString('@', $this->getJson(self::SUMMARY)->assertOk()->getContent());
            $this->assertStringNotContainsString('@', $this->getJson($perf)->assertOk()->getContent());
        }
        foreach ([$this->user('student'), $this->user('instructor')] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson(self::SUMMARY)->assertForbidden();
            $this->getJson($perf)->assertForbidden();
        }

        Sanctum::actingAs($this->user('programs_manager'));
        $plain = Course::withoutEvents(fn () => Course::factory()->create());
        $this->getJson("/api/admin/programs-dashboard/programs/{$plain->id}/performance")->assertNotFound();
        $cancelled = $this->program('course', ['status' => 'cancelled']);
        $this->meeting($cancelled, '2026-12-08 10:00:00');
        $this->getJson("/api/admin/programs-dashboard/programs/{$cancelled->id}/performance")->assertNotFound();
        $this->getJson(self::SUMMARY.'?from=2026-12-10&to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(self::SUMMARY.'?program_type=webinar')->assertUnprocessable()->assertJsonValidationErrors('program_type');
    }

    public function test_the_summary_query_count_does_not_grow_with_the_number_of_programs(): void
    {
        $teacher = $this->instructor();
        // fixed anchors: the last finished workshop, the live and the next meeting
        $anchor = $this->program('workshop', ['instructor_id' => $teacher->id, 'meeting_link' => self::LINK]);
        $this->meeting($anchor, '2026-12-09 08:00:00');
        $live = $this->program('workshop', ['instructor_id' => $teacher->id, 'meeting_link' => self::LINK]);
        $this->meeting($live, '2026-12-09 11:30:00');
        $next = $this->program('course', ['instructor_id' => $teacher->id]);
        $this->meeting($next, '2026-12-09 12:30:00');

        $seed = function (int $n) use ($teacher) {
            for ($i = 0; $i < $n; $i++) {
                $c = $this->program('course');
                $m = $this->meeting($c, $this->at('2026-12-01 10:00:00')->addHours($i));
                $this->meeting($c, $this->at('2026-12-10 10:00:00')->addHours($i));
                [$s] = $this->enroll($c, 1);
                $this->mark($m, $s, 'absent');
                $this->invite($c, $s, true, false, ['mail_withheld_at' => now(), 'mail_withheld_reason' => 'evaluation_paused']);
                $w = $this->program('workshop', ['instructor_id' => $teacher->id]);
                $this->meeting($w, $this->at('2026-12-05 10:00:00')->addHours($i));
            }
        };
        $count = function (array $q = []) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->summary($q);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->manager();
        $seed(1);
        $small = $count();
        $seed(4);
        $this->assertSame($small, $count());
    }
}
