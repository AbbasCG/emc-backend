<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\LmsSessionResource;
use App\Models\CourseSession;
use App\Models\LmsSession;
use App\Models\SessionLinkOpen;
use App\Policies\LmsSessionPolicy;
use App\Services\LmsEnrollmentService;
use App\Support\ProgramAccess;
use App\Support\ProgramLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class StudentSessionController extends Controller
{
    /**
     * GET /api/student/sessions/{session}
     *
     * Canonical live-session detail for a student — class-scoped via
     * LmsSessionPolicy::view() (active membership required for class-scoped
     * sessions; another class in the same course, or a removed member, is
     * denied with 403/404 rather than an empty 200).
     */
    public function show(Request $request, LmsSession $session): JsonResponse
    {
        $user = $request->user();
        if (! (new LmsSessionPolicy())->view($user, $session)) {
            abort(404);
        }

        $session->load(['course', 'classGroup', 'instructor', 'attendances' => fn ($q) => $q->where('user_id', $user->id)]);

        return response()->json([
            'success' => true,
            'data'    => LmsSessionResource::make($session),
        ]);
    }

    /**
     * GET /api/student/sessions/calendar?from=...&to=...
     *
     * Bounded-range calendar of live sessions the student is eligible to see
     * (class-scoped exactly like index(), never the whole course's history).
     */
    public function calendar(Request $request, LmsEnrollmentService $enrollment): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to'   => ['required', 'date', 'after_or_equal:from'],
        ]);

        $user = $request->user();
        $courseIds = $enrollment->enrolledCourseIds($user);
        $myClassGroupIds = $enrollment->classGroupIdsByCourse($user)->values();

        if ($courseIds->isEmpty()) {
            return response()->json(['data' => [], 'meta' => ['from' => $data['from'], 'to' => $data['to']]]);
        }

        $sessions = LmsSession::with(['course', 'classGroup', 'instructor'])
            ->whereIn('course_id', $courseIds)
            ->visibleToClassGroupIn($myClassGroupIds)
            ->whereBetween('session_date', [
                Carbon::parse($data['from'])->toDateString(),
                Carbon::parse($data['to'])->toDateString(),
            ])
            ->whereNotIn('status', ['cancelled', 'archived'])
            ->orderBy('session_date')->orderBy('start_time')
            ->get();

        return response()->json([
            'data' => LmsSessionResource::collection($sessions),
            'meta' => [
                'from'     => $data['from'],
                'to'       => $data['to'],
                'timezone' => config('app.booking_timezone', 'Europe/Amsterdam'),
            ],
        ]);
    }

    /**
     * GET /api/student/sessions
     * GET /api/student/upcoming-sessions
     *
     * Returns a unified list of sessions (LMS sessions + course content sessions)
     * scoped to courses the authenticated student is enrolled in.
     *
     * All items share consistent ISO datetime fields: starts_at, ends_at.
     */
    public function index(Request $request, LmsEnrollmentService $enrollment): JsonResponse
    {
        $user      = $request->user();
        $courseIds = $enrollment->enrolledCourseIds($user);

        if ($courseIds->isEmpty()) {
            return response()->json([
                'success' => true,
                'data'    => [],
                'meta'    => ['total' => 0],
            ]);
        }

        // The class groups this student is actively assigned to, across all
        // their courses. class_group_id is a single global PK (never re-used
        // across courses), so "unscoped OR in this set" is exactly equivalent
        // to per-course matching, without needing to join back through course_id.
        $myClassGroupIds = $enrollment->classGroupIdsByCourse($user)->values();

        $statusFilter = $request->query('status');

        // ── 1. LMS Sessions (live / recorded) ────────────────────────────────
        $lmsSessions = LmsSession::with(['course:id,title,slug'])
            ->where(function ($q) use ($courseIds) {
                $q->whereIn('course_id', $courseIds)
                    ->orWhereHas('workshop', fn ($w) => $w->whereIn('course_id', $courseIds));
            })
            ->visibleToClassGroupIn($myClassGroupIds)
            ->when($statusFilter, fn ($q) => $q->where('status', $statusFilter))
            ->when(! $statusFilter, fn ($q) => $q->whereNotIn('status', ['cancelled', 'archived']))
            ->get();
        ProgramAccess::primeJoinPaths('lms_session', $lmsSessions);   // a fixed number of queries for the whole list, not per row
        $lmsCodes = ProgramLinks::occurrenceCodes('lms_session', $lmsSessions->pluck('id'));
        $lmsSessions = $lmsSessions->map(fn (LmsSession $s) => $this->formatLmsSession($s, $lmsCodes));

        // ── 2. Course Sessions (planned content sessions) ─────────────────────
        $courseSessions = CourseSession::with(['course:id,title,slug'])
            ->whereIn('course_id', $courseIds)
            ->visibleToClassGroupIn($myClassGroupIds)
            ->where('is_visible', true)
            ->when($statusFilter, fn ($q) => $q->where('status', $statusFilter))
            ->when(! $statusFilter, fn ($q) => $q->whereNotIn('status', ['cancelled', 'archived']))
            ->get();
        ProgramAccess::primeJoinPaths('course_session', $courseSessions);
        $courseCodes = ProgramLinks::occurrenceCodes('course_session', $courseSessions->pluck('id'));
        $courseSessions = $courseSessions->map(fn (CourseSession $s) => $this->formatCourseSession($s, $courseCodes));

        // ── Merge + sort by starts_at desc ────────────────────────────────────
        $all = $lmsSessions
            ->concat($courseSessions)
            ->sortByDesc(fn ($s) => $s['starts_at'] ?? '')
            ->values();

        return response()->json([
            'success' => true,
            'data'    => $all,
            'meta'    => ['total' => $all->count()],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────

    /**
     * POST /api/student/sessions/{session}/open-link
     *
     * Records that the student opened the meeting link, then returns the URL.
     *
     * The global {session} binder resolves an LmsSession first (then a CourseSession) and hands that MODEL to the action, so the id is
     * read from the ORIGINAL route value instead: this endpoint is about CourseSession rows only, whatever the binder resolved.
     */
    public function openLink(Request $request, LmsEnrollmentService $enrollment): JsonResponse
    {
        $user          = $request->user();
        $courseSession = CourseSession::findOrFail((int) $request->route()->originalParameter('session'));

        // Verify enrollment
        $enrolledIds = $enrollment->enrolledCourseIds($user);
        if (! $enrolledIds->contains($courseSession->course_id)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مسجّل في هذه الدورة.',
            ], 403);
        }

        // A program meeting with an EMC join path (its occurrence, or a one-session program's page) is joined from that page (window +
        // verified email + enrollment enforced, the attempt recorded in program_join_attempts): this endpoint never returns its external
        // link and never writes a link-open row for it. A session with no join path keeps the legacy open-link below, for its own
        // audience only. Decided by the course id (withTrashed): a soft-deleted program's meeting is still a program meeting.
        $courseId = $courseSession->course_id !== null ? (int) $courseSession->course_id : null;
        if (ProgramAccess::withholdsSessionFromAudience($user, $courseId, $courseSession->class_group_id !== null ? (int) $courseSession->class_group_id : null, $courseSession->is_visible)) {
            return response()->json([
                'success' => false,
                'message' => 'هذه الجلسة غير متاحة لك.',
            ], 403);
        }
        if ($courseId !== null && ProgramAccess::concealsCourseSessionLink($user, $courseId, (int) $courseSession->id)) {   // no program meeting = no EMC join path: legacy open-link below
            $code   = ProgramLinks::occurrenceCodes('course_session', [$courseSession->id])[(int) $courseSession->id] ?? null;
            $course = ProgramAccess::courseById($courseId);

            return response()->json([
                'success'  => false,
                'code'     => 'USE_PROGRAM_JOIN',
                'message'  => 'الانضمام لهذا اللقاء من صفحة البرنامج.',
                'join_url' => $course !== null ? ProgramLinks::joinPageUrl($course, $code) : null,
            ], 409);
        }

        // Block ended / cancelled
        if ($courseSession->status === 'cancelled') {
            return response()->json([
                'success' => false,
                'message' => 'تم إلغاء هذه الجلسة.',
            ], 409);
        }

        $now   = now();
        $endAt = $courseSession->end_at;
        if ($endAt && $endAt->lt($now) && $courseSession->status !== 'live') {
            return response()->json([
                'success' => false,
                'message' => 'انتهت الجلسة.',
            ], 409);
        }

        if (! $courseSession->meeting_link) {
            return response()->json([
                'success' => false,
                'message' => 'لا يوجد رابط اجتماع لهذه الجلسة.',
            ], 422);
        }

        // Record/update the open event
        SessionLinkOpen::updateOrCreate(
            [
                'session_id'   => $courseSession->id,
                'session_type' => 'course_session',
                'user_id'      => $user->id,
            ],
            [
                'course_id'  => $courseSession->course_id,
                'opened_at'  => $now,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]
        );

        return response()->json([
            'success'     => true,
            'meeting_url' => $courseSession->meeting_link,
            'message'     => 'تم تسجيل الدخول للجلسة.',
        ]);
    }

    /** @param array<int, string> $codes occurrence code by live-session id */
    private function formatLmsSession(LmsSession $s, array $codes = []): array
    {
        $date     = $s->session_date?->toDateString();
        $startsAt = $date && $s->start_time ? $date . 'T' . $s->start_time . ':00' : $date;
        $endsAt   = $date && $s->end_time   ? $date . 'T' . $s->end_time   . ':00' : null;
        $hide     = ProgramAccess::concealsLmsSessionLink(request()->user(), $s);
        $joinCourse = $hide ? ProgramAccess::courseOfLmsSession($s) : null;

        return [
            'id'           => $s->id,
            'source_type'  => 'lms_session',
            'course_id'    => $s->course_id,
            'course_title' => $s->course?->title,
            'course_slug'  => $s->course?->slug,
            'title'        => $s->title,
            'description'  => $hide ? ProgramAccess::concealText($s->description, 'description') : $s->description,
            'starts_at'    => $startsAt,
            'start_at'     => $startsAt,
            'ends_at'      => $endsAt,
            'end_at'       => $endsAt,
            'session_date' => $date,
            'start_time'   => $s->start_time,
            'end_time'     => $s->end_time,
            'meeting_url'  => $hide ? null : $s->meeting_url,
            'meeting_link' => $hide ? null : $s->meeting_url,
            'join_url'     => $joinCourse ? ProgramLinks::joinPageUrl($joinCourse, $codes[(int) $s->id] ?? null) : null,
            'recording_url'=> $s->recording_url,
            'location'     => $hide ? ProgramAccess::concealText($s->location, 'location') : $s->location,
            'status'       => $s->status ?? 'scheduled',
            'is_visible'   => true,
            'is_cancelled' => $s->status === 'cancelled',
            'type'         => 'lms_session',
        ];
    }

    /** @param array<int, string> $codes occurrence code by course-session id */
    private function formatCourseSession(CourseSession $s, array $codes = []): array
    {
        $startsAt = $s->start_at?->toIso8601String();
        $endsAt   = $s->end_at?->toIso8601String();
        $hide     = ProgramAccess::concealsCourseSessionLink(request()->user(), $s->course_id !== null ? (int) $s->course_id : null, (int) $s->id);
        $joinCourse = $hide ? ProgramAccess::courseById((int) $s->course_id) : null;

        return [
            'id'           => $s->id,
            'source_type'  => 'course_session',
            'course_id'    => $s->course_id,
            'course_title' => $s->course?->title,
            'course_slug'  => $s->course?->slug,
            'title'        => $s->title,
            'description'  => $hide ? ProgramAccess::concealText($s->description, 'description') : $s->description,
            'starts_at'    => $startsAt,
            'start_at'     => $startsAt,
            'ends_at'      => $endsAt,
            'end_at'       => $endsAt,
            'session_date' => $s->start_at?->toDateString(),
            'start_time'   => $s->start_at?->format('H:i'),
            'end_time'     => $s->end_at?->format('H:i'),
            'meeting_url'  => $hide ? null : $s->meeting_link,
            'meeting_link' => $hide ? null : $s->meeting_link,
            'join_url'     => $joinCourse ? ProgramLinks::joinPageUrl($joinCourse, $codes[(int) $s->id] ?? null) : null,
            'recording_url'=> null,
            'location'     => $hide ? ProgramAccess::concealText($s->location, 'location') : $s->location,
            'status'       => $s->status ?? 'draft',
            'is_visible'   => (bool) $s->is_visible,
            'is_cancelled' => $s->status === 'cancelled',
            'type'         => 'course_session',
        ];
    }
}
