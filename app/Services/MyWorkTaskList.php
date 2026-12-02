<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * THE query behind «مهامي»: the tasks assigned to ONE person.
 *
 * Shared by `GET /my-work/tasks` (MyWorkTaskController::index) and `GET /my-work/workspace` (MyWorkWorkspaceController), so the
 * two answers can never drift: own assignments only, the collective-task parent left out, the same relations, the same order and
 * the same cap. The scope is fixed to the given user; the only parameters are narrowing filters from an allow-list.
 */
class MyWorkTaskList
{
    /** Most rows returned; `truncated` says when the real total is larger. */
    public const LIMIT = 300;

    /** The relations TaskResource reads, loaded in one batch each (no per-task queries). */
    private const RELATIONS = ['department', 'section', 'assignedTo', 'createdBy', 'checklistItems', 'evaluation', 'attachments', 'subtasks.assignedTo'];

    /**
     * @param  array{acceptance_status?: ?string, status?: ?string}  $filters  narrowing only
     */
    public function query(User $user, array $filters = []): Builder
    {
        $uid = $user->id;

        return Task::query()
            ->where('assigned_to', $uid)
            // A collective task is stored as a parent plus one child per member (parent_task_id), and the parent is
            // itself assigned to its first member. Each member's assignment is the CHILD, so a parent whose child the
            // caller also owns is left out: one collective assignment shows once, never twice.
            ->whereDoesntHave('subtasks', fn ($q) => $q->where('assigned_to', $uid))
            ->when($filters['acceptance_status'] ?? null, fn ($q, $v) => $q->where('acceptance_status', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v));
    }

    /**
     * @param  array{acceptance_status?: ?string, status?: ?string}  $filters
     * @param  ?int  $limit  cap of the returned rows; null = LIMIT (what /my-work/tasks always uses)
     * @return array{tasks: Collection<int, Task>, total: int, truncated: bool}
     */
    public function forUser(User $user, array $filters = [], ?int $limit = null): array
    {
        $limit = max(1, $limit ?? self::LIMIT);
        $query = $this->query($user, $filters);

        $total = (clone $query)->count();

        $tasks = $query
            ->with(self::RELATIONS)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return ['tasks' => $tasks, 'total' => $total, 'truncated' => $total > $limit];
    }
}
