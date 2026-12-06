<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The action permission «إدارة تقييم البرنامج», as a row of `permissions` (group `education`, so it appears in «الأدوار والصلاحيات»
 * and can be granted to a role or to one person under «مركز التحكم بالوصول ← المستخدمون ← صلاحيات الإجراءات»):
 *
 *   program_evaluations.manage   (in Permissions::all(): super_admin / tech_admin hold it)
 *
 * It lets someone open, pause, reopen, change the validity of, or cancel the evaluation of ONE program
 * (POST/PUT /api/admin/programs/{course}/evaluation-control/*). Those routes need the program pages' READ gate (a programs role of
 * ProgramAccess::MANAGER_ROLES or manage_programs) AND this permission: no role passes by its role alone.
 *
 * GRANTS (deploys do not run seeders): additively to the role rows
 *
 *   admin, programs_manager
 *
 * (Permissions::forRole() carries the same default for a role without a row). NOT department_manager; no person is granted anything.
 * Nothing is revoked or overwritten. Idempotent (safe to re-run); down() removes exactly what up() adds (role grants and per-user
 * assignments cascade with the row).
 */
return new class extends Migration
{
    private const NAME = 'program_evaluations.manage';

    /** @var list<string> */
    private const GRANTED_ROLES = ['admin', 'programs_manager'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $row = [
            'display_name' => 'Manage program evaluations',
            'group' => 'education',
            'description' => 'Open, pause, reopen, change the validity of, or cancel (final) the post-program evaluation of a workshop or course. Received answers and their reports are never deleted. Does not allow editing the program or the questions.',
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('permissions', 'label_ar') && Schema::hasColumn('permissions', 'description_ar')) {
            $row += [
                'label_ar' => 'إدارة تقييم البرنامج',
                'description_ar' => 'فتح تقييم الورشة أو الدورة، وإيقافه مؤقتًا، وإعادة فتحه، وتعديل مدة صلاحيته، وإلغاؤه نهائيًا. الإجابات المستلمة وتقاريرها لا تُحذف أبدًا. لا تتيح تعديل البرنامج ولا أسئلة التقييم.',
            ];
        }

        $existing = DB::table('permissions')->where('name', self::NAME)->first();
        if ($existing) {
            // Re-run: fill only what is still empty, never overwrite a label or description an admin edited.
            $fill = ['updated_at' => $now];
            foreach (['display_name', 'description', 'label_ar', 'description_ar'] as $column) {
                if (array_key_exists($column, $row) && trim((string) ($existing->{$column} ?? '')) === '') {
                    $fill[$column] = $row[$column];
                }
            }
            DB::table('permissions')->where('name', self::NAME)->update($fill);
        } else {
            DB::table('permissions')->insert($row + ['name' => self::NAME, 'created_at' => $now]);
        }

        $this->grantToExistingRoles();
        $this->addDelegationNode($now);
    }

    /** Additive: a grant already there is left alone, a role with no row is skipped, no other role is touched. */
    private function grantToExistingRoles(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('name', self::NAME)->value('id');
        if ($permissionId === null) {
            return;
        }

        foreach (self::GRANTED_ROLES as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->value('id');
            if ($roleId === null) {
                continue;
            }
            if (! DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
                DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('permission_nodes')) {
            DB::table('permission_nodes')->where('key', self::NAME)->delete();
        }

        if (Schema::hasTable('permissions')) {
            // permission_role, user_permission_assignments and delegatable_permissions rows cascade with the permission.
            DB::table('permissions')->where('name', self::NAME)->delete();
        }
    }

    /** Only when the delegation tree exists already (an empty table is filled completely by PermissionNodeSeeder on first use). */
    private function addDelegationNode($now): void
    {
        if (! Schema::hasTable('permission_nodes') || ! DB::table('permission_nodes')->exists()
            || DB::table('permission_nodes')->where('key', self::NAME)->exists()) {
            return;
        }

        $section = DB::table('permission_nodes')->where('key', 'section.education')->first();
        if (! $section) {
            return; // no education section in this tree: PermissionNodeSeeder places the node when it next runs
        }

        DB::table('permission_nodes')->insert([
            'parent_id' => $section->id, 'node_type' => 'action', 'key' => self::NAME, 'slug' => 'program-evaluations-manage',
            'label_ar' => 'إدارة تقييم البرنامج', 'label_en' => 'Manage program evaluations',
            'description_ar' => 'فتح التقييم وإيقافه مؤقتًا وإعادة فتحه وتعديل صلاحيته وإلغاؤه.', 'permission_name' => self::NAME,
            'sort_order' => (int) DB::table('permission_nodes')->max('sort_order') + 1, 'is_active' => true, 'is_system' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }
};
