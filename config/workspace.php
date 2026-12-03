<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Departments whose members also see their assigned TICKETS in the workspace
    |--------------------------------------------------------------------------
    |
    | «مساحة العمل المكلّف بها» (GET /api/my-work/workspace) lists a member's assigned tasks; a member of one of these
    | departments sees the tickets assigned to them in the same list. Membership is decided ONLY from the user's actual row
    | in `user_departments` joined to an ACTIVE department (departments.status = 'active') whose canonical `slug` is listed
    | here (App\Support\WorkspaceScope). Never from users.role, never from the users.department text or a displayed name,
    | and never from leading a department without belonging to it.
    |
    | Default: the technology department's slug (the one DepartmentSeeder and DepartmentDefaultMap use). Override with a
    | comma separated environment value, e.g. WORKSPACE_TECH_DEPARTMENT_SLUGS="technology,tech-support".
    | Slugs are canonical lowercase (trimmed and lowercased here); an empty list fails closed: nobody is a tech member.
    |
    */
    'tech_department_slugs' => array_values(array_unique(array_filter(array_map(
        fn ($slug) => strtolower(trim((string) $slug)),
        explode(',', (string) env('WORKSPACE_TECH_DEPARTMENT_SLUGS', 'technology'))
    ), fn ($slug) => $slug !== ''))),

    /*
    |--------------------------------------------------------------------------
    | Caps of the two lists in GET /api/my-work/workspace
    |--------------------------------------------------------------------------
    |
    | Most rows each list returns. When the real total is larger, meta.tasks_truncated / meta.tickets_truncated say which list
    | was cut (meta.truncated is true when either was). GET /my-work/tasks keeps its own fixed cap (MyWorkTaskList::LIMIT).
    | Ticket rows are the full (non-lite) rows the detail panel needs, so keep the ticket cap moderate.
    |
    */
    'max_tasks' => (int) env('WORKSPACE_MAX_TASKS', 300),

    'max_tickets' => (int) env('WORKSPACE_MAX_TICKETS', 200),

];
