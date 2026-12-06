<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ProgramDetails\ProgramSuggestionImpactService;
use App\Support\ProgramDashboardPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/admin/programs-suggestions/overview — «أثر اقتراحات الورش» (read-only, aggregates only: no per-user list, no e-mail / phone).
 * Gate (route): the gate of admin/programs-attendance/overview (auth:sanctum + role.or.permission:manage_programs,{ProgramAccess::MANAGER_ROLES}).
 */
class ProgramSuggestionImpactController extends Controller
{
    public function overview(Request $request, ProgramSuggestionImpactService $service): JsonResponse
    {
        $filters = $request->validate([
            'from'     => ProgramDashboardPeriod::FROM_RULE,
            'to'       => ProgramDashboardPeriod::TO_RULE,
            // PMD-1: local days of this IANA timezone (Europe/Amsterdam when absent) and the attendance overview's instructor filter;
            // each is echoed in `filters` only when sent, so a request without them gets exactly the old payload
            'tz'            => ProgramDashboardPeriod::TZ_RULE,
            'instructor_id' => 'nullable|integer|min:1',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:'.ProgramSuggestionImpactService::MAX_PER_PAGE,
        ]);

        return response()->json($service->overview($filters))->header('Cache-Control', 'no-store, private');
    }
}
