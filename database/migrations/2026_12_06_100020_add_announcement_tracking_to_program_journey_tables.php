<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What registrants and the instructor were LAST TOLD about a program's schedule, kept apart from «is it confirmed now»
     * (`confirmed_at`), so that unpublishing / a pending finance review / a removed instructor never wipes it and a later
     * re-confirmation is diffed against what people actually read.
     *
     *   announced_version  monotonically increasing; part of every confirm / update dedupe key, so A -> B -> A -> B all send
     *   announced_hash / announced_snapshot / announced_instructor_user_id  the schedule + instructor of that last announcement
     *   pending_cause      why the next announcement is due (it picks the wording of the confirmation mail)
     *
     * `program_notifications.attempts` counts delivery attempts of a ledger row (the reconcile command retries `pending` / `failed`
     * rows that never reached the mail queue, up to a limit).
     */
    public function up(): void
    {
        Schema::table('program_schedule_states', function (Blueprint $table) {
            if (! Schema::hasColumn('program_schedule_states', 'announced_version')) {
                $table->unsignedInteger('announced_version')->default(0)->after('last_cause');
            }
            if (! Schema::hasColumn('program_schedule_states', 'announced_hash')) {
                $table->string('announced_hash', 64)->nullable()->after('announced_version');
            }
            if (! Schema::hasColumn('program_schedule_states', 'announced_snapshot')) {
                $table->json('announced_snapshot')->nullable()->after('announced_hash');
            }
            if (! Schema::hasColumn('program_schedule_states', 'announced_instructor_user_id')) {
                $table->unsignedBigInteger('announced_instructor_user_id')->nullable()->after('announced_snapshot');
            }
            if (! Schema::hasColumn('program_schedule_states', 'announced_at')) {
                $table->dateTime('announced_at')->nullable()->after('announced_instructor_user_id');
            }
            if (! Schema::hasColumn('program_schedule_states', 'pending_cause')) {
                $table->string('pending_cause', 32)->nullable()->after('announced_at');
            }
        });

        Schema::table('program_notifications', function (Blueprint $table) {
            if (! Schema::hasColumn('program_notifications', 'attempts')) {
                $table->unsignedSmallInteger('attempts')->default(0)->after('status');
            }
        });

        // the reconcile command scans «stale pending / failed rows»
        if (! $this->hasIndex('program_notifications', 'program_notif_status_updated_index')) {
            Schema::table('program_notifications', function (Blueprint $table) {
                $table->index(['status', 'updated_at'], 'program_notif_status_updated_index');
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('program_notifications', 'program_notif_status_updated_index')) {
            Schema::table('program_notifications', function (Blueprint $table) {
                $table->dropIndex('program_notif_status_updated_index');
            });
        }
        Schema::table('program_notifications', function (Blueprint $table) {
            if (Schema::hasColumn('program_notifications', 'attempts')) {
                $table->dropColumn('attempts');
            }
        });
        Schema::table('program_schedule_states', function (Blueprint $table) {
            foreach (['pending_cause', 'announced_at', 'announced_instructor_user_id', 'announced_snapshot', 'announced_hash', 'announced_version'] as $column) {
                if (Schema::hasColumn('program_schedule_states', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function hasIndex(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }
};
