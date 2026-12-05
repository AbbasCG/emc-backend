<?php

namespace App\Support;

use App\Http\Middleware\RoleMiddleware;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Instructor;
use App\Models\LmsSession;
use App\Models\ProgramOccurrence;
use App\Models\Registration;
use App\Models\User;
use App\Models\Workshop;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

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

    /**
     * Whether the course is a one-session workshop FOR ACCESS PURPOSES: the display rule (CourseDisplay::isOneSession), plus the legacy
     * shapes that never got `one_session` written: a row in `workshops` pointing at the course, or program_type = 'workshop' with no more
     * than one meeting. One predicate for every attendance / roster guard.
     */
    public static function isOneSession(Course $course): bool
    {
        return self::oneSessionCourseIds([$course->id], [$course->id => $course]) !== [];
    }

    /**
     * Whether the raw external meeting link of this program must be withheld from this viewer: a ONE-SESSION workshop's link leaves the
     * server only from POST /api/programs/{slug}/join (window + enrollment enforced, the attempt recorded). Programs managers and the
     * program's own instructor keep seeing it. Multi-meeting courses keep their legacy payloads.
     */
    public static function concealsMeetingLink(?User $viewer, ?Course $course): bool
    {
        if ($course === null || ! self::isOneSession($course)) {
            return false;
        }

        return ! ($viewer !== null && (self::canManage($viewer) || self::teachesProgram($viewer, $course)));
    }

    /** The program page that holds the «انضمام» button (what replaces a concealed meeting link): null when the link is not concealed. */
    public static function joinUrl(?User $viewer, ?Course $course): ?string
    {
        return $course !== null && self::concealsMeetingLink($viewer, $course) ? ProgramLinks::programUrl($course) : null;
    }

    /** The DISPLAY rule (kind «workshop» vs «course» on the share page): exactly CourseDisplay::isOneSession, nothing legacy. */
    public static function isOneSessionForDisplay(Course $course): bool
    {
        return CourseDisplay::isOneSession($course->program_type, $course->session_format);
    }

    /**
     * Refuses (403 WORKSHOP_ATTENDANCE_RESTRICTED) a non-manager who reaches for the roster / attendance of a one-session workshop through
     * a legacy instructor endpoint. Programs managers pass.
     *
     * @throws HttpResponseException
     */
    public static function refuseWorkshopRoster(?User $user, ?int $courseId): void
    {
        if ($courseId === null || self::canManage($user) || self::oneSessionCourseIds([$courseId]) === []) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'success' => false,
            'code'    => self::WORKSHOP_ATTENDANCE_RESTRICTED,
            'message' => self::WORKSHOP_ATTENDANCE_RESTRICTED_AR,
        ], 403));
    }

    private static function isLegacyWorkshopType(?string $programType): bool
    {
        return strtolower(trim((string) $programType)) === 'workshop';
    }

    /**
     * The user each registration stands for, keyed by registration id: its own account, else the VERIFIED account that has the same
     * e-mail (a guest who registered first and opened an account later). ONE rule for join, attendance, participants and the
     * evaluation, so such a participant can be recorded and gets the invitation. SQL twin: ProgramParticipantsService::EFFECTIVE_USER_SQL.
     *
     * @param  iterable<Registration>  $registrations
     * @return array<int, int|null>  registration id => user id
     */
    public static function effectiveUserIds(iterable $registrations): array
    {
        $registrations = collect($registrations);

        $emails = $registrations->filter(fn (Registration $r) => $r->user_id === null && trim((string) $r->email) !== '')
            ->map(fn (Registration $r) => mb_strtolower(trim((string) $r->email)))->unique()->values();

        $byEmail = $emails->isEmpty() ? collect() : User::query()
            ->whereNotNull('email_verified_at')
            ->whereIn(DB::raw('LOWER(email)'), $emails->all())
            ->orderBy('id')
            ->get(['id', 'email'])
            ->unique(fn (User $u) => mb_strtolower((string) $u->email))
            ->mapWithKeys(fn (User $u) => [mb_strtolower((string) $u->email) => (int) $u->id]);

        $out = [];
        foreach ($registrations as $r) {
            $out[(int) $r->id] = $r->user_id !== null
                ? (int) $r->user_id
                : ($byEmail->get(mb_strtolower(trim((string) $r->email))) ?? null);
        }

        return $out;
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
     * @param  array<int, Course>  $loaded  courses already in memory (id => Course), saving the lookup
     * @return list<int>
     */
    public static function oneSessionCourseIds(iterable $courseIds, array $loaded = []): array
    {
        $ids = collect($courseIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $withWorkshopRows = Workshop::withTrashed()->whereIn('course_id', $ids->all())->pluck('course_id')->map(fn ($id) => (int) $id)->flip();

        $courses = $loaded !== [] ? collect($loaded)->only($ids->all())->values() : Course::withTrashed()->whereIn('id', $ids->all())->get(['id', 'program_type', 'session_format']);

        // a legacy program_type = 'workshop' is one-session only when it really has a single meeting
        $legacy = $courses->filter(fn (Course $c) => ! CourseDisplay::isOneSession($c->program_type, $c->session_format)
            && ! $withWorkshopRows->has((int) $c->id) && self::isLegacyWorkshopType($c->program_type))->pluck('id')->all();
        $manyMeetings = [];
        if ($legacy !== []) {
            $occurrences = ProgramOccurrence::query()->whereIn('course_id', $legacy)->selectRaw('course_id, COUNT(*) as c')->groupBy('course_id')->pluck('c', 'course_id');
            $sessions    = CourseSession::query()->whereIn('course_id', $legacy)->selectRaw('course_id, COUNT(*) as c')->groupBy('course_id')->pluck('c', 'course_id');
            foreach ($legacy as $id) {
                if (max((int) ($occurrences[$id] ?? 0), (int) ($sessions[$id] ?? 0)) > 1) {
                    $manyMeetings[(int) $id] = true;
                }
            }
        }

        return $courses
            ->filter(fn (Course $c) => CourseDisplay::isOneSession($c->program_type, $c->session_format)
                || $withWorkshopRows->has((int) $c->id)
                || (self::isLegacyWorkshopType($c->program_type) && ! isset($manyMeetings[(int) $c->id])))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
