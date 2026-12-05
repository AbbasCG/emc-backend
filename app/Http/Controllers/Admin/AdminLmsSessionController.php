<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\CourseSessionResource;
use App\Http\Resources\LmsSessionResource;
use App\Models\CourseSession;
use App\Models\LmsSession;
use App\Services\ProgramLifecycle;
use App\Services\ProgramOccurrenceService;
use App\Support\AmsterdamWallClock;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminLmsSessionController extends Controller
{
    /**
     * GET /api/admin/lms/sessions
     * Returns all course sessions with link-open tracking data.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = CourseSession::query()
            ->with(['course.instructor.user', 'linkOpens.user'])
            ->withCount(['attendances', 'linkOpens'])
            ->latest('start_at');

        if ($request->filled('course_id')) {
            $query->where('course_id', $request->query('course_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('location_type')) {
            $query->where('location_type', $request->query('location_type'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('start_at', '>=', $request->query('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('start_at', '<=', $request->query('date_to'));
        }

        $perPage = min((int) $request->query('per_page', 100), 500);

        return CourseSessionResource::collection($query->paginate($perPage))
            ->additional(['success' => true]);
    }

    /**
     * GET /api/admin/lms/sessions/{session}
     */
    public function show(CourseSession $session): JsonResponse
    {
        $session->load(['course.instructor.user', 'attendances', 'linkOpens.user']);
        $session->loadCount(['attendances', 'linkOpens']);

        return (new CourseSessionResource($session))
            ->additional(['success' => true])
            ->response();
    }

    /**
     * GET /api/admin/lms/sessions/{session}/link-opens
     * Returns all students who opened the link for this session.
     */
    public function linkOpens(CourseSession $session): JsonResponse
    {
        $opens = $session->linkOpens()->with('user:id,name,email')->orderBy('opened_at')->get();

        return response()->json([
            'success' => true,
            'data'    => $opens->map(fn ($lo) => [
                'id'        => $lo->user?->id,
                'name'      => $lo->user?->name,
                'email'     => $lo->user?->email,
                'opened_at' => $lo->opened_at?->toISOString(),
            ])->values(),
            'meta' => ['total' => $opens->count()],
        ]);
    }

    /** Write operations target course_sessions so new sessions appear in the card grid. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_id'     => ['nullable', 'exists:courses,id'],
            'title'         => ['required', 'string', 'max:255'],
            'description'   => ['nullable', 'string'],
            'session_date'  => ['required', 'date'],
            'start_time'    => ['required', 'date_format:H:i'],
            'end_time'      => ['nullable', 'date_format:H:i'],
            'location_type' => ['nullable', 'in:online,offline,hybrid'],
            'meeting_link'  => ['nullable', 'string', 'max:2000'],
            'status'        => ['nullable', 'in:scheduled,live,completed,cancelled,published,draft'],
        ]);

        $date      = $validated['session_date'];
        $startAt   = $date . ' ' . $validated['start_time'] . ':00';
        $endAt     = isset($validated['end_time']) ? $date . ' ' . $validated['end_time'] . ':00' : null;

        // the wall clock is Amsterdam's: a time that does not exist (clocks go forward) or happens twice (clocks go back) is refused
        $this->assertWallClockExists($date, ['start_time' => $validated['start_time'], 'end_time' => $validated['end_time'] ?? null]);
        // a meeting of a program needs BOTH ends, or the whole program can never be confirmed (and nobody would be told why)
        $this->assertCompletePair($validated['start_time'], $validated['end_time'] ?? null, ! empty($validated['course_id']));

        $session = CourseSession::query()->create([
            'course_id'     => $validated['course_id'] ?? null,
            'title'         => $validated['title'],
            'description'   => $validated['description'] ?? null,
            'start_at'      => $startAt,
            'end_at'        => $endAt,
            'location_type' => $validated['location_type'] ?? 'online',
            'meeting_link'  => $validated['meeting_link'] ?? null,
            'status'        => $validated['status'] ?? 'scheduled',
        ]);

        $this->syncJourney($session);

        return (new CourseSessionResource($session->load('course.instructor.user')))
            ->additional(['success' => true])
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, CourseSession $session): JsonResponse
    {
        $validated = $request->validate([
            'course_id'     => ['sometimes', 'nullable', 'exists:courses,id'],
            'title'         => ['sometimes', 'string', 'max:255'],
            'description'   => ['nullable', 'string'],
            'session_date'  => ['sometimes', 'date'],
            'start_time'    => ['sometimes', 'date_format:H:i'],
            'end_time'      => ['nullable', 'date_format:H:i'],
            'location_type' => ['sometimes', 'nullable', 'in:online,offline,hybrid'],
            'meeting_link'  => ['nullable', 'string', 'max:2000'],
            'status'        => ['sometimes', 'in:scheduled,live,completed,cancelled,published,draft'],
        ]);

        // Merge session_date + start_time / end_time into start_at / end_at. start_at and end_at are ALWAYS written together: a request that
        // moves only the date or only one end is completed from the stored value of the other, so the pair is never left half-updated
        // (an end on the old day, or an end before the new start).
        $touchesSchedule = isset($validated['session_date']) || isset($validated['start_time']) || array_key_exists('end_time', $validated);
        if ($touchesSchedule) {
            $date      = $validated['session_date'] ?? $session->start_at?->toDateString();
            $startTime = $validated['start_time'] ?? $session->start_at?->format('H:i');
            $endTime   = array_key_exists('end_time', $validated) ? $validated['end_time'] : $session->end_at?->format('H:i');

            // only the times this request writes are checked against the clock change: a saved session is never rejected by an unrelated save
            $this->assertWallClockExists($date, [
                'start_time' => $validated['start_time'] ?? null,
                'end_time'   => $validated['end_time'] ?? null,
            ]);
            $courseId = array_key_exists('course_id', $validated) ? $validated['course_id'] : $session->course_id;
            $this->assertCompletePair($startTime, $endTime, ! empty($courseId));

            if ($date !== null && $startTime !== null) {
                $validated['start_at'] = $date . ' ' . $startTime . ':00';
            }
            if ($date !== null && $endTime !== null) {
                $validated['end_at'] = $date . ' ' . $endTime . ':00';
            } elseif (array_key_exists('end_time', $validated)) {
                $validated['end_at'] = null;
            }
        }

        unset($validated['session_date'], $validated['start_time'], $validated['end_time']);

        $instantsWritten = isset($validated['start_at']) || array_key_exists('end_at', $validated);

        $session->update($validated);

        $this->syncJourney($session->fresh(), $instantsWritten);

        return (new CourseSessionResource($session->fresh()->load('course.instructor.user')))
            ->additional(['success' => true])
            ->response();
    }

    public function destroy(CourseSession $session): JsonResponse
    {
        $session->delete();

        // the meeting is cancelled (not erased: reports and sent mail keep their target) and the program journey hears about it
        $occurrences = app(ProgramOccurrenceService::class);
        $occurrences->guard(fn () => $occurrences->cancelForCourseSession($session));
        if ($session->course_id && ($course = \App\Models\Course::find($session->course_id))) {
            ProgramLifecycle::dispatchCourseChanged($course, ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        }

        return response()->json(['success' => true, 'message' => 'Session deleted successfully']);
    }

    /**
     * This screen stores a naive wall-clock «date time» as it is typed (pinned by AdminLmsSessionWallClockTest), so the program journey
     * reads these rows as Amsterdam wall clock. A time that cannot be ONE instant there is refused on the field that carried it.
     *
     * @param  array<string, string|null>  $times  field => 'H:i'
     *
     * @throws ValidationException
     */
    private function assertWallClockExists(?string $date, array $times): void
    {
        if ($date === null || $date === '') {
            return;
        }
        foreach ($times as $field => $time) {
            if ($time === null || $time === '') {
                continue;
            }
            $problem = AmsterdamWallClock::problem($date, $time);
            if ($problem !== null) {
                throw ValidationException::withMessages([$field => [$problem]]);
            }
        }
    }

    /**
     * start and end of ONE meeting, read together: a program's meeting needs both, and the end is after the start (this screen stores
     * a single day, so a meeting cannot cross midnight here).
     *
     * @throws ValidationException
     */
    private function assertCompletePair(?string $startTime, ?string $endTime, bool $belongsToProgram): void
    {
        if ($endTime === null || $endTime === '') {
            if ($belongsToProgram && $startTime !== null) {
                throw ValidationException::withMessages(['end_time' => ['وقت نهاية اللقاء مطلوب للقاءات الدورة؛ بدونه لا يمكن اعتماد جدول الدورة']]);
            }

            return;
        }
        if ($startTime !== null && $startTime !== '' && substr($endTime, 0, 5) <= substr($startTime, 0, 5)) {
            throw ValidationException::withMessages(['end_time' => [substr($endTime, 0, 5) === substr($startTime, 0, 5) ? 'وقت الانتهاء يساوي وقت البداية' : 'وقت الانتهاء يجب أن يكون بعد وقت البداية (اللقاء في يوم واحد)']]);
        }
    }

    /** The program journey after a session was written here: its meeting (wall-clock convention) and the lifecycle. Never fails the save. */
    private function syncJourney(?CourseSession $session, bool $instantsWritten = true): void
    {
        if ($session === null || ! $session->course_id) {
            return;
        }
        $occurrences = app(ProgramOccurrenceService::class);
        $occurrences->guard(fn () => $occurrences->syncFromCourseSession($session, wallClock: true, instantsWritten: $instantsWritten));
        if ($course = \App\Models\Course::find($session->course_id)) {
            ProgramLifecycle::dispatchCourseChanged($course, ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        }
    }
}
