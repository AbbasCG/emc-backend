<?php

namespace App\Services;

use App\Models\Task;
use App\Models\Ticket;
use App\Models\TicketActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WHO hears about an assignment decision, and whether they may be given a link / a reason. NotificationService only says WHAT.
 *
 * The four events (in-app only; the bell, the list and the unread counter are fed by NotificationService::send):
 *   task assigned / re-assigned          -> the NEW assignee                      (TaskAssignmentObserver)
 *   assignee accepts a task / ticket     -> whoever assigned it IN THE CURRENT ROUND
 *   assignee declines a task / ticket    -> whoever assigned it IN THE CURRENT ROUND
 *   a ticket is rejected by management   -> the person who submitted it          (TicketStatusObserver)
 * (the assignment of a TICKET to its assignee already exists: TicketAssignmentObserver -> operations_ticket_assigned.)
 *
 * «The current round»: a task records who assigned it and when the round began (tasks.assigned_by_id / assigned_at, set at every new
 * assignee or when the same person is asked to accept again). A ticket's round is its latest APPROVED_AND_ASSIGNED / REASSIGNED activity row.
 * If the assigner cannot be established from that data the notification is SKIPPED (logged), never guessed.
 *
 * Every send is deferred with DB::afterCommit (a rolled-back action never notifies) and can never fail the action itself. Skipped quietly:
 * a recipient who is gone or inactive, and a recipient who is the person who performed the action (they already know).
 */
final class AssignmentNotifier
{
    /** @var list<array{id: int|null}> explicit «who is assigning» scopes (innermost last), see actingAs() */
    private static array $actingAs = [];

    /**
     * The id of the person who is handing work over: the explicit scope when one is open (a queue job that acts for a known user, an
     * automation with no human behind it), otherwise the signed-in person whose request is running, null outside a request.
     */
    public static function actorId(): ?int
    {
        if (self::$actingAs !== []) {
            return self::$actingAs[array_key_last(self::$actingAs)]['id'];
        }

        $id = request()?->user()?->id;

        return $id === null ? null : (int) $id;
    }

    /**
     * Runs $work with the assigner stated explicitly. A queue worker has no request user, so a writer that knows who it acts for (the AI
     * assistant acting for the person who asked) says so; a writer with no human behind it (an automation rule) passes null so the
     * request that happened to trigger it is not recorded as the assigner.
     *
     * @template T
     * @param  callable(): T  $work
     * @return T
     */
    public static function actingAs(?int $userId, callable $work): mixed
    {
        self::$actingAs[] = ['id' => $userId];

        try {
            return $work();
        } finally {
            array_pop(self::$actingAs);
        }
    }

    /** @var int how many «silent» scopes are open, see silently() */
    private static int $silent = 0;

    /** True while a task is being written as a CONTAINER whose members each get their own task (a collective task's parent). */
    public static function isSilent(): bool
    {
        return self::$silent > 0;
    }

    /** Runs $work without any task_assigned notice: the parent of a collective task is a container, its members are told through their own tasks. */
    public static function silently(callable $work): mixed
    {
        self::$silent++;

        try {
            return $work();
        } finally {
            self::$silent--;
        }
    }

    // ── Links and what a recipient may be shown ──────────────────────────────

    /** «مهامي ومسؤولياتي», when the assignee may open it. */
    public static function myTasksLink(User $user): ?string
    {
        return app(EffectivePageAccessService::class)->canAccess($user, 'operations.my_tasks') ? '/dashboard/admin/tasks/my' : null;
    }

    /**
     * Where a manager follows a task: the operations board, else the task list, each only when THIS person may open it; otherwise no link.
     * «May open» is the platform's own decision (EffectivePageAccessService: the one the dashboard guard applies on arrival), not a role
     * list: the board in particular is left out of every role by default and reached by an explicit grant, so a link built from roles
     * would send an administrator to a page that redirects them away.
     */
    public static function managerTasksLink(User $user): ?string
    {
        $pages = app(EffectivePageAccessService::class);

        return match (true) {
            $pages->canAccess($user, 'operations.board') => '/dashboard/operations/board',
            $pages->canAccess($user, 'operations.tasks') => '/dashboard/admin/tasks',
            default => null,
        };
    }

    /** The ticket page, when this person may open the tickets pages AND THIS ticket (the same record rule as TicketController::show). */
    public static function ticketLink(User $user, Ticket $ticket): ?string
    {
        if (! app(EffectivePageAccessService::class)->canAccess($user, 'operations.tickets') || ! app(TicketAccess::class)->canView($user, $ticket)) {
            return null;
        }

        return "/dashboard/tickets/{$ticket->id}";
    }

    /** May this person read the reason a task was declined? The people who manage it: the write permissions plus the department scope. */
    public static function canSeeTaskDeclineReason(User $user, Task $task): bool
    {
        $access = app(TaskWriteAccess::class);

        return $access->holdsAny($user)
            && ($access->isGlobal($user) || $access->inScope($user, $access->departmentOf($task)));
    }

    // ── A task decision (accepted / declined) ────────────────────────────────

    /**
     * The assignee accepted or declined a task: tell whoever assigned it in this round. Called by TaskAcceptanceService only when the
     * acceptance state really changed, so a repeated request or the same action through another route sends nothing.
     */
    public static function taskDecided(string $kind, Task $task, ?string $reason = null): void
    {
        // Captured now: the model may change again before the commit.
        $taskId = (int) $task->getKey();
        $title = (string) $task->title;
        $assigneeId = $task->assigned_to !== null ? (int) $task->assigned_to : null;
        $assignerId = $task->assigned_by_id !== null ? (int) $task->assigned_by_id : null;
        $round = self::roundRef($task->getAttribute('assigned_at'));
        $actorId = self::actorId();

        DB::afterCommit(function () use ($kind, $taskId, $title, $assigneeId, $assignerId, $round, $actorId, $reason) {
            try {
                $assignee = $assigneeId ? User::find($assigneeId) : null;
                $assigner = $assignerId ? User::find($assignerId) : null;
                if (! $assignee || $assignerId === null || $round === '') {
                    Log::info('Task decision notification skipped: the assigner of this round is unknown.', ['task_id' => $taskId, 'kind' => $kind]);

                    return;
                }
                if (! $assigner || ! $assigner->is_active) {
                    Log::info('Task decision notification skipped: assigner unavailable.', ['task_id' => $taskId, 'assigner_id' => $assignerId]);

                    return;
                }
                // The person who handed it over and the person who decides are the same, or the assigner is the one pressing the button.
                if ($assigner->id === $assignee->id || ($actorId !== null && $actorId === $assigner->id)) {
                    return;
                }

                $task = Task::find($taskId);
                $link = self::managerTasksLink($assigner);
                // An administrator may answer FOR the assignee (the management route): the notice says who did, not that the assignee did.
                $proxy = self::proxyName($actorId, $assignee->id);

                if ($kind === 'accepted') {
                    NotificationService::taskAcceptedByAssignee($assigner->id, $taskId, $title, (string) $assignee->name, $assignee->id, $round, $link, $proxy);
                } else {
                    $shownReason = ($task && $reason !== null && trim($reason) !== '' && self::canSeeTaskDeclineReason($assigner, $task)) ? trim($reason) : null;
                    NotificationService::taskRejectedByAssignee($assigner->id, $taskId, $title, (string) $assignee->name, $assignee->id, $round, $link, $shownReason, $proxy);
                }
            } catch (Throwable $e) {
                // The decision has already committed; telling the assigner is best-effort.
                report($e);
            }
        });
    }

    /** The name of the person who answered, when it was NOT the assignee (a global actor answering for them); null when the assignee did. */
    private static function proxyName(?int $actorId, int $assigneeId): ?string
    {
        if ($actorId === null || $actorId === $assigneeId) {
            return null;
        }

        $name = User::query()->whereKey($actorId)->value('name');

        return $name !== null ? (string) $name : null;
    }

    /** A stable text for one assignment round (the microsecond moment it began); '' when the task has none (an assignment from before). */
    public static function roundRef(mixed $assignedAt): string
    {
        if ($assignedAt === null || $assignedAt === '') {
            return '';
        }

        return preg_replace('/\D/', '', $assignedAt instanceof \DateTimeInterface ? $assignedAt->format('Y-m-d H:i:s.u') : (string) $assignedAt) ?? '';
    }

    // ── A ticket decision (accepted / declined by the assignee) ──────────────

    /** The activity row that began the ticket's current assignment round (approve / reassign), or null when there is none. */
    public static function currentAssignmentRow(int $ticketId): ?TicketActivityLog
    {
        return TicketActivityLog::query()
            ->where('ticket_id', $ticketId)
            ->whereIn('action', ['APPROVED_AND_ASSIGNED', 'REASSIGNED'])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The assignee accepted or declined a ticket: tell whoever assigned it in this round (the performer of the latest approve /
     * reassign row). The reason of a decline is included only when that person may read the ticket's internal rows.
     */
    public static function ticketDecided(string $kind, Ticket $ticket): void
    {
        $ticketId = (int) $ticket->getKey();
        $title = (string) $ticket->title;
        $number = $ticket->ticket_number ? (string) $ticket->ticket_number : null;
        $assigneeId = $ticket->assigned_to_id !== null ? (int) $ticket->assigned_to_id : null;
        $reason = $kind === 'rejected' ? (string) $ticket->assignee_rejection_reason : null;
        $actorId = self::actorId();

        DB::afterCommit(function () use ($kind, $ticketId, $title, $number, $assigneeId, $reason, $actorId) {
            try {
                $row = self::currentAssignmentRow($ticketId);
                $assignerId = $row?->performed_by !== null ? (int) $row->performed_by : null;
                $assignee = $assigneeId ? User::find($assigneeId) : null;
                if (! $row || $assignerId === null || ! $assignee) {
                    Log::info('Ticket decision notification skipped: the assigner of this round is unknown.', ['ticket_id' => $ticketId, 'kind' => $kind]);

                    return;
                }
                $assigner = User::find($assignerId);
                if (! $assigner || ! $assigner->is_active) {
                    Log::info('Ticket decision notification skipped: assigner unavailable.', ['ticket_id' => $ticketId, 'assigner_id' => $assignerId]);

                    return;
                }
                if ($assigner->id === $assignee->id || ($actorId !== null && $actorId === $assigner->id)) {
                    return;
                }

                $ticket = Ticket::find($ticketId);
                if (! $ticket) {
                    return;
                }
                $link = self::ticketLink($assigner, $ticket);
                $round = (string) $row->id;

                $proxy = self::proxyName($actorId, $assignee->id);
                if ($kind === 'accepted') {
                    NotificationService::ticketAcceptedByAssignee($assigner->id, $ticketId, $title, $number, (string) $assignee->name, $assignee->id, $round, $link, $proxy);
                } else {
                    $shownReason = ($reason !== null && trim($reason) !== '' && app(TicketAccess::class)->canSeeInternal($assigner, $ticket)) ? trim($reason) : null;
                    NotificationService::ticketRejectedByAssignee($assigner->id, $ticketId, $title, $number, (string) $assignee->name, $assignee->id, $round, $link, $shownReason, $proxy);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
