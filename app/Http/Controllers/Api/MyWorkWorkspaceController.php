<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Services\MyWorkTaskList;
use App\Support\WorkspaceScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «مساحة العمل المكلّف بها»: one read-only answer for the assignee workspace page.
 *
 * OWN-ONLY by construction, like /my-work/tasks: the scope is the signed-in user and no request parameter is read, so none can
 * select another person or widen the result.
 *
 *  - `tasks`   THE query of GET /my-work/tasks (MyWorkTaskList), same TaskResource rows.
 *  - `tickets` only for a technology member (WorkspaceScope: an actual membership of an active technology department); the
 *              caller's own assigned tickets in the row shape of GET /v1/tickets?assigned_to_id=<me> (TicketController::assignedRowsFor).
 *              For everybody else it is always [] even when tickets are assigned to them: the server never sends them.
 *
 * Opening an item still goes through the single-object endpoints and their own authorization.
 */
class MyWorkWorkspaceController extends Controller
{
    // GET /my-work/workspace
    public function index(Request $request, MyWorkTaskList $taskList, TicketController $tickets): JsonResponse
    {
        $user = $request->user();

        // The scope string is computed in ONE place (WorkspaceScope); tickets are included exactly when it says so.
        $scope = WorkspaceScope::for($user);
        $includesTickets = $scope === WorkspaceScope::SCOPE_TASKS_AND_TICKETS;

        $taskResult = $taskList->forUser($user, [], (int) config('workspace.max_tasks', MyWorkTaskList::LIMIT));

        $ticketRows = [];
        $ticketTotal = 0;
        $ticketsTruncated = false;
        if ($includesTickets) {
            $result = $tickets->assignedRowsFor($user, max(1, (int) config('workspace.max_tickets', 200)));
            $ticketRows = $result['rows'];
            $ticketTotal = $result['total'];
            $ticketsTruncated = $result['truncated'];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'scope' => $scope,
                'includes_tickets' => $includesTickets,
                'tasks' => TaskResource::collection($taskResult['tasks'])->resolve($request),
                'tickets' => $ticketRows,
            ],
            'meta' => [
                'tasks_total' => $taskResult['total'],
                'tickets_total' => $ticketTotal,
                'truncated' => $taskResult['truncated'] || $ticketsTruncated,
                'tasks_truncated' => $taskResult['truncated'],
                'tickets_truncated' => $ticketsTruncated,
            ],
        ]);
    }
}
