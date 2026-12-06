<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ProgramDetails\ProgramAttendanceOverviewService;
use App\Support\ProgramDashboardPeriod;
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
            'from'          => ProgramDashboardPeriod::FROM_RULE,
            'to'            => ProgramDashboardPeriod::TO_RULE,
            // PMD-1: from / to are local days of this IANA timezone (Europe/Amsterdam when absent; echoed in filters.tz when sent)
            'tz'            => ProgramDashboardPeriod::TZ_RULE,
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
