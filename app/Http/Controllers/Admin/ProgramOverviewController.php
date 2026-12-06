<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Course;
use App\Services\ProgramDetails\ProgramEvaluationResultsService;
use App\Services\ProgramDetails\ProgramNotificationsService;
use App\Services\ProgramDetails\ProgramOverviewService;
use App\Services\ProgramDetails\ProgramParticipantsService;
use App\Support\ProgramAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The program details page (workshops and courses): overview, participants, evaluation results and the mail log. READ-ONLY; the routes
 * (routes/program_journey/admin.php) sit behind the same gate as /api/admin/courses. None of these payloads carries the meeting link.
 */
class ProgramOverviewController extends Controller
{
    /** Contact keys a holder of the DELEGATED manage_programs permission (without a programs role) does not receive. */
    private const PII_KEYS = ['email', 'recipient_email', 'phone', 'mobile'];

    public function overview(Request $request, Course $course, ProgramOverviewService $service): JsonResponse
    {
        return response()->json($this->shape($request, $service->overview($course)));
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

        return response()->json($this->shape($request, $service->list($course, $filters)));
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

        return response()->json($this->shape($request, $service->list($course, $filters)));
    }

    /**
     * Who is looking decides what leaves: a programs role sees everything the page holds; a delegated manage_programs permission alone
     * sees no e-mail / phone; whoever is not a super admin gets no raw transport error (host names, addresses) in `error_detail`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function shape(Request $request, array $payload): array
    {
        $user = $request->user();

        if (! RoleMiddleware::passes($user, ProgramAccess::MANAGER_ROLES)) {
            $payload = $this->walk($payload, fn (string $key, mixed $value) => in_array($key, self::PII_KEYS, true) ? null : $value);
        }

        if (! $user->isSuperAdmin()) {
            $payload = $this->walk($payload, fn (string $key, mixed $value) => $key === 'error_detail' && is_string($value) ? $this->sanitiseError($value) : $value);
        }

        return $payload;
    }

    /** Strips URLs, e-mail addresses, IPs and host names from a transport error, keeping the words. */
    private function sanitiseError(string $detail): ?string
    {
        $clean = preg_replace([
            '#[a-z][a-z0-9+.-]*://\S+#i',
            '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u',
            '/(?<![\w.])\d{1,3}(?:\.\d{1,3}){3}(?::\d+)?/',
            '/(?<![\w.-])[a-z0-9-]+(?:\.[a-z0-9-]+)+(?::\d+)?/i',
        ], '[…]', $detail);

        $clean = trim((string) $clean);

        return $clean === '' ? null : $clean;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private function walk(array $data, \Closure $map): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->walk($value, $map);
            } elseif (is_string($key)) {
                $data[$key] = $map($key, $value);
            }
        }

        return $data;
    }
}
