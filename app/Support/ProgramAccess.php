<?php

namespace App\Support;

use App\Http\Middleware\RoleMiddleware;
use App\Models\ClassGroupStudent;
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
     * Whether this viewer is outside the link's owners (staff and the assigned instructor, see seesRawMeetingLink). ONE rule for
     * workshops AND courses. Once a meeting has an EMC join path, a participant never receives its external link in a list, a detail, a
     * calendar or a mail: it leaves the server only in the 200 response of POST /api/programs/{slug}/join (and .../sessions/{code}/join),
     * after the checks of ProgramJoinService. A meeting with NO join path (concealsCourseSessionLink / concealsLmsSessionLink /
     * concealsProgramLink) keeps its legacy link for its own audience only. No course = no program = legacy payload.
     *
     * Decided by the viewer and the course id alone, never by which course columns happened to be eager-loaded.
     */
    public static function concealsMeetingLink(?User $viewer, ?Course $course, ?int $lmsSessionInstructorId = null): bool
    {
        return $course !== null && ! self::seesRawMeetingLink($viewer, $course, $lmsSessionInstructorId);
    }

    /**
     * The same rule for a legacy live session. A session tied to a program ONLY through its workshop row (course_id null) is a program
     * meeting too, so it is concealed even when no course could be loaded.
     */
    public static function concealsLmsSessionLink(?User $viewer, LmsSession $session): bool
    {
        if (self::isLinkStaff($viewer)) {
            return false;
        }

        // A live session can be concealed only when a program meeting exists to join through (POST .../join resolves occurrences only):
        // without one the learner would have no way in, so its link keeps its previous behaviour.
        if (! self::hasJoinPath($session)) {
            return false;
        }

        $courseId = self::courseIdOfLmsSession($session);
        if ($courseId === null) {
            return $session->workshop_id !== null;
        }

        return self::concealsMeetingLinkOfCourseId($viewer, $courseId, $session->instructor_id !== null ? (int) $session->instructor_id : null);
    }

    /**
     * Whether POST .../join can take the learner into this live session: a program occurrence references it, or it belongs to a
     * one-session program (workshop) whose single program meeting is joined from the program page. A live session of a multi-session
     * course that no occurrence references has no EMC join path, so its link stays openable.
     */
    private static function hasJoinPath(LmsSession $session): bool
    {
        $course = self::courseOfLmsSession($session);

        return self::joinPathExists('lms_session', (int) $session->getKey(), $course);
    }

    /**
     * The curriculum-session rule: concealed for a participant only when the session has an EMC join path (its program meeting, or the
     * program page of a one-session program). A session the journey could not link (no or invalid times, never backfilled) keeps the
     * access it had: its link for the participant the surface already admits.
     */
    public static function concealsCourseSessionLink(?User $viewer, ?int $courseId, int $sessionId): bool
    {
        if ($courseId === null || ! self::concealsMeetingLinkOfCourseId($viewer, $courseId)) {
            return false;
        }

        return self::joinPathExists('course_session', $sessionId, self::courseById($courseId));
    }

    /**
     * A curriculum session with no EMC join path keeps its legacy link, but only for its own audience: a hidden session, or one scoped
     * to a class group the viewer is not an active member of, never hands its link (nor a link pasted in its free text) to a participant.
     * Staff and the instructor assigned to the course are never withheld. No course = no program = not decided here.
     */
    public static function withholdsSessionFromAudience(?User $viewer, ?int $courseId, ?int $classGroupId, mixed $visible): bool
    {
        if ($courseId === null || ! self::concealsMeetingLinkOfCourseId($viewer, $courseId)) {
            return false;
        }
        if ($visible !== null && ! (bool) $visible) {   // NULL = visible (the content lists treat it so)
            return true;
        }

        return $classGroupId !== null && ! in_array($classGroupId, self::activeClassGroupIds($viewer), true);
    }

    /** @return list<int> the class groups the viewer is an active member of (one query per viewer per request) */
    private static function activeClassGroupIds(?User $viewer): array
    {
        if ($viewer === null) {
            return [];
        }

        return self::memo('class_groups', $viewer, fn () => ClassGroupStudent::query()
            ->where('user_id', $viewer->id)
            ->whereIn('status', ClassGroupStudent::ACTIVE_STATUSES)
            ->pluck('class_group_id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    /** Batched (ProgramLinks memo): the session's own program meeting, else the program-level meeting of a one-session program. */
    private static function joinPathExists(string $kind, int $sessionId, ?Course $course): bool
    {
        if (isset(ProgramLinks::occurrenceCodes($kind, [$sessionId])[$sessionId])) {
            return true;
        }

        if ($course === null) {
            return false;
        }
        $id = (int) $course->getKey();

        // the (batched) program-level meeting first: only a course that has one needs the one-session test, read once per request
        if (! (ProgramLinks::programLevelMeetings([$id])[$id] ?? false)) {
            return false;
        }
        $bag  = request()->attributes;
        $name = 'program_access.one_session.'.$id;
        if (! $bag->has($name)) {
            $bag->set($name, self::isOneSession($course));
        }

        return (bool) $bag->get($name);
    }

    /** Loads every course of a list in ONE query into the per-request course memo (courseById then reads it). */
    public static function primeCourses(iterable $courseIds): void
    {
        $bag     = request()->attributes;
        $missing = collect($courseIds)->filter()->map(fn ($id) => (int) $id)->unique()
            ->reject(fn (int $id) => $bag->has('program_access.course.'.$id))->values();
        if ($missing->isEmpty()) {
            return;
        }
        $found = Course::withTrashed()->whereIn('id', $missing->all())->get()->keyBy(fn (Course $c) => (int) $c->id);
        foreach ($missing as $id) {
            $bag->set('program_access.course.'.$id, $found->get($id));
        }
    }

    /** Primes the course memo and the join-path lookups of a list of meetings in a fixed number of queries, whatever its length. */
    public static function primeJoinPaths(string $kind, iterable $sessions): void
    {
        $rows = collect($sessions);
        if ($rows->isEmpty()) {
            return;
        }
        $courseIds = $rows->map(fn ($s) => $s->course_id ?? null)->filter()->values();
        self::primeCourses($courseIds);
        ProgramLinks::occurrenceCodes($kind, $rows->pluck('id'));
        ProgramLinks::programLevelMeetings($courseIds);
    }

    /** The program a legacy live session belongs to: its course, else its workshop's course (read once per request). */
    public static function courseOfLmsSession(LmsSession $session): ?Course
    {
        return self::courseById(self::courseIdOfLmsSession($session));
    }

    private static function courseIdOfLmsSession(LmsSession $session): ?int
    {
        $id = $session->course_id ?? ($session->workshop_id !== null ? $session->workshop?->course_id : null);

        return $id === null ? null : (int) $id;
    }

    /**
     * Who still sees the external link: programs managers (admin / super / tech / department manager / programs_manager / the
     * `manage_programs` permission), the executive admin, and the instructor assigned to THAT course (or to that live session).
     * Being an instructor elsewhere, or having any other role, grants nothing: learning is not a role.
     */
    public static function seesRawMeetingLink(?User $viewer, ?Course $course, ?int $lmsSessionInstructorId = null): bool
    {
        if ($viewer === null) {
            return false;
        }
        if (self::isLinkStaff($viewer)) {
            return true;
        }
        if ($course === null) {
            return false;
        }

        $profileId = self::memo('profile', $viewer, fn () => self::instructorProfileId($viewer));
        if ($profileId === null) {
            return false;
        }

        return ($lmsSessionInstructorId !== null && $lmsSessionInstructorId === (int) $profileId)
            || self::courseInstructorId($course) === (int) $profileId;
    }

    /**
     * The same rule from a course id (a row that never loaded its course): staff short-circuit without any query, everybody else
     * loads the course ONCE per request.
     */
    public static function concealsMeetingLinkOfCourseId(?User $viewer, ?int $courseId, ?int $lmsSessionInstructorId = null): bool
    {
        if ($courseId === null || self::isLinkStaff($viewer)) {
            return false;
        }

        $course = self::courseById($courseId);

        // an id with no course row behind it is still a program meeting: nothing to show
        return $course === null || self::concealsMeetingLink($viewer, $course, $lmsSessionInstructorId);
    }

    /** Hosts of the common conferencing services (the dot-escaped alternation used by the two patterns below). */
    private const CONFERENCING_HOSTS = 'zoom\.us|zoom\.com|zoomgov\.com|meet\.google\.com|teams\.microsoft\.com|teams\.live\.com|webex\.com|whereby\.com|gotomeeting\.com|gotomeet\.me|bluejeans\.com|skype\.com|meet\.jit\.si';

    /**
     * Free text of a program meeting (its `location` / `description`) as THIS viewer may read it. A pasted meeting link in free text is
     * the same secret as the link column, so for a viewer who may not see the raw link:
     *   - `location` that holds an http(s):// or www. URL or a known conferencing host is dropped entirely (null);
     *   - `description` only loses its conferencing-host URLs, the rest of the text stays.
     * Staff and the course's own instructor get the text untouched. $courseOrId null = not a program meeting: untouched.
     *
     * @param  'location'|'description'  $kind
     */
    public static function visibleText(?User $viewer, Course|int|null $courseOrId, ?string $text, ?int $sessionInstructorId = null, string $kind = 'location'): ?string
    {
        if ($text === null || $text === '' || $courseOrId === null) {
            return $text;
        }

        $conceal = $courseOrId instanceof Course
            ? self::concealsMeetingLink($viewer, $courseOrId, $sessionInstructorId)
            : self::concealsMeetingLinkOfCourseId($viewer, $courseOrId, $sessionInstructorId);

        return $conceal ? self::concealText($text, $kind) : $text;
    }

    /** The same text rule when the caller already decided the viewer must not see links (public catalog, a precomputed $hide). */
    public static function concealText(?string $text, string $kind = 'location'): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        if ($kind === 'description') {
            $clean = preg_replace('#(?<![@\w.\-])(?:https?://)?(?:[a-z0-9\-]+\.)*(?:'.self::CONFERENCING_HOSTS.')(?![a-z0-9\-])[^\s<>"\']*#iu', '', $text);
            if ($clean === null) {
                return null;   // a regex failure (invalid UTF-8, backtrack limit) must fail CLOSED, never hand the text back
            }
            if ($clean === $text) {
                return $text;
            }
            $clean = trim((string) preg_replace('/[ \t]{2,}/u', ' ', $clean));

            return $clean === '' ? null : $clean;
        }

        $found = preg_match('#https?://|(?<![a-z0-9])www\.|(?<![@\w.\-])(?:[a-z0-9\-]+\.)*(?:'.self::CONFERENCING_HOSTS.')(?![a-z0-9\-])#iu', $text);

        // 0 = no link; 1 = a link; false = the regex failed (invalid UTF-8, backtrack limit): fail CLOSED
        return $found === 0 ? $text : null;
    }

    /** A course by id, read once per request (withTrashed: a soft-deleted program still hides its link). */
    public static function courseById(?int $courseId): ?Course
    {
        if ($courseId === null) {
            return null;
        }
        $bag  = request()->attributes;
        $name = 'program_access.course.'.$courseId;
        if (! $bag->has($name)) {
            $bag->set($name, Course::withTrashed()->find($courseId));
        }

        return $bag->get($name);
    }

    private static function isLinkStaff(?User $viewer): bool
    {
        return $viewer !== null && self::memo('staff', $viewer, fn () => self::canManage($viewer) || RoleMiddleware::passes($viewer, ['executive_admin']));
    }

    /** Per-request memo (a request attribute), so a list of sessions asks the database once per viewer, not once per row. */
    private static function memo(string $key, User $viewer, \Closure $compute): mixed
    {
        $bag  = request()->attributes;
        $name = 'program_access.'.$key.'.'.$viewer->id.'.'.$viewer->role;
        if (! $bag->has($name)) {
            $bag->set($name, $compute());
        }

        return $bag->get($name);
    }

    private static function courseInstructorId(Course $course): ?int
    {
        $id = array_key_exists('instructor_id', $course->getAttributes())
            ? $course->getAttribute('instructor_id')
            : Course::withTrashed()->whereKey($course->id)->value('instructor_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * A program's OWN link (the course-level one) on a participant's enrolled-course card: concealed only once the program has a meeting
     * in the journey, i.e. something its EMC page can let the learner join. A program the journey does not know yet (never backfilled)
     * keeps the access it had, so nobody loses their way in before the deploy-time backfill runs.
     */
    public static function concealsProgramLink(?User $viewer, ?Course $course): bool
    {
        return $course !== null && self::concealsMeetingLink($viewer, $course)
            && (ProgramLinks::programMeetings([(int) $course->getKey()])[(int) $course->getKey()] ?? false);
    }

    /** The EMC program page for that card, or null when the program's own link is not concealed (see concealsProgramLink). */
    public static function programJoinUrl(?User $viewer, ?Course $course): ?string
    {
        return $course !== null && self::concealsProgramLink($viewer, $course) ? ProgramLinks::programUrl($course) : null;
    }

    /**
     * The EMC page that replaces a concealed meeting link: the program page (null when the link is not concealed).
     * For a meeting of a course use ProgramLinks::joinPageUrl with its occurrence code to land on the meeting's own page.
     */
    public static function joinUrl(?User $viewer, ?Course $course, ?string $occurrenceCode = null, ?int $lmsSessionInstructorId = null): ?string
    {
        return $course !== null && self::concealsMeetingLink($viewer, $course, $lmsSessionInstructorId)
            ? ProgramLinks::joinPageUrl($course, $occurrenceCode)
            : null;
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
     * The account a guest registration of this e-mail may be LINKED to (registration.user_id written): only an account that PROVED it
     * owns the address (email_verified_at), compared as LOWER(TRIM(email)), the oldest first when several match: the rule of
     * effectiveUserIds below. ONE lookup for registrations:link-users, emc:repair-enrollments and POST /admin/registrations/repair-links.
     */
    public static function verifiedAccountIdForEmail(?string $email): ?int
    {
        $norm = mb_strtolower(trim((string) $email));
        if ($norm === '') {
            return null;
        }

        $id = User::query()
            ->whereNotNull('email_verified_at')
            ->whereRaw('LOWER(TRIM(email)) = ?', [$norm])
            ->orderBy('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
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

        if (self::courseInstructorId($course) === $profileId) {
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
