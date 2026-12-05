<?php

namespace App\Jobs;

use App\Services\ProgramLifecycle;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Delivers one chunk of ledger rows (queue `emails`): each row is claimed, built from the current schedule and handed to the
 * exactly-once sender. Safe to run twice (a claimed row is not claimed again) and safe to lose (`programs:reconcile-notifications`
 * delivers rows a dead worker left `pending`).
 */
class DeliverProgramNotificationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    /** @param  list<int>  $notificationIds */
    public function __construct(public readonly array $notificationIds)
    {
    }

    public function handle(ProgramLifecycle $lifecycle): void
    {
        $result = $lifecycle->deliverRows($this->notificationIds);

        if ($result['failed'] > 0) {
            Log::warning('program.delivery.chunk_has_failures', $result);
        }
    }
}
