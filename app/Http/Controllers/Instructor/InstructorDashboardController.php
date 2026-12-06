<?php

namespace App\Http\Controllers\Instructor;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\LmsSessionResource;
use App\Http\Resources\UserResource;
use App\Models\ClassGroup;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\LmsSession;
use App\Models\PlatformNotification;
use App\Models\Registration;
use App\Models\Workshop;
use App\Support\ProgramAccess;
use App\Support\ProgramAttendanceSignal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstructorDashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user    = $request->user();
        $profile = $user->instructorProfile;

        if (! $profile) {
            return response()->json([
                'success' => true,
                'message' => 'Instructor dashboard data retrieved successfully.',
                'data'    => [
                    'user'                    => UserResource::make($user),
                    'courses_count'           => 0,
                    'workshops_count'         => 0,
                    'students_count'          => 0,
                    'pending_reviews'         => 0,
                    'unread_notifications'    => PlatformNotification::where('user_id', $user->id)->where('is_read', false)->count(),
                    'upcoming_sessions'       => [],
                    'recent_registrations'    => [],
                ],
            ]);
        }

        $courseIds = Course::where('instructor_id', $profile->id)->pluck('id');

        $workshopsCount = Workshop::where('instructor_id', $profile->id)->count();

        // Class groups assigned to this instructor
        $classesCount = ClassGroup::where('instructor_id', $profile->id)->count();

        // Total LMS sessions for instructor's courses or directly assigned
        $lmsSessionQuery = fn ($q) => $q->where(function ($inner) use ($courseIds, $profile) {
            $inner->whereIn('course_id', $courseIds)
                  ->orWhere('instructor_id', $profile->id);
        });

        $sessionsCount = LmsSession::where(function ($q) use ($courseIds, $profile) {
            $q->whereIn('course_id', $courseIds)
              ->orWhere('instructor_id', $profile->id);
        })->count();

        // Sessions that have ended (by real time) but have no attendance records saved yet
        $now         = now();
        $todayDate   = $now->toDateString();
        $currentTime = $now->format('H:i:s');

        // A one-session workshop's attendance belongs to the programs team: its own instructor gets neither its count nor its roster.
        // (also the workshops whose live session is assigned to him without being the course's instructor)
        $ownSessionCourseIds = ProgramAccess::canManage($user) ? collect() : LmsSession::query()->with('workshop:id,course_id')
            ->where('instructor_id', $profile->id)->get(['id', 'course_id', 'workshop_id'])
            ->map(fn (LmsSession $s) => $s->course_id ?: $s->workshop?->course_id);
        $restrictedCourseIds = ProgramAccess::canManage($user) ? [] : ProgramAccess::oneSessionCourseIds($courseIds->merge($ownSessionCourseIds));

        $pendingAttendanceCount = LmsSession::where(function ($q) use ($courseIds, $profile) {
            $q->whereIn('course_id', $courseIds)
              ->orWhere('instructor_id', $profile->id);
        })->when($restrictedCourseIds !== [], fn ($q) => $q
            ->where(fn ($c) => $c->whereNull('course_id')->orWhereNotIn('course_id', $restrictedCourseIds))
            ->whereDoesntHave('workshop', fn ($w) => $w->whereIn('course_id', $restrictedCourseIds))
        )->where(function ($q) use ($todayDate, $currentTime) {
            // Past sessions: date before today OR (today AND end_time has passed)
            $q->whereDate('session_date', '<', $todayDate)
              ->orWhere(function ($inner) use ($todayDate, $currentTime) {
                  $inner->whereDate('session_date', $todayDate)
                        ->whereNotNull('end_time')
                        ->whereTime('end_time', '<', $currentTime);
              });
        })->whereDoesntHave('attendances')
          ->count();

        $studentsCount = Registration::whereIn('course_id', $courseIds)
            ->whereIn('status', RegistrationStatus::activeEnrollment())
            ->distinct('email')
            ->count('email');

        $upcomingSessions = LmsSession::query()
            ->with(['workshop', 'instructor', 'course'])
            ->where(function ($q) use ($courseIds, $profile) {
                $q->where('instructor_id', $profile->id)
                  ->orWhereIn('course_id', $courseIds)
                  ->orWhereHas('workshop', fn ($w) => $w->whereIn('course_id', $courseIds));
            })
            ->where(function ($q) use ($todayDate, $currentTime) {
                // Include any session that has not ended yet (real-time, not DB status)
                $q->whereDate('session_date', '>', $todayDate)
                  ->orWhere(function ($inner) use ($todayDate, $currentTime) {
                      $inner->whereDate('session_date', $todayDate)
                            ->where(function ($t) use ($currentTime) {
                                // No end_time recorded → always include today's sessions
                                $t->whereNull('end_time')
                                  ->orWhereTime('end_time', '>=', $currentTime);
                            });
                  });
            })
            ->orderBy('session_date')
            ->orderBy('start_time')
            ->take(15)
            ->get();

        // Explicit attendance signal on each upcoming / today session: the kind of its program and whether THIS user may take its attendance
        $upcomingItems = LmsSessionResource::collection($upcomingSessions)->resolve();
        $effectiveCourse = fn (LmsSession $s): ?int => $s->course_id ? (int) $s->course_id : ($s->workshop?->course_id ? (int) $s->workshop->course_id : null);
        $kinds   = ProgramAttendanceSignal::kinds($upcomingSessions->map($effectiveCourse));
        $manager = ProgramAccess::canManage($user);
        foreach ($upcomingSessions->values() as $i => $session) {
            $courseId = $effectiveCourse($session);
            $kind     = $courseId !== null ? ($kinds[$courseId] ?? ProgramAttendanceSignal::KIND_COURSE) : ProgramAttendanceSignal::KIND_COURSE;
            $owns     = ($courseId !== null && $courseIds->contains($courseId)) || (int) $session->instructor_id === (int) $profile->id;

            $upcomingItems[$i]['program_kind']       = $kind;
            $upcomingItems[$i]['attendance_allowed'] = ProgramAttendanceSignal::allowed($manager, $kind, $owns);
        }

        $pendingReviews = \App\Models\AssignmentSubmission::query()
            ->where('status', 'submitted')
            ->whereHas('assignment', function ($q) use ($courseIds) {
                $q->whereIn('course_id', $courseIds)
                  ->orWhereHas('workshop', fn ($w) => $w->whereIn('course_id', $courseIds));
            })
            ->count();

        // Recent student registrations for instructor's courses
        // (a workshop's registrants are not listed here: names and e-mails stay with the programs team)
        $recentRegistrations = Registration::with('course:id,title,slug')
            ->whereIn('course_id', $courseIds->reject(fn ($id) => in_array((int) $id, $restrictedCourseIds, true))->values())
            ->where('status', 'Registered')
            ->latest()
            ->take(5)
            ->get()
            ->map(fn ($r) => [
                'id'           => $r->id,
                'full_name'    => $r->full_name,
                'email'        => $r->email,
                'course_title' => $r->course?->title,
                'registered_at'=> $r->created_at,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Instructor dashboard data retrieved successfully.',
            'data'    => [
                'user'                     => UserResource::make($user),
                'courses_count'            => $courseIds->count(),
                'workshops_count'          => $workshopsCount,
                'classes_count'            => $classesCount,
                'students_count'           => $studentsCount,
                'sessions_count'           => $sessionsCount,
                'pending_reviews'          => $pendingReviews,
                'pending_attendance_count' => $pendingAttendanceCount,
                // the same number under the name the instructor screens read (a restricted workshop's sessions are never counted)
                'attendance_pending_count' => $pendingAttendanceCount,
                'unread_notifications'     => PlatformNotification::where('user_id', $user->id)->where('is_read', false)->count(),
                'upcoming_sessions'        => $upcomingItems,
                'recent_registrations'     => $recentRegistrations->values()->all(),
            ],
        ]);
    }

}
