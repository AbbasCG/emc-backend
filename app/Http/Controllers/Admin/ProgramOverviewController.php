<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Services\ProgramDetails\ProgramEvaluationResultsService;
use App\Services\ProgramDetails\ProgramNotificationsService;
use App\Services\ProgramDetails\ProgramOverviewService;
use App\Services\ProgramDetails\ProgramParticipantsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The program details page (workshops and courses): overview, participants, evaluation results and the mail log. READ-ONLY; the routes
 * (routes/program_journey/admin.php) sit behind the same gate as /api/admin/courses. None of these payloads carries the meeting link.
 */
class ProgramOverviewController extends Controller
{
    public function overview(Course $course, ProgramOverviewService $service): JsonResponse
    {
        return response()->json($service->overview($course));
    }

    public function participants(Request $request, Course $course, ProgramParticipantsService $service): JsonResponse
    {
        $filters = $request->validate([
            'occurrence' => 'nullable|string|max:64',
            'status'     => 'nullable|string|max:40',
            'group'      => 'nullable|in:'.implode(',', ProgramParticipantsService::GROUPS),
            'q'          => 'nullable|string|max:120',
            'page'       => 'nullable|integer|min:1',
            'per_page'   => 'nullable|integer|min:1|max:100',
        ]);

        return response()->json($service->list($course, $filters));
    }

    public function evaluations(Course $course, ProgramEvaluationResultsService $service): JsonResponse
    {
        return response()->json($service->results($course));
    }

    public function notifications(Request $request, Course $course, ProgramNotificationsService $service): JsonResponse
    {
        $filters = $request->validate([
            'type'     => 'nullable|in:'.implode(',', ProgramNotificationsService::TYPES),
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        return response()->json($service->list($course, $filters));
    }
}
