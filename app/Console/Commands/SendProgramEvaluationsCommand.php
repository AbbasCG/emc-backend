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
 *
 * Round 6: a program whose own evaluation is paused, cancelled or expired is listed as «skipped course #N: evaluation_paused |
 * evaluation_cancelled | evaluation_expired» (in a dry run too) and gets nothing. A mail withheld at send time because its program was
 * paused is sent again, once, on the first run after the program is reopened.
 *
 * Round 8: automatic sending is OFF until program_journey.evaluations_auto_send (PROGRAM_EVALUATIONS_AUTO_SEND) is true. While it is
 * false the scheduler skips this command (routes/console.php), and a real run refuses (exit 1, nothing written or sent) unless `--force`
 * is given: a deliberate manual run by someone who reviewed `--dry-run`, which is always allowed. This command is the ONLY place that
 * issues invitations (ProgramEvaluationService::run → issueOutcome / reissueOutcome); mails of invitations already issued and queued
 * (SendLoggedEmailJob) are not affected, the per-program control still decides at send time.
 */
class SendProgramEvaluationsCommand extends Command
{
    protected $signature = 'programs:send-evaluations
                            {--dry-run : List what would be sent and write / send nothing}
                            {--course= : Only this program (course id)}
                            {--force : Run for real even while automatic sending (PROGRAM_EVALUATIONS_AUTO_SEND) is off}';

    protected $description = 'Send the evaluation invitation to everyone confirmed present at a finished program whose attendance sheets are approved.';

    public function handle(ProgramEvaluationService $service): int
    {
        $course = $this->option('course');
        if ($course !== null && (! ctype_digit((string) $course) || (int) $course < 1)) {
            $this->error('--course must be a program (course) id.');

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! config('program_journey.evaluations_auto_send', false) && ! $this->option('force')) {
            $this->error('Evaluation sending is switched off (PROGRAM_EVALUATIONS_AUTO_SEND=false): nothing was issued or sent. '
                .'Review `programs:send-evaluations --dry-run` first, then turn the switch on, or run once on purpose with --force.');

            return self::FAILURE;
        }

        $stats  = $service->run($course !== null ? (int) $course : null, $dryRun);

        foreach ($stats['skipped'] as $courseId => $reason) {
            $this->line("skipped course #{$courseId}: {$reason}");
        }
        $this->info(($dryRun ? '[dry-run] ' : '')."programs checked: {$stats['courses']}, ready: {$stats['eligible']}, "
            .($dryRun
                ? "would invite: {$stats['recipients']}, would re-send (withheld while paused): {$stats['would_resend']}"
                : "invited: {$stats['sent']}, already invited: {$stats['duplicates']}, failed: {$stats['failed']}, "
                    ."delayed (email paused): {$stats['delayed']}, opted out: {$stats['opted_out']}, no longer qualifying: {$stats['dropped']}, "
                    ."re-sent after reopening: {$stats['resent']}"));
        if ($stats['withheld_waiting'] > 0) {
            $this->line("withheld invitations waiting for their program to be reopened: {$stats['withheld_waiting']}");
        }
        if ($stats['withheld_final'] > 0) {
            $this->line(($dryRun ? '[dry-run] would close' : 'closed')." withheld invitations whose program was cancelled, expired or unpublished: {$stats['withheld_final']}");
        }
        $this->line("programs skipped because their meetings were recorded after they ended (no retroactive invitations): {$stats['retroactive']}");

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
