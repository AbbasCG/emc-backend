<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The action permission «تفعيل حساب السفير», as a row of `permissions` (group «الموارد البشرية», Arabic label and description; grantable
 * to a role or to one person under «مركز التحكم بالوصول ← المستخدمون ← صلاحيات الإجراءات»):
 *
 *   ambassadors.activate_account   تفعيل حساب السفير   (in Permissions::all(): super_admin / tech_admin hold it)
 *
 * THIS MIGRATION GRANTS NOTHING TO ANY ROLE OR PERSON. It lets someone run POST /api/admin/ambassador-applications/{id}/activate-account:
 * switch the linked account's role to «سفير» (after an explicit confirmation when the account holds another role), turn the profile on
 * and send the activation message once. Idempotent; down() removes exactly what up() adds.
 */
return new class extends Migration
{
    private const NAME = 'ambassadors.activate_account';

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $row = [
            'display_name' => 'Activate ambassador account',
            'group' => 'hr',
            'description' => 'Activate an approved ambassador account: switch the linked account role to ambassador (with explicit confirmation when it holds another role), turn the profile on and send the activation message once. Recorded in the audit log with who, when and the role before and after.',
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('permissions', 'label_ar') && Schema::hasColumn('permissions', 'description_ar')) {
            $row += [
                'label_ar' => 'تفعيل حساب السفير',
                'description_ar' => 'تفعيل حساب السفير المقبول من تفاصيل السفير: إسناد الدور «سفير» للحساب المرتبط (بتأكيد صريح إن كان الحساب يحمل دورًا آخر لأن النظام يخزّن دورًا واحدًا فقط)، وتفعيل الملف، وإرسال رسالة التفعيل مرة واحدة. يُسجَّل في سجل التدقيق من نفّذ ومتى والدور قبل التغيير وبعده. تغيّر هذه الصلاحية دور الحساب فامنحها عن قصد.',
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

    /** Only when the delegation tree exists already (an empty table is filled completely by PermissionNodeSeeder on first use). */
    private function addDelegationNode($now): void
    {
        if (! Schema::hasTable('permission_nodes') || ! DB::table('permission_nodes')->exists()
            || DB::table('permission_nodes')->where('key', self::NAME)->exists()) {
            return;
        }

        $section = DB::table('permission_nodes')->where('key', 'section.hr')->first();
        if (! $section) {
            return; // no HR section in this tree: PermissionNodeSeeder places the node when it next runs
        }

        DB::table('permission_nodes')->insert([
            'parent_id' => $section->id, 'node_type' => 'action', 'key' => self::NAME, 'slug' => 'ambassadors-activate-account',
            'label_ar' => 'تفعيل حساب السفير', 'label_en' => 'Activate ambassador account',
            'description_ar' => 'تفعيل حساب السفير وتغيير دور الحساب إلى «سفير» وتوثيقه في سجل التدقيق.', 'permission_name' => self::NAME,
            'sort_order' => (int) DB::table('permission_nodes')->max('sort_order') + 1, 'is_active' => true, 'is_system' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }
};
