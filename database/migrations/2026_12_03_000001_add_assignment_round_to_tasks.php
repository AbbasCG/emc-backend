<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who handed a task to its current assignee, and when that ASSIGNMENT ROUND began.
 *
 *   assigned_by_id  the signed-in person whose request set the assignee (create with an assignee, edit, reassign, meeting action item).
 *                   NULL when nobody is signed in (a console command, a seeder) or when the task was assigned before this column existed.
 *   assigned_at     the moment (microseconds) the current round began: a new assignee, or the same person asked to accept again.
 *
 * Why: "the assignee accepted / declined" must reach the person who assigned the task IN THE CURRENT ROUND. Nothing recorded that for tasks
 * (tickets have their activity log). A task already assigned today keeps NULL in both columns: its assigner cannot be established from
 * reliable data, so a later accept / decline of THAT round notifies nobody (the next round, after any reassignment, is recorded).
 *
 * Nothing is backfilled and nothing else changes. down() drops the two columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tasks')) {
            return;
        }

        Schema::table('tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('tasks', 'assigned_by_id')) {
                $table->foreignId('assigned_by_id')->nullable()->after('assigned_to')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('tasks', 'assigned_at')) {
                $table->timestamp('assigned_at', 6)->nullable()->after('assigned_by_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('tasks')) {
            return;
        }

        Schema::table('tasks', function (Blueprint $table) {
            if (Schema::hasColumn('tasks', 'assigned_by_id')) {
                $table->dropConstrainedForeignId('assigned_by_id');
            }
            if (Schema::hasColumn('tasks', 'assigned_at')) {
                $table->dropColumn('assigned_at');
            }
        });
    }
};
