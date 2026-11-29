<?php

namespace App\Services;

use App\Models\Task;
use Illuminate\Http\Request;

/**
 * The state change behind "the assignee accepts / declines a task", in ONE place.
 *
 * Both the management endpoints (Admin\TaskController::accept / reject, which also let admin roles act for the
 * assignee) and the member-safe own-work endpoints (Api\MyWorkTaskController) call it. Who may call, and which
 * acceptance states are allowed, is decided by the CALLER; this class only applies the change and writes the
 * activity-log entry, so the two routes can never record an acceptance differently. It also tells the person who assigned the task in
 * the current round (AssignmentNotifier), only when the acceptance state really changed.
 */
class TaskAcceptanceService
{
    public static function accept(Task $task, ?Request $request = null): Task
    {
        $before = (string) $task->acceptance_status;
        $task->update([
            'acceptance_status' => Task::ACCEPTANCE_ACCEPTED,
            'accepted_at'       => now(),
            'rejection_reason'  => null,
            'status'            => in_array($task->status, ['idea', 'under_review']) ? 'planning' : $task->status,
        ]);

        ActivityLogger::log('task.accepted', $task, [], $request);

        // Whoever assigned it in this round hears it, once: a repeated request, or the same action through the other route, finds the
        // state already accepted and changes (and announces) nothing.
        if ($before !== Task::ACCEPTANCE_ACCEPTED) {
            AssignmentNotifier::taskDecided('accepted', $task);
        }

        return $task;
    }

    public static function reject(Task $task, string $reason, ?Request $request = null): Task
    {
        $before = (string) $task->acceptance_status;
        $task->update([
            'acceptance_status' => Task::ACCEPTANCE_REJECTED,
            'rejection_reason'  => $reason,
            'rejected_at'       => now(),
        ]);

        ActivityLogger::log('task.rejected', $task, ['reason' => $reason], $request);

        if ($before !== Task::ACCEPTANCE_REJECTED) {
            AssignmentNotifier::taskDecided('rejected', $task, $reason);
        }

        return $task;
    }
}
