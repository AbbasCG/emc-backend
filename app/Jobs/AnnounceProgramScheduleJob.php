<?php

namespace App\Jobs;

use App\Models\ProgramScheduleState;
use App\Services\ProgramLifecycle;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * «أبلِغ الناس بجدول هذا البرنامج»: runs OUTSIDE the administrator's request (queue `emails`).
 *
 * It is queued with a short delay (config program_journey.announce_delay_minutes) and, when it runs, works against the LATEST state: a
 * burst of saves leaves several of these jobs behind, the first one announces the final schedule and the others find nothing left
 * to say. While the state is still being changed (the last change is younger than the delay) the job waits again, so ten quick saves
 * are one announcement.
 */
class AnnounceProgramScheduleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Enough re-checks to outlast a long editing session; the last attempt announces whatever the state is. */
    public int $tries = 8;

    /** @var array<int, int> */
    public array $backoff = [60, 180, 600];

    public function __construct(public readonly int $courseId)
    {
    }

    public function handle(ProgramLifecycle $lifecycle): void
    {
        $delay = max(0, (int) config('program_journey.announce_delay_minutes', 0));

        if ($delay > 0 && $this->job !== null && $this->attempts() < $this->tries) {
            $changedAt = ProgramScheduleState::query()->where('course_id', $this->courseId)->value('updated_at');
            if ($changedAt !== null && \Illuminate\Support\Carbon::parse($changedAt)->gt(now()->subMinutes($delay))) {
                $this->release(max(15, (int) \Illuminate\Support\Carbon::parse($changedAt)->addMinutes($delay)->diffInSeconds(now(), true) + 1));

                return;   // still being edited: look again once it has been quiet for the whole delay
            }
        }

        $created = $lifecycle->announce($this->courseId);
        if ($created > 0) {
            Log::info('program.announce.queued', ['course_id' => $this->courseId, 'recipients' => $created]);
        }
    }
}
