<?php

use Database\Seeders\RoleSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the canonical `ambassador` role (سفير) to `roles` so it can be assigned from «الأدوار والصلاحيات» / the user editor, which
 * validate against that table. INSERT-ONLY (an existing row is left exactly as it is) and it grants NOTHING: the role holds no
 * permission key, the ambassador's own area reads only the record linked to the caller's account.
 *
 * Narrow on purpose (one role): the broader `ensure_canonical_system_roles_exist` migration has already run everywhere and will not
 * run again. Skipped under the PHPUnit run (the suite builds its own `roles` rows); the logic is exercised through ensureRole().
 *
 * down() is a no-op: the row may already be referenced by users.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $this->ensureRole();
    }

    public function ensureRole(): bool
    {
        if (! Schema::hasTable('roles') || DB::table('roles')->where('name', 'ambassador')->exists()) {
            return false;
        }

        $role = collect(RoleSeeder::ROLES)->firstWhere('name', 'ambassador');
        $now = now();

        DB::table('roles')->insert($role + ['created_at' => $now, 'updated_at' => $now]);

        return true;
    }

    public function down(): void
    {
        // intentionally empty
    }
};
