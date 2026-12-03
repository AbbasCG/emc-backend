<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The action permission «دعوة المدربين الجدد وإدارة دعواتهم», as a row of `permissions` (group `courses_g`, shown as «إدارة الدورات
 * والمسارات» in «الأدوار والصلاحيات» and in «مركز التحكم بالوصول ← المستخدمون ← صلاحيات الإجراءات»):
 *
 *   instructor_invitations.manage   (in Permissions::all(): super_admin / tech_admin hold it)
 *
 * It lets someone, from the course create / edit page, look an email up, invite a NEW instructor to a course (a draft), send the link
 * again and cancel an invitation. It is NOT the ambassador permission (ambassadors.activate_account) and neither implies the other.
 * It does not allow publishing the course, choosing an existing instructor (that stays with the course routes) or changing any account.
 *
 * GRANTS. The routes also keep the role list of the admin-courses group, so the permission is granted additively to the two roles that
 * run course creation (the owner's «programs staff» and the platform admin):
 *
 *   programs_manager, admin
 *
 * A role without a row in `roles` is skipped (Permissions::forRole() is its fallback and carries the same default); every other role and
 * every person gets NOTHING here: the owner grants it from the UI. Nothing is revoked or overwritten.
 *
 * Idempotent (safe to re-run); down() removes exactly what up() adds (role grants and per-user assignments cascade with the row).
 */
return new class extends Migration
{
    private const NAME = 'instructor_invitations.manage';

    private const GROUP = 'courses_g';

    /** @var list<string> */
    private const GRANTED_ROLES = ['programs_manager', 'admin'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $row = [
            'display_name' => 'Invite new instructors to courses',
            'group' => self::GROUP,
            'description' => 'SENSITIVE: lets the holder create an instructor account for ANY email address they type, with no further approval. From the course create / edit page: look an email up, invite a NEW instructor to a DRAFT course (an emailed single-use link, valid 72 hours, through which the person completes their own profile and chooses their password; the account is then created as an active, email-verified instructor), send the link again and cancel an invitation. An email that already belongs to an account is shown for review and that account is never changed. Does not allow publishing a course. Grant it only to people trusted to decide who becomes an instructor.',
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('permissions', 'label_ar') && Schema::hasColumn('permissions', 'description_ar')) {
            $row += [
                'label_ar' => 'دعوة المدربين الجدد وإدارة دعواتهم',
                'description_ar' => 'صلاحية حسّاسة: تتيح لحاملها إنشاء حساب مدرب لأي بريد إلكتروني يكتبه، دون موافقة إضافية. من صفحة إنشاء الدورة أو تعديلها: البحث عن بريد إلكتروني ودعوة مدرب جديد إلى دورة في حالة مسودة برابط يصل بالبريد ويُستعمل مرة واحدة وتدوم صلاحيته 72 ساعة، يكمل منه المدرب ملفه ويختار كلمة مروره بنفسه، فيُنشأ له حساب مدرب مفعّل وموثّق البريد، وإعادة إرسال الرابط وإلغاء الدعوة. إن كان البريد يخص حسابًا قائمًا فيُعرض للمراجعة ولا يتغير ذلك الحساب أبدًا. لا تتيح نشر الدورة. امنحها فقط لمن يُوثق بقراره في من يصبح مدربًا.',
            ];
        }

        $existing = DB::table('permissions')->where('name', self::NAME)->first();
        if ($existing) {
            // Re-run: fill only what is still empty, never overwrite a label or description an admin edited.
            $fill = ['updated_at' => $now];
            foreach (['display_name', 'group', 'description', 'label_ar', 'description_ar'] as $column) {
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
            $has = DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
            if (! $has) {
                DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    /** Only when the delegation tree exists already (an empty table is filled completely by PermissionNodeSeeder on first use). */
    private function addDelegationNode($now): void
    {
        if (! Schema::hasTable('permission_nodes') || ! DB::table('permission_nodes')->exists()
            || DB::table('permission_nodes')->where('key', self::NAME)->exists()) {
            return;
        }

        $section = DB::table('permission_nodes')->where('key', 'section.'.self::GROUP)->first();
        if (! $section) {
            return; // no courses section in this tree: PermissionNodeSeeder places the node when it next runs
        }

        DB::table('permission_nodes')->insert([
            'parent_id' => $section->id, 'node_type' => 'action', 'key' => self::NAME, 'slug' => 'instructor-invitations-manage',
            'label_ar' => 'دعوة المدربين الجدد وإدارة دعواتهم', 'label_en' => 'Invite new instructors to courses',
            'description_ar' => 'دعوة مدرب جديد إلى دورة وإعادة إرسال الدعوة وإلغاؤها من صفحة الدورة.', 'permission_name' => self::NAME,
            'sort_order' => (int) DB::table('permission_nodes')->max('sort_order') + 1, 'is_active' => true, 'is_system' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }
};
