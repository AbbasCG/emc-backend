<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Services\ProgramLifecycle;
use App\Support\ProgramPublication;
use Illuminate\Console\Command;

/**
 * Makes every already-running program «confirmed and announced» WITHOUT sending anything.
 *
 * Programs that were published, finance-approved and given an instructor before the program journey existed have no
 * program_schedule_states row. Without one, the first edit after deploy would look like a first confirmation and mail the instructor
 * a fresh «اعتُمد الجدول», and the registrants would hear nothing. Seeding records what is true today (confirmed_at, hash, snapshot,
 * instructor) as the announced schedule, plus a ledger row of type confirm with status `skipped` («backfilled»), so the first real
 * edit sends a correct UPDATE (previous vs new) to the instructor and the active registrants.
 *
 * Run it AFTER `programs:backfill-occurrences` (that command runs it for you). Idempotent; --dry-run writes nothing. It never sends mail
 * and never touches a program that is not confirmable (draft, finance pending, no instructor, no valid schedule): those are listed.
 */
class SeedProgramScheduleStatesCommand extends Command
{
    protected $signature = 'programs:seed-schedule-states
                            {--dry-run : Show what would happen and write nothing}';

    protected $description = 'Record the schedule of already-running programs as confirmed and announced, silently (no mail), so the first edit sends an update.';

    public function handle(ProgramLifecycle $lifecycle): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $counts = ['seeded' => 0, 'would_seed' => 0, 'already' => 0, 'skipped' => 0];
        $reasons = [];

        Course::query()->whereIn('status', ProgramPublication::PUBLISHED_STATUSES)->orderBy('id')->each(function (Course $course) use ($lifecycle, $dryRun, &$counts, &$reasons) {
            $result = $lifecycle->seedConfirmedState($course, $dryRun);
            if (str_starts_with($result, 'skipped')) {
                $counts['skipped']++;
                $reasons[$result] = ($reasons[$result] ?? 0) + 1;

                return;
            }
            $counts[$result]++;
            if (in_array($result, ['seeded', 'would_seed'], true)) {
                $this->line(($dryRun ? '[dry-run] would seed' : 'seeded')." course #{$course->id}");
            }
        });

        $this->info(sprintf(
            '%sSchedule states: %s %d, already seeded %d, not confirmable %d',
            $dryRun ? '[dry-run] ' : '',
            $dryRun ? 'would seed' : 'seeded',
            $dryRun ? $counts['would_seed'] : $counts['seeded'],
            $counts['already'],
            $counts['skipped'],
        ));
        foreach ($reasons as $reason => $n) {
            $this->line("  {$reason}: {$n}");
        }

        return self::SUCCESS;
    }
}
