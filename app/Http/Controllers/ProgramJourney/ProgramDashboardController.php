<?php

namespace App\Http\Controllers\ProgramJourney;

use App\Http\Controllers\Controller;
use App\Services\ProgramDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Round 7: the signed-in user's dashboard around the program journey (any account: learning is not a role).
 * No meeting URL ever appears here: only POST /api/programs/{slug}[/sessions/{code}]/join returns it.
 */
class ProgramDashboardController extends Controller
{
    public function __construct(private readonly ProgramDashboardService $dashboard)
    {
    }

    /** GET /api/student/program-join-cards */
    public function joinCards(Request $request): JsonResponse
    {
        return response()->json($this->dashboard->joinCards($request->user()))->header('Cache-Control', 'no-store, private');
    }

    /** GET /api/student/workshop-suggestions */
    public function suggestions(Request $request): JsonResponse
    {
        // a price keeps its decimal (50.0, not 50)
        // while an administrator previews the account, no one-click register / pay is offered
        return response()->json($this->dashboard->suggestions($request->user(), $this->previewing($request)), 200, [], JSON_PRESERVE_ZERO_FRACTION)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * POST /api/student/workshop-suggestions/{course}/seen — always 204: a view is recorded only for a workshop suggestable to this user
     * now, and the answer never tells whether a course exists or is suggestable. An administrator previewing an account records nothing.
     */
    public function seen(Request $request, string $course): Response
    {
        if (ctype_digit($course) && ! $this->previewing($request)) {
            $this->dashboard->recordSeen($request->user(), (int) $course);
        }

        return response()->noContent();
    }

    /** An administrator previewing a participant's account (impersonation session or token): the rule of ProgramShareController::join. */
    private function previewing(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();
        $viaImpersonationToken = $token instanceof \Laravel\Sanctum\PersonalAccessToken && in_array('via-impersonation', (array) ($token->abilities ?? []), true);

        return (bool) $request->attributes->get('is_impersonating', false) || $viaImpersonationToken;
    }
}
