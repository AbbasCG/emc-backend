<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * users.email_changed_at: the last time the account's sign-in e-mail changed to a DIFFERENT address (NULL = never recorded).
 *
 * Read by App\Support\ProgramEmailCheck: the program-journey grace for accounts created before e-mail verification launched applies
 * only when the e-mail has not changed since that launch; a new address is unproven, so it must be verified like any other.
 * Written by the User model (updating hook) on every Eloquent change of the address, so no write path can forget it.
 *
 * Backfill: from the audit trail (audit_logs and audit_logs_archive), the latest row of a User whose old and new values carry two
 * different e-mails (the Auditable trait rows and the explicit profile / admin rows both do). Rows of erased accounts are scrubbed
 * there; those accounts never get the grace anyway (anonymized_at).
 *
 * A nullable datetime (never a NOT NULL timestamp that MariaDB would give ON UPDATE CURRENT_TIMESTAMP); no index or foreign key, so
 * the MariaDB implicit-index trap does not apply. Every step checks first, so up() and down() can be re-run from a partial state.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'email_changed_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dateTime('email_changed_at')->nullable();
            });
        }

        $latest = [];
        foreach (['audit_logs' => 'created_at', 'audit_logs_archive' => 'original_created_at'] as $table => $at) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $at)) {
                continue;
            }

            DB::table($table)
                ->where('entity_type', 'User')
                ->whereNotNull('entity_id')
                ->where('old_values', 'like', '%"email"%')
                ->where('new_values', 'like', '%"email"%')
                ->select(['id', 'entity_id', 'old_values', 'new_values', $at.' as at'])
                ->orderBy('id')
                ->chunk(1000, function ($rows) use (&$latest) {
                    foreach ($rows as $row) {
                        $old = json_decode((string) $row->old_values, true);
                        $new = json_decode((string) $row->new_values, true);
                        $from = is_array($old) && is_string($old['email'] ?? null) ? mb_strtolower(trim($old['email'])) : null;
                        $to   = is_array($new) && is_string($new['email'] ?? null) ? mb_strtolower(trim($new['email'])) : null;
                        if ($from === null || $to === null || $from === $to || $row->at === null) {
                            continue;
                        }
                        $id = (int) $row->entity_id;
                        if (! isset($latest[$id]) || (string) $row->at > $latest[$id]) {
                            $latest[$id] = (string) $row->at;
                        }
                    }
                });
        }

        foreach ($latest as $userId => $at) {
            DB::table('users')->where('id', $userId)
                ->where(fn ($q) => $q->whereNull('email_changed_at')->orWhere('email_changed_at', '<', $at))
                ->update(['email_changed_at' => $at]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'email_changed_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('email_changed_at');
            });
        }
    }
};
