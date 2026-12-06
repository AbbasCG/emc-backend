<?php

namespace App\Http\Controllers\ProgramJourney;

use App\Exceptions\ProgramJourneyException;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\LmsSession;
use App\Models\ProgramAttendance;
use App\Models\ProgramOccurrence;
use App\Models\User;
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
 * The body is the roster payload of ProgramAttendanceService::roster() (can_edit / can_save decided for the caller).
 * Round 4: a workshop sheet is read-only for everybody (writes 409 WORKSHOP_ATTENDANCE_AUTOMATIC: the accepted join records it); a course
 * sheet takes present | absent only (422 INVALID_STATUS), and a save at / after the start is the complete, confirmed save.
 */
class ProgramAttendanceController extends Controller
{
    public function __construct(private readonly ProgramAttendanceService $attendance)
    {
    }

    /**
     * The meetings of a course the caller teaches (the picker of the instructor attendance page): each meeting with its three counts and the
     * sheet status, plus the number of different participants confirmed in at least one meeting. The instructor of THAT course sees every
     * meeting; an instructor who only teaches the live session a meeting came from sees just those meetings (exactly what
     * ProgramOccurrencePolicy lets him open). A one-session workshop is refused even for its own instructor, and managers use the admin
     * overview instead.
     */
    public function occurrences(Request $request, Course $course): JsonResponse
    {
        $user = $request->user();

        $teachesCourse = ProgramAccess::teachesProgram($user, $course);
        $ownMeetingIds = $teachesCourse ? null : $this->meetingsOfLiveSessionsTaughtBy($user, $course);

        if (! $teachesCourse && $ownMeetingIds === []) {
            throw new ProgramJourneyException(ProgramOccurrencePolicy::FORBIDDEN, 'غير مصرّح لك بحضور هذه الدورة.', 403);
        }
        if (ProgramAccess::isOneSession($course)) {
            throw new ProgramJourneyException(ProgramAccess::WORKSHOP_ATTENDANCE_RESTRICTED, ProgramAccess::WORKSHOP_ATTENDANCE_RESTRICTED_AR, 403, ['attendance_restricted' => true]);
        }

        $stats = $this->attendance->statsForCourse($course);

        $occurrences = ProgramOccurrence::query()->where('course_id', $course->id)
            ->when($ownMeetingIds !== null, fn ($q) => $q->whereIn('id', $ownMeetingIds))
            ->orderBy('starts_at')->orderBy('id')->get()
            ->map(function (ProgramOccurrence $o) use ($stats) {
                $row = $stats['occurrences'][(int) $o->id] ?? ['registered' => 0, 'tried_join' => 0, 'confirmed' => 0, 'sheet_status' => 'draft'];

                return $o->toApi() + [
                    'counts'       => ['registered' => $row['registered'], 'tried_join' => $row['tried_join'], 'confirmed' => $row['confirmed']],
                    'sheet_status' => $row['sheet_status'],
                ];
            })->values();

        // an instructor of live sessions only counts the participants confirmed in HIS meetings, not in the whole course
        $uniqueAttended = $ownMeetingIds === null
            ? $stats['unique_attended']
            : ProgramAttendance::query()->whereIn('occurrence_id', $ownMeetingIds)->whereIn('status', ProgramAttendance::ATTENDED)->distinct()->count('user_id');

        return response()->json([
            'course'          => ['id' => $course->id, 'title' => $course->title],
            // false here by construction (a one-session workshop is refused above with attendance_restricted = true): the UI mirrors the rule
            'attendance_restricted' => false,
            // true when the caller teaches only some live sessions of the course (not the course itself): the list holds just those meetings
            'limited_to_own_meetings' => $ownMeetingIds !== null,
            'occurrences'     => $occurrences,
            'unique_attended' => $uniqueAttended,
        ]);
    }

    /** @return list<int> the meetings of this course that came from a live session the user teaches */
    private function meetingsOfLiveSessionsTaughtBy(User $user, Course $course): array
    {
        $profileId = ProgramAccess::instructorProfileId($user);
        if ($profileId === null) {
            return [];
        }

        return ProgramOccurrence::query()->where('course_id', $course->id)
            ->whereIn('lms_session_id', LmsSession::query()->where('instructor_id', $profileId)->select('id'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function show(Request $request, Course $course, ProgramOccurrence $occurrence): JsonResponse
    {
        $this->authorizeFor($request, 'viewAttendance', $course, $occurrence);

        return response()->json($this->attendance->roster($occurrence, $request->user()));
    }

    public function update(Request $request, Course $course, ProgramOccurrence $occurrence): JsonResponse
    {
        $this->authorizeFor($request, 'recordAttendance', $course, $occurrence);

        // round 4: a course sheet takes «حاضر» or «غائب» only on this path (the legacy late / excused rows stay readable, never written here)
        $statuses = $request->input('rows.*.status');
        if (is_array($statuses) && collect($statuses)->contains(fn ($s) => ! is_string($s) || ! in_array($s, ProgramAttendance::SHEET_STATUSES, true))) {
            throw new ProgramJourneyException('INVALID_STATUS', 'الحالة المسموح بها: «حاضر» أو «غائب» فقط.', 422, [
                'errors' => ['rows' => ['الحالة المسموح بها: «حاضر» أو «غائب» فقط.']],
            ]);
        }

        $validated = $request->validate([
            'rows'           => ['required', 'array', 'min:1', 'max:'.ProgramAttendanceService::MAX_ROWS],
            'rows.*.user_id' => ['required', 'integer', 'min:1'],
            'rows.*.status'  => ['required', 'string', 'in:'.implode(',', ProgramAttendance::SHEET_STATUSES)],
            'rows.*.source'  => ['nullable', 'string', 'in:'.ProgramAttendance::SOURCE_SHEET.','.ProgramAttendance::SOURCE_DIRECT],
            'rows.*.notes'   => ['nullable', 'string', 'max:2000'],
        ]);

        // a save at / after the start is the confirmed save (complete, and the sheet is confirmed with it); before it, a draft
        $this->attendance->record($occurrence, $request->user(), $validated['rows'], ProgramAccess::canManage($request->user()), confirmOnSave: true);

        return response()->json($this->attendance->roster($occurrence->refresh(), $request->user()));
    }

    /** For a course: «confirm what is saved», with the completeness rule of the confirmed save. A workshop: 409 (no approval at all). */
    public function approve(Request $request, Course $course, ProgramOccurrence $occurrence): JsonResponse
    {
        $this->authorizeFor($request, 'approveAttendance', $course, $occurrence);

        $this->attendance->approve($occurrence, $request->user(), ProgramAccess::canManage($request->user()), requireComplete: true);

        return response()->json($this->attendance->roster($occurrence->refresh(), $request->user()));
    }

    /** @throws ProgramJourneyException */
    private function authorizeFor(Request $request, string $ability, Course $course, ProgramOccurrence $occurrence): void
    {
        // who you are is decided BEFORE whether the URL is coherent: a caller who may not touch this meeting gets the same 403
        // whether or not the course in the URL matches it (no probing of which meeting belongs to which program)
        $response = Gate::forUser($request->user())->inspect($ability, $occurrence);
        if (! $response->allowed()) {
            $code = is_string($response->code()) ? $response->code() : ProgramOccurrencePolicy::FORBIDDEN;

            throw new ProgramJourneyException(
                $code,
                $response->message() ?: 'غير مصرّح لك بهذا الإجراء.',
                match ($code) {
                    ProgramOccurrencePolicy::SHEET_APPROVED => 423,
                    ProgramAttendanceService::WORKSHOP_ATTENDANCE_AUTOMATIC => 409,
                    default => 403,
                },
                $code === ProgramAccess::WORKSHOP_ATTENDANCE_RESTRICTED ? ['attendance_restricted' => true] : [],
            );
        }

        if ((int) $occurrence->course_id !== (int) $course->id) {
            abort(404);
        }
    }
}
