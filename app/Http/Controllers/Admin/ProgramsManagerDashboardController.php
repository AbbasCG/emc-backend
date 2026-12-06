<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\ProgramOccurrence;
use App\Services\ProgramDetails\ProgramAttendanceOverviewService;
use App\Services\ProgramDetails\ProgramsManagerDashboardService;
use App\Support\ProgramDashboardPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The programs manager dashboard (PMD-1): read-only, no e-mail / phone in any payload, every instant ISO-8601 UTC.
 *   GET /api/admin/programs-dashboard/summary                          quick cards, now / next, attention, last finished program
 *   GET /api/admin/programs-dashboard/programs/{course}/performance    one program's attendance / retention or suggestion funnel
 * Gate (route): exactly the gate of admin/programs-attendance/overview (auth:sanctum + role.or.permission:manage_programs,
 * {ProgramAccess::MANAGER_ROLES} + throttle 120/min). Every action stays on its own endpoint and gate.
 */
class ProgramsManagerDashboardController extends Controller
{
    public function summary(Request $request, ProgramsManagerDashboardService $service): JsonResponse
    {
        $filters = $request->validate([
            'from'          => ProgramDashboardPeriod::FROM_RULE,
            'to'            => ProgramDashboardPeriod::TO_RULE,
            'tz'            => ProgramDashboardPeriod::TZ_RULE,
            'program_type'  => 'nullable|in:'.implode(',', ProgramAttendanceOverviewService::TYPES),
            'instructor_id' => 'nullable|integer|min:1',
        ]);

        // rates keep their decimal (80.0, not 80) as in the overview
        return response()->json($service->summary($filters), 200, ['Cache-Control' => 'no-store, private'], JSON_PRESERVE_ZERO_FRACTION);
    }

    public function performance(Request $request, Course $course, ProgramsManagerDashboardService $service): JsonResponse
    {
        $data = $request->validate(['tz' => ProgramDashboardPeriod::TZ_RULE]);

        // a course without any meeting in the journey is not a program; a cancelled program is left out as in the summary
        abort_unless(ProgramOccurrence::query()->where('course_id', $course->id)->exists(), 404);
        abort_if(strtolower(trim((string) $course->status)) === 'cancelled', 404);

        return response()->json($service->performance($course, $data['tz'] ?? null), 200, ['Cache-Control' => 'no-store, private'], JSON_PRESERVE_ZERO_FRACTION);
    }
}
