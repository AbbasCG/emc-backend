<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The action permission «تغيير حالة السفير», as a row of `permissions` (so it appears in «الأدوار والصلاحيات» under the group
 * «الموارد البشرية» with its Arabic label and description, and can be granted to a role or to one person under «مركز التحكم بالوصول ←
 * المستخدمون ← صلاحيات الإجراءات»):
 *
 *   ambassadors.change_status   تغيير حالة السفير   (in Permissions::all(): super_admin / tech_admin hold it)
 *
 * THIS MIGRATION GRANTS NOTHING TO ANY ROLE OR PERSON. It is what lets PATCH /api/admin/ambassador-applications/{id}/ambassador-status
 * answer and what makes the «حالة السفير» field appear in the ambassador details; it does not touch the application's own status.
 *
 * Idempotent (safe to re-run); down() removes exactly what up() adds (grants made later through it go with the row).
 */
return new class extends Migration
{
    private const NAME = 'ambassadors.change_status';

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $row = [
            'display_name' => 'Change ambassador status',
            'group' => 'hr',
            'description' => 'Change an ambassador status (active, paused, no longer an ambassador) on the ambassador record. Separate from the application status and from the account status; every change is written to the audit log with who, when and the old and new value.',
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('permissions', 'label_ar') && Schema::hasColumn('permissions', 'description_ar')) {
            $row += [
                'label_ar' => 'تغيير حالة السفير',
                'description_ar' => 'تغيير حالة السفير على سجله (نشط، متوقف، لم يعد سفيرًا) من تفاصيل السفير في إدارة السفراء. حالة السفير منفصلة عن حالة الطلب وعن حالة الحساب العامة، ويُسجَّل كل تغيير في سجل التدقيق (من غيّر ومتى والقيمة السابقة والجديدة). لا تغيّر حالة الطلب ولا دخول الحساب. فامنحها عن قصد لمدير السفراء المسؤول.',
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
            'parent_id' => $section->id, 'node_type' => 'action', 'key' => self::NAME, 'slug' => 'ambassadors-change-status',
            'label_ar' => 'تغيير حالة السفير', 'label_en' => 'Change ambassador status',
            'description_ar' => 'تغيير حالة السفير (نشط / متوقف / لم يعد سفيرًا) وتوثيقه في سجل التدقيق.', 'permission_name' => self::NAME,
            'sort_order' => (int) DB::table('permission_nodes')->max('sort_order') + 1, 'is_active' => true, 'is_system' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }
};
