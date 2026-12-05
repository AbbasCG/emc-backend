<?php

namespace App\Http\Controllers\ProgramJourney;

use App\Exceptions\ProgramJourneyException;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\ProgramAttendance;
use App\Models\ProgramOccurrence;
use App\Policies\ProgramOccurrencePolicy;
use App\Services\ProgramAttendanceService;
use App\Support\ProgramAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Attendance of one program meeting, on two surfaces that share ONE implementation:
 *
 *   admin       /api/admin/programs/{course}/occurrences/{occurrence}/attendance        programs managers (route gate = the admin-courses gate)
 *   instructor  /api/instructor/programs/{course}/occurrences/{occurrence}/attendance   the instructor assigned to a COURSE (never a workshop)
 *
 * Who may do what is decided by ProgramOccurrencePolicy; the meeting must belong to the course in the URL (no IDOR across programs).
 * The body is the roster payload of ProgramAttendanceService::roster().
 */
class ProgramAttendanceController extends Controller
{
    public function __construct(private readonly ProgramAttendanceService $attendance)
    {
    }

    public function show(Request $request, Course $course, ProgramOccurrence $occurrence): JsonResponse
    {
        $this->authorizeFor($request, 'viewAttendance', $course, $occurrence);

        return response()->json($this->attendance->roster($occurrence));
    }

    public function update(Request $request, Course $course, ProgramOccurrence $occurrence): JsonResponse
    {
        $this->authorizeFor($request, 'recordAttendance', $course, $occurrence);

        $validated = $request->validate([
            'rows'           => ['required', 'array', 'min:1', 'max:1000'],
            'rows.*.user_id' => ['required', 'integer', 'min:1'],
            'rows.*.status'  => ['required', 'string', 'in:'.implode(',', ProgramAttendance::STATUSES)],
            'rows.*.source'  => ['nullable', 'string', 'in:'.ProgramAttendance::SOURCE_SHEET.','.ProgramAttendance::SOURCE_DIRECT],
            'rows.*.notes'   => ['nullable', 'string', 'max:2000'],
        ]);

        $this->attendance->record($occurrence, $request->user(), $validated['rows'], ProgramAccess::canManage($request->user()));

        return response()->json($this->attendance->roster($occurrence->refresh()));
    }

    public function approve(Request $request, Course $course, ProgramOccurrence $occurrence): JsonResponse
    {
        $this->authorizeFor($request, 'approveAttendance', $course, $occurrence);

        $this->attendance->approve($occurrence, $request->user());

        return response()->json($this->attendance->roster($occurrence->refresh()));
    }

    /** @throws ProgramJourneyException */
    private function authorizeFor(Request $request, string $ability, Course $course, ProgramOccurrence $occurrence): void
    {
        if ((int) $occurrence->course_id !== (int) $course->id) {
            abort(404);
        }

        $response = Gate::forUser($request->user())->inspect($ability, $occurrence);
        if ($response->allowed()) {
            return;
        }

        $code = is_string($response->code()) ? $response->code() : ProgramOccurrencePolicy::FORBIDDEN;

        throw new ProgramJourneyException(
            $code,
            $response->message() ?: 'غير مصرّح لك بهذا الإجراء.',
            $code === ProgramOccurrencePolicy::SHEET_APPROVED ? 423 : 403,
        );
    }
}
