<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «ملف السفير»: the ambassador RECORD is the approved ambassador application (there is no second table), so it gets what a profile needs.
 *
 *   user_id            the account the ambassador signs in with (nullable, unique: one account ↔ one ambassador record; set by the
 *                      server on approval when a VERIFIED account has the same email, or by `php artisan ambassadors:link-accounts`)
 *   ambassador_number  the ambassador's number, issued once by the server and never changed afterwards (unique). It is the reference
 *                      number the applicant already received on applying (AMB-YYYY-NNNNNN, until now computed and not stored), so
 *                      existing numbers are kept exactly as people know them.
 *   ambassador_status  active | paused | former (NULL = not an ambassador, i.e. never approved). Separate from `status` (the
 *                      application's own workflow) and from users.is_active (the account), so an ambassador keeps their sign-in and roles.
 *
 * Existing data: every already-APPROVED application becomes an ambassador (status active, number = its existing reference). Rows that
 * were never approved stay NULL. Idempotent; nothing else is rewritten. Accounts are NOT linked here (see ambassadors:link-accounts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ambassador_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('ambassador_applications', 'user_id')) {
                $table->foreignId('user_id')->nullable()->after('uuid')->constrained('users')->nullOnDelete();
                $table->unique('user_id', 'amb_apps_user_id_unique');
            }
            if (! Schema::hasColumn('ambassador_applications', 'ambassador_number')) {
                $table->string('ambassador_number', 32)->nullable()->after('status');
                $table->unique('ambassador_number', 'amb_apps_number_unique');
            }
            if (! Schema::hasColumn('ambassador_applications', 'ambassador_status')) {
                $table->string('ambassador_status', 20)->nullable()->after('ambassador_number');
                $table->index('ambassador_status', 'amb_apps_ambassador_status_index');
            }
        });

        DB::table('ambassador_applications')
            ->where('status', 'approved')
            ->where(function ($q) {
                $q->whereNull('ambassador_status')->orWhereNull('ambassador_number');
            })
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $year = $row->created_at ? substr((string) $row->created_at, 0, 4) : date('Y');

                    DB::table('ambassador_applications')->where('id', $row->id)->update([
                        'ambassador_number' => $row->ambassador_number ?: 'AMB-'.$year.'-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT),
                        'ambassador_status' => $row->ambassador_status ?: 'active',
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('ambassador_applications', function (Blueprint $table) {
            // Order matters on MariaDB: the unique index doubles as the foreign key's index, so drop the key first.
            if (Schema::hasColumn('ambassador_applications', 'user_id')) {
                $table->dropForeign(['user_id']);
                $table->dropUnique('amb_apps_user_id_unique');
                $table->dropColumn('user_id');
            }
            if (Schema::hasColumn('ambassador_applications', 'ambassador_status')) {
                $table->dropIndex('amb_apps_ambassador_status_index');
                $table->dropColumn('ambassador_status');
            }
            if (Schema::hasColumn('ambassador_applications', 'ambassador_number')) {
                $table->dropUnique('amb_apps_number_unique');
                $table->dropColumn('ambassador_number');
            }
        });
    }
};
