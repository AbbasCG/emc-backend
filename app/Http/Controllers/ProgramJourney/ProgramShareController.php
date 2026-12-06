<?php

namespace App\Http\Controllers\ProgramJourney;

use App\Http\Controllers\Controller;
use App\Services\ProgramJoinService;
use App\Services\ProgramShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The public face of a program: its share payload (anyone) and the «انضمام» action (a signed-in participant).
 * The slug is the course slug, so a one-session workshop and a course are reached the same way. The external meeting link appears
 * ONLY in the answer of a successful join.
 */
class ProgramShareController extends Controller
{
    public function __construct(
        private readonly ProgramShareService $share,
        private readonly ProgramJoinService $join,
    ) {
    }

    /** GET /api/programs/{slug}/share and /api/programs/{slug}/sessions/{code}/share */
    public function show(Request $request, string $slug, ?string $code = null): JsonResponse
    {
        $viewer = $request->user() ?? auth('sanctum')->user();
        [$course, $public] = $this->share->resolve($slug, $viewer);

        return response()->json($this->share->build($course, $public, $code, $viewer))
            ->header('Cache-Control', 'no-store, private');
    }

    /** POST /api/programs/{slug}/sessions/{code}/join and POST /api/programs/{slug}/join (a one-session program) */
    public function join(Request $request, string $slug, ?string $code = null): JsonResponse
    {
        $user = $request->user();

        // an administrator previewing a participant's account (impersonation session or token) never joins on his behalf: no link, no
        // attempt, and (for a workshop) no attendance recorded in the participant's name
        // (an impersonation-ability token counts even without its impersonation_started log row; a session / transient token has no abilities list)
        $token = $user?->currentAccessToken();
        $viaImpersonationToken = $token instanceof \Laravel\Sanctum\PersonalAccessToken && in_array('via-impersonation', (array) ($token->abilities ?? []), true);
        if ($request->attributes->get('is_impersonating', false) || $viaImpersonationToken) {
            throw new \App\Exceptions\ProgramJourneyException('IMPERSONATION_READ_ONLY', 'لا يمكن الانضمام نيابةً عن مشارك أثناء المعاينة.', 403);
        }

        [$course, $public] = $this->share->resolve($slug, $user);
        abort_unless($public, 404);

        // the target meeting comes from the path, or (the program-level button of a course) from the `target_code` the share payload named
        $code ??= $request->validate(['code' => ['nullable', 'string', 'max:32']])['code'] ?? null;

        $occurrence = $this->join->resolveOccurrence($course, $code);
        $url        = $this->join->join($user, $course, $occurrence);

        return response()->json(['success' => true, 'url' => $url])->header('Cache-Control', 'no-store, private');
    }
}
