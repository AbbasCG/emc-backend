<?php

namespace App\Support;

/**
 * The explicit signal the instructor payloads carry so the screens never guess the kind of a program or whether this user may take its
 * attendance:
 *
 *   program_kind        'workshop' | 'course'   the very rule of ProgramAccess::isOneSession (one predicate for every guard)
 *   attendance_allowed  bool                    may THIS user take / save the attendance of it: a programs manager always, the assigned
 *                                               instructor only for a COURSE (never for a one-session workshop)
 */
final class ProgramAttendanceSignal
{
    public const KIND_WORKSHOP = 'workshop';

    public const KIND_COURSE = 'course';

    /**
     * @param  iterable<int|null>  $courseIds
     * @param  array<int, \App\Models\Course>  $loaded  courses already in memory (id => Course) that carry program_type / session_format
     * @return array<int, string>  course id => kind
     */
    public static function kinds(iterable $courseIds, array $loaded = []): array
    {
        $ids = collect($courseIds)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $workshops = array_flip(ProgramAccess::oneSessionCourseIds($ids, $loaded));

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = isset($workshops[$id]) ? self::KIND_WORKSHOP : self::KIND_COURSE;
        }

        return $out;
    }

    /**
     * @param  bool  $manager  ProgramAccess::canManage(user), computed once per request
     * @param  bool  $owns     the user is the instructor of this program / session (irrelevant for a manager)
     */
    public static function allowed(bool $manager, string $kind, bool $owns): bool
    {
        return $manager || ($kind === self::KIND_COURSE && $owns);
    }
}
