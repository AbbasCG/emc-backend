<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\NotificationLog;
use App\Models\ProgramOccurrence;
use App\Models\SessionLinkOpen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * The deploy-time backfill of legacy course sessions: how the operator decides `wall` or `utc` from real data BEFORE running it
 * (programs:probe-session-convention), that --dry-run writes nothing, that the run is idempotent and silent, and that the two
 * conventions really give different instants.
 */
class ProgramBackfillConventionTest extends TestCase
{
    use RefreshDatabase;

    /** A legacy session: the journey does not know it yet (its occurrence is removed after the model hook created one). */
    private function legacySession(string $startAt, string $endAt): CourseSession
    {
        $course  = Course::factory()->create(['status' => 'published', 'program_type' => 'course']);
        $session = CourseSession::create(['course_id' => $course->id, 'title' => 'لقاء', 'start_at' => $startAt, 'end_at' => $endAt, 'status' => 'published']);
        ProgramOccurrence::query()->delete();

        return $session;
    }

    private function opened(CourseSession $session, string $utcInstant): void
    {
        SessionLinkOpen::create([
            'session_id' => $session->id, 'session_type' => 'course_session', 'course_id' => $session->course_id,
            'user_id' => User::factory()->create()->id, 'opened_at' => $utcInstant,
        ]);
    }

    private function probe(): string
    {
        Artisan::call('programs:probe-session-convention');

        return Artisan::output();
    }

    public function test_the_probe_recognises_wall_clock_storage_from_real_link_opens(): void
    {
        // stored «20:00» but meant 20:00 Amsterdam (CET) = 19:00 UTC: the student opened at 18:55 UTC, i.e. 5 minutes early
        $this->opened($this->legacySession('2026-12-17 20:00:00', '2026-12-17 22:00:00'), '2026-12-17 18:55:00');

        $out = $this->probe();
        $this->assertStringContainsString('VERDICT: wall', $out);
        $this->assertStringContainsString('--convention=wall', $out);
    }

    public function test_known_real_appointments_decide_the_convention_without_any_link_open(): void
    {
        // winter (CET, UTC+1) and summer (CEST, UTC+2): stored «18:00», really held at 18:00 Amsterdam = wall clock
        $winter = $this->legacySession('2025-12-15 18:00:00', '2025-12-15 20:00:00');
        $summer = $this->legacySession('2025-06-16 18:00:00', '2025-06-16 20:00:00');
        Artisan::call('programs:probe-session-convention', ['--known' => ["{$winter->id}=2025-12-15 18:00", "{$summer->id}=2025-06-16 18:00"]]);
        $out = Artisan::output();
        $this->assertStringContainsString('Known appointments', $out);
        $this->assertStringContainsString('VERDICT: wall', $out);
        $this->assertSame(0, ProgramOccurrence::query()->count(), 'read-only');

        // the same stored value really held at 19:00 Amsterdam in winter = a real UTC instant (18:00 UTC)
        Artisan::call('programs:probe-session-convention', ['--known' => ["{$winter->id}=2025-12-15 19:00"]]);
        $this->assertStringContainsString('VERDICT: utc', Artisan::output());

        // one known appointment says wall and another says utc: no single flag
        Artisan::call('programs:probe-session-convention', ['--known' => ["{$winter->id}=2025-12-15 19:00", "{$summer->id}=2025-06-16 18:00"]]);
        $this->assertStringContainsString('VERDICT: mixed', Artisan::output());

        // a time that matches neither reading is reported, not counted as evidence for either
        Artisan::call('programs:probe-session-convention', ['--known' => ["{$winter->id}=2025-12-15 09:00"]]);
        $out = Artisan::output();
        $this->assertStringContainsString('neither', $out);
        $this->assertStringContainsString('VERDICT: unknown', $out);

        // a malformed value is refused
        $this->assertSame(\Illuminate\Console\Command::INVALID, Artisan::call('programs:probe-session-convention', ['--known' => ['abc']]));
    }

    public function test_the_probe_recognises_utc_storage_from_real_link_opens(): void
    {
        // stored «19:00» and really 19:00 UTC (= 20:00 Amsterdam): the student opened at 18:50 UTC
        $this->opened($this->legacySession('2026-12-17 19:00:00', '2026-12-17 21:00:00'), '2026-12-17 18:50:00');

        $this->assertStringContainsString('VERDICT: utc', $this->probe());
    }

    public function test_the_probe_refuses_a_single_flag_when_the_data_holds_both(): void
    {
        $this->opened($this->legacySession('2026-12-17 20:00:00', '2026-12-17 22:00:00'), '2026-12-17 18:55:00');
        $this->opened($this->legacySession('2026-12-18 19:00:00', '2026-12-18 21:00:00'), '2026-12-18 18:50:00');

        $out = $this->probe();
        $this->assertStringContainsString('VERDICT: mixed', $out);
        $this->assertStringContainsString('Do NOT run with one flag', $out);
    }

    public function test_the_probe_says_unknown_without_evidence_and_never_writes(): void
    {
        $this->legacySession('2026-12-17 20:00:00', '2026-12-17 22:00:00');

        $this->assertStringContainsString('VERDICT: unknown', $this->probe());
        $this->assertSame(0, ProgramOccurrence::query()->count());
    }

    public function test_an_opening_late_after_the_start_fits_neither_reading_and_is_not_evidence(): void
    {
        // wall reading starts 19:00Z (window 18:45-19:40), utc reading starts 20:00Z (window 19:45-20:40): 19:42 is in neither
        $this->opened($this->legacySession('2026-12-17 20:00:00', '2026-12-17 22:00:00'), '2026-12-17 19:42:00');

        $out = $this->probe();
        $this->assertStringContainsString('VERDICT: unknown', $out);
    }

    public function test_dry_run_writes_nothing_and_the_real_run_is_idempotent_and_silent(): void
    {
        $this->legacySession('2026-12-17 20:00:00', '2026-12-17 22:00:00');

        Artisan::call('programs:backfill-occurrences', ['--convention' => 'wall', '--dry-run' => true]);
        $this->assertSame(0, ProgramOccurrence::query()->count(), 'dry-run must write nothing');
        $this->assertStringContainsString('created 1', Artisan::output());

        Artisan::call('programs:backfill-occurrences', ['--convention' => 'wall']);
        $this->assertSame(1, ProgramOccurrence::query()->count());
        $first = ProgramOccurrence::query()->firstOrFail();
        $this->assertSame('2026-12-17 19:00:00', $first->starts_at->format('Y-m-d H:i:s'));   // wall: 20:00 CET -> 19:00 UTC

        Artisan::call('programs:backfill-occurrences', ['--convention' => 'wall']);
        $this->assertSame(1, ProgramOccurrence::query()->count());
        $this->assertSame($first->revision, ProgramOccurrence::query()->firstOrFail()->revision, 'a second run changes nothing');
        $this->assertSame(0, NotificationLog::query()->count(), 'the backfill never sends mail');
    }

    public function test_the_two_conventions_give_different_instants_and_the_second_run_corrects_only_what_differs(): void
    {
        $this->legacySession('2026-12-17 20:00:00', '2026-12-17 22:00:00');

        Artisan::call('programs:backfill-occurrences', ['--convention' => 'utc', '--without-states' => true]);
        $this->assertSame('2026-12-17 20:00:00', ProgramOccurrence::query()->firstOrFail()->starts_at->format('Y-m-d H:i:s'));

        Artisan::call('programs:backfill-occurrences', ['--convention' => 'wall', '--without-states' => true]);
        $occ = ProgramOccurrence::query()->firstOrFail();
        $this->assertSame('2026-12-17 19:00:00', $occ->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, $occ->revision, 'the corrected instant bumps the revision once');
        $this->assertSame(1, ProgramOccurrence::query()->count());
    }

    public function test_an_invalid_convention_is_refused(): void
    {
        $this->assertSame(2, Artisan::call('programs:backfill-occurrences', ['--convention' => 'local']));
    }
}
