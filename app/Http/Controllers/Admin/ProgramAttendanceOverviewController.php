<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ProgramDetails\ProgramAttendanceOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/admin/programs-attendance/overview — the programs manager's attendance dashboard (read-only).
 * Gate (route): auth:sanctum + role.or.permission:manage_programs,{ProgramAccess::MANAGER_ROLES}. The payload carries no e-mail / phone.
 */
class ProgramAttendanceOverviewController extends Controller
{
    public function overview(Request $request, ProgramAttendanceOverviewService $service): JsonResponse
    {
        $filters = $request->validate([
            'from'          => 'nullable|date_format:Y-m-d',
            'to'            => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'program_type'  => 'nullable|in:'.implode(',', ProgramAttendanceOverviewService::TYPES),
            'instructor_id' => 'nullable|integer|min:1',
            'page'          => 'nullable|integer|min:1',
            // narrows the program LIST (before pagination); the totals never change with it
            'focus'         => 'nullable|in:'.implode(',', ProgramAttendanceOverviewService::FOCUSES),
        ]);

        // rates keep their decimal (80.0, not 80) as in the contract
        return response()->json($service->overview($filters), 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
