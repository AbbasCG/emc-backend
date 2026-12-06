<?php

namespace App\Console\Commands;

use App\Models\ProgramNotification;
use App\Models\ProgramScheduleState;
use App\Services\ProgramLifecycle;
use App\Services\ProgramNotificationSender;
use Illuminate\Console\Command;

/**
 * The safety net under the queued program mail (scheduled every 10 minutes).
 *
 *   1. an announcement that was never made (the queue was down when the schedule was confirmed / changed, or the job died) is made now;
 *   2. ledger rows left `pending` or `failed` for longer than the threshold that never reached the mail queue are delivered again,
 *      up to ProgramNotificationSender::MAX_ATTEMPTS times each (a message the mail queue itself failed to send is the mail queue's).
 *
 * The ledger's UNIQUE keys and the claim on each row make it safe to run while workers are busy and safe to run twice.
 * Evaluation invitations are not replayed here (their link cannot be rebuilt); their own command retries them.
 */
class ReconcileProgramNotificationsCommand extends Command
{
    protected $signature = 'programs:reconcile-notifications
                            {--minutes= : Rows / announcements older than this many minutes are picked up (default: config program_journey.reconcile_after_minutes)}
                            {--limit=500 : Most ledger rows to deliver in one run}
                            {--dry-run : Show what would be picked up and change nothing}';

    protected $description = 'Re-send program mail left pending/failed, and make announcements that never happened.';

    private const REPLAYABLE = [ProgramLifecycle::TYPE_CONFIRMED, ProgramLifecycle::TYPE_UPDATED, ProgramLifecycle::TYPE_REGISTRATION];

    public function handle(ProgramLifecycle $lifecycle): int
    {
        $minutes = max(1, (int) ($this->option('minutes') ?: config('program_journey.reconcile_after_minutes', 10)));
        $limit   = max(1, (int) $this->option('limit'));
        $dryRun  = (bool) $this->option('dry-run');
        $cutoff  = now()->subMinutes($minutes);

        // 1. announcements that are due but were never made
        $due = ProgramScheduleState::query()
            ->whereNotNull('confirmed_at')
            ->where('updated_at', '<=', $cutoff->clone()->subMinutes(max(0, (int) config('program_journey.announce_delay_minutes', 0))))
            ->where(function ($q) {
                $q->where('announced_version', 0)
                    ->orWhereNull('announced_hash')
                    ->orWhereColumn('announced_hash', '!=', 'schedule_hash')
                    ->orWhereRaw('COALESCE(announced_instructor_user_id, 0) != COALESCE(instructor_user_id, 0)');
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('course_id');

        $announced = 0;
        foreach ($due as $courseId) {
            $this->line(($dryRun ? '[dry-run] would announce' : 'announcing')." course #{$courseId}");
            if (! $dryRun) {
                $announced += $lifecycle->announce((int) $courseId);
            }
        }

        // 2. ledger rows that never reached the mail queue
        $stale = ProgramNotification::query()
            ->whereIn('status', [ProgramNotification::PENDING, ProgramNotification::FAILED])
            ->whereNull('notification_log_id')
            ->where('attempts', '<', ProgramNotificationSender::MAX_ATTEMPTS)
            ->where('updated_at', '<=', $cutoff)
            ->whereIn('type', self::REPLAYABLE)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $result = ['delivered' => 0, 'skipped' => 0, 'failed' => 0, 'busy' => 0];
        if (! $dryRun && $stale->isNotEmpty()) {
            $result = $lifecycle->deliverRows($stale->all(), $minutes);
        }

        $exhausted = ProgramNotification::query()
            ->where('status', ProgramNotification::FAILED)
            ->whereNull('notification_log_id')
            ->where('attempts', '>=', ProgramNotificationSender::MAX_ATTEMPTS)
            ->whereIn('type', self::REPLAYABLE)
            ->count();

        $this->info(sprintf(
            '%sannouncements due: %d (rows created %d); stale rows: %d (delivered %d, skipped %d, failed again %d, busy %d); gave up after %d attempts: %d',
            $dryRun ? '[dry-run] ' : '', $due->count(), $announced, $stale->count(), $result['delivered'], $result['skipped'], $result['failed'], $result['busy'],
            ProgramNotificationSender::MAX_ATTEMPTS, $exhausted,
        ));

        return self::SUCCESS;
    }
}
