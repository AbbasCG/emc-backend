<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who sees TICKETS in the assignee workspace («مساحة العمل المكلّف بها»), decided on the server and nowhere else.
 *
 * A user is a technology member only when they have a `user_departments` row pointing at a department that is
 * ACTIVE (departments.status = 'active') and whose canonical slug is listed in config('workspace.tech_department_slugs').
 *
 * Deliberately NOT used: users.role (tech_admin, department_manager ...), the free-text users.department column, any displayed
 * department name, and departments.leader_id (leading a department without belonging to it is not membership). A department that
 * is inactive or archived confers nothing.
 */
class WorkspaceScope
{
    public const SCOPE_TASKS = 'tasks';

    public const SCOPE_TASKS_AND_TICKETS = 'tasks_and_tickets';

    public static function isTechMember(User $user): bool
    {
        // Canonical slugs are lowercase; normalise here too so a value set at runtime behaves like the config file's. Empty = fail closed.
        $slugs = array_values(array_unique(array_filter(array_map(
            fn ($slug) => strtolower(trim((string) $slug)),
            (array) config('workspace.tech_department_slugs', ['technology'])
        ), fn ($slug) => $slug !== '')));
        if ($slugs === []) {
            return false;
        }

        return DB::table('user_departments')
            ->join('departments', 'departments.id', '=', 'user_departments.department_id')
            ->where('user_departments.user_id', $user->id)
            ->where('departments.status', 'active')
            ->whereIn('departments.slug', $slugs)
            ->exists();
    }

    /** `tasks` for everybody, `tasks_and_tickets` for a technology member. */
    public static function for(User $user): string
    {
        return self::isTechMember($user) ? self::SCOPE_TASKS_AND_TICKETS : self::SCOPE_TASKS;
    }
}
