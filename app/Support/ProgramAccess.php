<?php

namespace App\Support;

use App\Http\Middleware\RoleMiddleware;
use App\Models\Course;
use App\Models\Instructor;
use App\Models\LmsSession;
use App\Models\ProgramOccurrence;
use App\Models\User;

/**
 * Who may do what with a program in the program journey, decided in ONE place.
 *
 *   manager     the very gate the `/api/admin/courses*` routes use (`role:admin,super_admin,tech_admin,department_manager,programs_manager`)
 *               OR the delegated `manage_programs` permission. Managers review, confirm and approve attendance of every program.
 *   instructor  the instructor ASSIGNED to the course (`courses.instructor_id` = his Instructor row, or, for a meeting that came from a
 *               legacy live session, that session's instructor). Another instructor is nobody.
 *
 * A one-session workshop is deliberately NOT attendance-managed by its own instructor (see WORKSHOP_ATTENDANCE_RESTRICTED).
 */
final class ProgramAccess
{
    /** The roles of the admin-courses route group; kept identical to routes/api.php. */
    public const MANAGER_ROLES = ['admin', 'super_admin', 'tech_admin', 'department_manager', 'programs_manager'];

    /** 403 code: the workshop's own instructor tried to read / write its attendance. */
    public const WORKSHOP_ATTENDANCE_RESTRICTED = 'WORKSHOP_ATTENDANCE_RESTRICTED';

    public const WORKSHOP_ATTENDANCE_RESTRICTED_AR = 'حضور الورشة يُدار من فريق البرامج فقط، ولا يمكن للمدرّب تسجيله أو الاطّلاع عليه.';

    public static function canManage(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return RoleMiddleware::passes($user, self::MANAGER_ROLES) || $user->hasPermission(Permissions::MANAGE_PROGRAMS);
    }

    public static function isOneSession(Course $course): bool
    {
        return CourseDisplay::isOneSession($course->program_type, $course->session_format);
    }

    /** The instructor profile id of a user (null when he has none). */
    public static function instructorProfileId(User $user): ?int
    {
        $id = Instructor::query()->where('user_id', $user->id)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Whether this user is the instructor assigned to the course (or to the legacy session this meeting came from). */
    public static function teachesProgram(User $user, Course $course, ?ProgramOccurrence $occurrence = null): bool
    {
        $profileId = self::instructorProfileId($user);
        if ($profileId === null) {
            return false;
        }

        if ((int) $course->instructor_id === $profileId) {
            return true;
        }

        return $occurrence?->lms_session_id !== null
            && LmsSession::query()->whereKey($occurrence->lms_session_id)->where('instructor_id', $profileId)->exists();
    }

    /**
     * Of these course ids, the ones that are one-session workshops (decided by CourseDisplay::isOneSession, never by program_type alone).
     *
     * @param  iterable<int|null>  $courseIds
     * @return list<int>
     */
    public static function oneSessionCourseIds(iterable $courseIds): array
    {
        $ids = collect($courseIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return Course::withTrashed()->whereIn('id', $ids->all())->get(['id', 'program_type', 'session_format'])
            ->filter(fn (Course $c) => CourseDisplay::isOneSession($c->program_type, $c->session_format))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
