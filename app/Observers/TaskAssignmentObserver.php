<?php

namespace App\Observers;

use App\Models\Task;
use App\Models\User;
use App\Services\AssignmentNotifier;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records who handed a task over (the ASSIGNMENT ROUND) and tells the new assignee in the notification centre.
 *
 * WHY AN OBSERVER: tasks.assigned_to is written by create (with an assignee, and the child tasks of a collective task), edit, reassign,
 * claim, a meeting action item turned into a task, and the AI task tool. Hooking the model keeps the rule in one place and covers
 * every writer. Authorization stays in those callers, so a refused request never reaches the write and never notifies.
 *
 * A ROUND begins when the assignee changes, or when the same person is asked to accept again (acceptance_status becomes `pending`):
 *   saving  -> tasks.assigned_by_id = the signed-in person whose request is running (NULL outside a request), tasks.assigned_at = now
 *              (microseconds); un-assigning clears both.
 *   saved   -> after the commit, the NEW assignee is told (task_assigned). Re-saving a task, changing its priority, or an edit that keeps
 *              the same assignee and the same acceptance state starts no round and sends nothing.
 *
 * Skipped quietly: an assignee who is gone or inactive, and a person assigning the task to themselves (they already know).
 * The notification key is per round, so a retry dedups but a later real assignment to the same person notifies again.
 */
class TaskAssignmentObserver
{
    /** @var array<int, true> objects whose current save begins a round (keyed by spl_object_id) */
    private static array $beginning = [];

    public function saving(Task $task): void
    {
        // A save that aborted after an earlier `saving` (a database error, a rolled-back transaction) must not leave a flag behind for a
        // later, unrelated save that reuses the same object id.
        unset(self::$beginning[spl_object_id($task)]);

        $assigneeChanged = $task->isDirty('assigned_to');

        if ($task->assigned_to === null) {
            if ($assigneeChanged) {
                $task->assigned_by_id = null;
                $task->assigned_at = null;
            }

            return;
        }

        $mustAcceptAgain = $task->isDirty('acceptance_status') && $task->acceptance_status === Task::ACCEPTANCE_PENDING;
        if (! $assigneeChanged && ! $mustAcceptAgain) {
            return;
        }

        $task->assigned_by_id = AssignmentNotifier::actorId();
        $task->assigned_at = now()->format('Y-m-d H:i:s.u');
        self::$beginning[spl_object_id($task)] = true;
    }

    public function saved(Task $task): void
    {
        $key = spl_object_id($task);
        if (! isset(self::$beginning[$key])) {
            return;
        }
        unset(self::$beginning[$key]);
        // Belt and braces: the round columns really changed in THIS save (or the row was just created).
        if (! $task->wasRecentlyCreated && ! $task->wasChanged('assigned_at')) {
            return;
        }

        // The parent of a collective task is only a container: each member is told through their own task.
        if (AssignmentNotifier::isSilent()) {
            return;
        }

        // Captured now: the model instance may be changed again before commit.
        $awaiting = (string) $task->acceptance_status === Task::ACCEPTANCE_PENDING;
        $taskId = (int) $task->getKey();
        $title = (string) $task->title;
        $assigneeId = (int) $task->assigned_to;
        $assignerId = $task->assigned_by_id !== null ? (int) $task->assigned_by_id : null;
        $round = AssignmentNotifier::roundRef($task->getAttribute('assigned_at'));
        $actorId = $assignerId;

        DB::afterCommit(function () use ($taskId, $title, $assigneeId, $assignerId, $round, $actorId, $awaiting) {
            $this->notify($taskId, $title, $assigneeId, $assignerId, $round, $actorId, $awaiting);
        });
    }

    private function notify(int $taskId, string $title, int $assigneeId, ?int $assignerId, string $round, ?int $actorId, bool $awaiting): void
    {
        if ($actorId !== null && $actorId === $assigneeId) {
            return;
        }

        $assignee = User::find($assigneeId);
        if (! $assignee || ! $assignee->is_active) {
            Log::info('Task assignment notification skipped: assignee unavailable.', ['task_id' => $taskId, 'assignee_id' => $assigneeId]);

            return;
        }

        try {
            $assigner = $assignerId ? User::find($assignerId) : null;
            NotificationService::taskAssigned(
                $assignee->id,
                $taskId,
                $title,
                $round,
                $assigner?->id,
                $assigner ? (string) $assigner->name : null,
                AssignmentNotifier::myTasksLink($assignee),
                $awaiting,
            );
        } catch (Throwable $e) {
            // The assignment has already committed; telling the assignee is best-effort.
            report($e);
        }
    }
}
