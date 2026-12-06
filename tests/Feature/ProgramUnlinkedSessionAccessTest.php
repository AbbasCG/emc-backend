<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\ProgramJoinAttempt;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Support\ProgramLinks;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A curriculum session that already existed before the program journey (no program meeting yet), before and after
 * `programs:backfill-occurrences`:
 *   - before: the eligible participant keeps the way in they had (the raw link on learn / sessions / calendar, open-link works),
 *     and nothing counts as an EMC join attempt;
 *   - after: every surface carries the EMC page of THAT meeting, the link is gone, and POST .../join answers 200 and counts ONE attempt;
 *   - a session the backfill cannot link (invalid times) keeps its link even after the backfill.
 * And the session lists read the join paths in one batch: the query count does not grow with the number of rows.
 */
class ProgramUnlinkedSessionAccessTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://meet.example.test/curriculum-room-secret-777';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed([RoleSeeder::class, PermissionSeeder::class]);
        config(['program_journey.frontend_url' => 'https://app.emc.test']);
    }

    private function course(): Course
    {
        $user    = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        $profile = Instructor::query()->create(['user_id' => $user->id, 'name' => $user->name, 'title' => 'مدرب']);

        return Course::withoutEvents(fn () => Course::factory()->create([
            'status' => 'published', 'program_type' => 'course', 'capacity' => 20, 'registration_open' => true, 'instructor_id' => $profile->id,
        ]));
    }

    private function student(Course ...$courses): User
    {
        $student = User::factory()->create(['role' => 'student', 'is_active' => true, 'email_verified_at' => now()->subDay()]);
        foreach ($courses as $course) {
            $this->enroll($student, $course);
        }

        return $student;
    }

    private function enroll(User $student, Course $course): void
    {
        Registration::withoutEvents(fn () => Registration::query()->create([
            'user_id' => $student->id, 'course_id' => $course->id, 'full_name' => $student->name, 'email' => $student->email,
            'phone' => '0500000000', 'status' => 'registered',
        ]));
    }

    private function curriculumSession(Course $course, array $over = []): CourseSession
    {
        return CourseSession::create(array_merge([
            'course_id' => $course->id, 'title' => 'لقاء المنهج', 'start_at' => now()->addMinutes(5), 'end_at' => now()->addHour(),
            'meeting_link' => self::LINK, 'status' => 'scheduled', 'is_visible' => true,
        ], $over));
    }

    /** @return array<string, mixed> the row of this curriculum session in a session list */
    private function row(array $rows, CourseSession $session): array
    {
        $row = collect($rows)->first(fn ($r) => ($r['source_type'] ?? $r['type'] ?? null) === 'course_session' && (int) $r['id'] === (int) $session->id);
        $this->assertNotNull($row, "course session #{$session->id} missing from the list");

        return $row;
    }

    private function calendarEvent(CourseSession $session): array
    {
        $range = '?start_date='.now()->subDay()->toDateString().'&end_date='.now()->addDays(3)->toDateString();
        $event = collect($this->getJson("/api/calendar/events{$range}")->assertOk()->json('data'))->firstWhere('id', "course_session_{$session->id}");
        $this->assertNotNull($event, 'the curriculum session is missing from the calendar');

        return $event;
    }

    public function test_an_existing_curriculum_session_keeps_its_link_before_the_backfill_and_joins_through_emc_after_it(): void
    {
        $course    = $this->course();
        $session   = $this->curriculumSession($course);
        $unlinkable = $this->curriculumSession($course, ['title' => 'لقاء بلا وقت صالح', 'start_at' => now()->addDays(2), 'end_at' => now()->addDays(2)->subHour()]);
        $student   = $this->student($course);
        $this->assertSame(0, ProgramOccurrence::query()->count());

        Sanctum::actingAs($student);

        // ── before the backfill: no program meeting, the participant keeps the link on every surface ──
        $learn = $this->getJson("/api/student/courses/{$course->id}/learn")->assertOk();
        $learnRow = collect($learn->json('data.sessions'))->firstWhere('id', $session->id);
        $this->assertSame(self::LINK, $learnRow['meeting_link']);
        $this->assertNull($learnRow['join_url']);

        $listRow = $this->row($this->getJson('/api/student/sessions')->assertOk()->json('data'), $session);
        $this->assertSame(self::LINK, $listRow['meeting_link']);
        $this->assertNull($listRow['join_url']);

        $event = $this->calendarEvent($session);
        $this->assertStringContainsString('curriculum-room-secret-777', json_encode($event));

        $this->postJson("/api/student/sessions/{$session->id}/open-link")->assertOk()->assertJsonPath('meeting_url', self::LINK);
        $this->assertSame(0, ProgramJoinAttempt::query()->count(), 'a legacy open is not an EMC join attempt');

        // ── the backfill links it (and cannot link the session with invalid times) ──
        $this->artisan('programs:backfill-occurrences', ['--convention' => 'utc'])->assertSuccessful();
        $occurrence = ProgramOccurrence::query()->where('course_session_id', $session->id)->firstOrFail();
        $this->assertFalse(ProgramOccurrence::query()->where('course_session_id', $unlinkable->id)->exists());
        $joinPage = ProgramLinks::programUrl($course).'/sessions/'.$occurrence->code;

        // ── after the backfill: the EMC page everywhere, never the link ──
        $learn = $this->getJson("/api/student/courses/{$course->id}/learn")->assertOk();
        $learnRow = collect($learn->json('data.sessions'))->firstWhere('id', $session->id);
        $this->assertNull($learnRow['meeting_link']);
        $this->assertSame($joinPage, $learnRow['join_url']);

        $list = $this->getJson('/api/student/sessions')->assertOk();
        $listRow = $this->row($list->json('data'), $session);
        $this->assertNull($listRow['meeting_link']);
        $this->assertSame($joinPage, $listRow['join_url']);

        $event = $this->calendarEvent($session);
        $this->assertStringNotContainsString('curriculum-room-secret-777', json_encode($event));
        $this->assertStringContainsString($occurrence->code, json_encode($event, JSON_UNESCAPED_SLASHES));

        $this->postJson("/api/student/sessions/{$session->id}/open-link")->assertStatus(409)->assertJsonPath('code', 'USE_PROGRAM_JOIN')
            ->assertJsonPath('join_url', $joinPage);

        // the EMC path works and counts ONE attempt however many times it is used
        $this->postJson("/api/programs/{$course->slug}/sessions/{$occurrence->code}/join")->assertOk()->assertJsonPath('url', self::LINK);
        $this->postJson("/api/programs/{$course->slug}/sessions/{$occurrence->code}/join")->assertOk();
        $attempt = ProgramJoinAttempt::query()->sole();
        $this->assertSame((int) $occurrence->id, (int) $attempt->occurrence_id);
        $this->assertSame(2, (int) $attempt->attempts_count);
        $this->assertSame((int) $student->id, (int) $attempt->user_id);

        // ── the session the backfill could not link keeps the participant's way in ──
        $this->assertSame(self::LINK, $this->row($list->json('data'), $unlinkable)['meeting_link']);
        $this->assertNull($this->row($list->json('data'), $unlinkable)['join_url']);
        $this->assertSame(self::LINK, collect($learn->json('data.sessions'))->firstWhere('id', $unlinkable->id)['meeting_link']);
        $this->postJson("/api/student/sessions/{$unlinkable->id}/open-link")->assertOk()->assertJsonPath('meeting_url', self::LINK);
        $this->assertSame(1, ProgramJoinAttempt::query()->count());
    }

    public function test_the_reminder_of_an_unlinked_session_keeps_its_link_and_after_the_backfill_carries_the_emc_page(): void
    {
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\SendLoggedEmailJob::class]);
        $course  = $this->course();
        $session = $this->curriculumSession($course, ['start_at' => now()->addHours(24), 'end_at' => now()->addHours(25)]);
        $student = $this->student($course);
        $mails = function (): array {
            $out = [];
            foreach (\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SendLoggedEmailJob::class) as $job) {
                $out[] = $job->mailable->render();
            }

            return $out;
        };

        $this->artisan('emc:send-session-reminders')->assertSuccessful();
        $before = $mails();
        $this->assertCount(1, $before);
        $this->assertStringContainsString('curriculum-room-secret-777', $before[0], 'no program meeting: the reminder keeps the way in');

        // after the backfill the same reminder (a new window key: the dedupe log is per window) carries the EMC page only
        \App\Models\NotificationLog::query()->delete();
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\SendLoggedEmailJob::class]);
        $this->artisan('programs:backfill-occurrences', ['--convention' => 'utc', '--without-states' => true])->assertSuccessful();
        $code = ProgramOccurrence::query()->where('course_session_id', $session->id)->value('code');
        $this->artisan('emc:send-session-reminders')->assertSuccessful();
        $after = $mails();
        $this->assertCount(1, $after);
        $this->assertStringNotContainsString('curriculum-room-secret-777', $after[0]);
        $this->assertStringContainsString(ProgramLinks::programUrl($course).'/sessions/'.$code, $after[0]);
        $this->assertNotNull($student->id);
    }

    public function test_an_outsider_never_gets_the_link_of_an_unlinked_session(): void
    {
        $course  = $this->course();
        $session = $this->curriculumSession($course);
        $outsider = $this->student();   // not enrolled

        Sanctum::actingAs($outsider);
        $this->postJson("/api/student/sessions/{$session->id}/open-link")->assertForbidden();
        $this->getJson("/api/student/courses/{$course->id}/learn")->assertForbidden();
        $this->assertStringNotContainsString('curriculum-room-secret-777', $this->getJson('/api/student/sessions')->assertOk()->getContent());
    }

    public function test_a_public_calendar_event_of_a_program_the_viewer_is_not_in_carries_no_link_even_in_its_free_text(): void
    {
        // the calendar of a non-learner staff role lists the publicly scheduled live sessions; a session with no program meeting is not
        // concealed by the join-path rule, so the «not enrolled» filter must take the link out of its free text too
        $course = $this->course();
        $lms = \App\Models\LmsSession::create([
            'course_id' => $course->id, 'title' => 'live', 'session_date' => now()->addDay()->toDateString(), 'start_time' => '10:00', 'end_time' => '11:00',
            'status' => 'scheduled', 'meeting_url' => self::LINK, 'location' => 'https://us02web.zoom.us/j/5551234567',
            'description' => 'ننضم عبر https://us02web.zoom.us/j/5551234567 ثم نبدأ',
        ]);
        $hr = User::factory()->create(['role' => 'hr_manager', 'is_active' => true]);

        Sanctum::actingAs($hr);
        $range = '?start_date='.now()->toDateString().'&end_date='.now()->addDays(3)->toDateString();
        $response = $this->getJson("/api/calendar/events{$range}")->assertOk();
        $event = collect($response->json('data'))->firstWhere('id', "lms_session_{$lms->id}");
        $this->assertNotNull($event, 'the public session is listed');
        $this->assertNull($event['meeting_link']);
        $this->assertNull($event['location']);
        $this->assertStringNotContainsString('zoom.us', (string) $event['description']);
        $this->assertStringNotContainsString('curriculum-room-secret-777', $response->getContent());
    }

    // ── N+1: the join paths of a list are read in one batch ─────────────────

    /** Builds $n courses (the student is enrolled in each), each with one linked and one unlinked curriculum session. */
    private function rows(User $student, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $course = $this->course();
            $this->enroll($student, $course);
            $linked = $this->curriculumSession($course, ['start_at' => now()->addDay()->addMinutes($i), 'end_at' => now()->addDay()->addHour()]);
            $this->curriculumSession($course, ['start_at' => now()->addDays(2)->addMinutes($i), 'end_at' => now()->addDays(2)->addHour()]);
            ProgramOccurrence::query()->create([
                'course_id' => $course->id, 'code' => strtoupper(substr(md5($course->id.'-'.$linked->id), 0, 10)), 'sequence' => 1,
                'course_session_id' => $linked->id, 'starts_at' => $linked->start_at, 'ends_at' => $linked->end_at,
                'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
            ]);
        }
    }

    /** Queries one GET runs; with $table, only those that read that table. */
    private function queriesOf(string $url, ?string $table = null): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $table === null ? count($log) : count(array_filter($log, fn (string $q) => str_contains($q, '"'.$table.'"')));
    }

    public function test_the_session_lists_do_not_add_queries_per_row(): void
    {
        $student = $this->student();
        $range   = '?start_date='.now()->toDateString().'&end_date='.now()->addDays(5)->toDateString();
        $urls    = ['/api/student/sessions', '/api/student/upcoming-sessions', "/api/calendar/events{$range}"];
        // the dashboard and the registrations list also compute per-course progress / access eligibility (reads that predate this work and
        // are not about links): there only the join-link reads are counted
        $linkOnly = ['/api/student/dashboard', '/api/student/registrations'];

        $this->rows($student, 2);
        Sanctum::actingAs($student);
        $this->getJson('/api/student/sessions')->assertOk();   // warm-up: framework / permission caches, not per-row work
        $small = array_map(fn ($u) => $this->queriesOf($u), $urls);
        $smallLink = array_map(fn ($u) => $this->queriesOf($u, 'program_occurrences'), $linkOnly);
        $this->assertCount(4, $this->getJson('/api/student/sessions')->json('data'));

        $this->rows($student, 4);   // three times the rows (6 courses, 12 sessions)
        $large = array_map(fn ($u) => $this->queriesOf($u), $urls);
        $largeLink = array_map(fn ($u) => $this->queriesOf($u, 'program_occurrences'), $linkOnly);
        $this->assertCount(12, $this->getJson('/api/student/sessions')->json('data'));

        foreach ($urls as $i => $url) {
            $this->assertSame($small[$i], $large[$i], "{$url}: {$small[$i]} queries for 2 courses, {$large[$i]} for 6 (something is read per row)");
            $this->assertLessThanOrEqual(3, $this->queriesOf($url, 'program_occurrences'), "{$url}: join paths are not read in one batch");
        }
        foreach ($linkOnly as $i => $url) {
            $this->assertSame($smallLink[$i], $largeLink[$i], "{$url}: program meeting reads grow with the rows");
            $this->assertLessThanOrEqual(2, $largeLink[$i], "{$url}: program meetings are not read in one batch");
        }
    }

    public function test_the_learning_page_does_not_add_queries_per_session(): void
    {
        $course  = $this->course();
        $student = $this->student($course);
        $make = function (int $n) use ($course) {
            for ($i = 0; $i < $n; $i++) {
                $s = $this->curriculumSession($course, ['start_at' => now()->addDays(3 + $i), 'end_at' => now()->addDays(3 + $i)->addHour()]);
                if ($i % 2 === 0) {
                    ProgramOccurrence::query()->create([
                        'course_id' => $course->id, 'code' => strtoupper(substr(md5('l-'.$s->id), 0, 10)), 'sequence' => $s->id,
                        'course_session_id' => $s->id, 'starts_at' => $s->start_at, 'ends_at' => $s->end_at,
                        'schedule_timezone' => 'Europe/Amsterdam', 'status' => 'scheduled', 'revision' => 0,
                    ]);
                }
            }
        };

        $make(2);
        Sanctum::actingAs($student);
        $url = "/api/student/courses/{$course->id}/learn";
        $this->getJson($url)->assertOk();
        $small = $this->queriesOf($url);
        $make(4);
        $large = $this->queriesOf($url);
        $this->assertCount(6, $this->getJson($url)->json('data.sessions'));

        $this->assertSame($small, $large, "learn: {$small} queries for 2 sessions, {$large} for 6");
    }
}
