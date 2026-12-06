<?php

namespace App\Console\Commands;

use App\Services\ProgramEvaluationService;
use Illuminate\Console\Command;

/**
 * Sends the post-program evaluation invitations. Scheduled every five minutes, so an approval that arrives late is picked up on the
 * next run. Everything is re-evaluated from the CURRENT schedule / status / attendance sheets on every run; running it twice (or two
 * runs at once) never sends a participant a second invitation.
 *
 * Never retroactive: a program whose last meeting was recorded only AFTER it ended (a backfilled past program) is not evaluated; the
 * command says how many programs were left out because of that. The central email pause DELAYS the invitations (they go out on a later
 * run once it is lifted); a person who switched the mail off is recorded as skipped and not asked again.
 */
class SendProgramEvaluationsCommand extends Command
{
    protected $signature = 'programs:send-evaluations
                            {--dry-run : List what would be sent and write / send nothing}
                            {--course= : Only this program (course id)}';

    protected $description = 'Send the evaluation invitation to everyone confirmed present at a finished program whose attendance sheets are approved.';

    public function handle(ProgramEvaluationService $service): int
    {
        $course = $this->option('course');
        if ($course !== null && (! ctype_digit((string) $course) || (int) $course < 1)) {
            $this->error('--course must be a program (course) id.');

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $stats  = $service->run($course !== null ? (int) $course : null, $dryRun);

        foreach ($stats['skipped'] as $courseId => $reason) {
            $this->line("skipped course #{$courseId}: {$reason}");
        }
        $this->info(($dryRun ? '[dry-run] ' : '')."programs checked: {$stats['courses']}, ready: {$stats['eligible']}, "
            .($dryRun
                ? "would invite: {$stats['recipients']}"
                : "invited: {$stats['sent']}, already invited: {$stats['duplicates']}, failed: {$stats['failed']}, "
                    ."delayed (email paused): {$stats['delayed']}, opted out: {$stats['opted_out']}, no longer qualifying: {$stats['dropped']}"));
        $this->line("programs skipped because their meetings were recorded after they ended (no retroactive invitations): {$stats['retroactive']}");

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
