<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The exactly-once ledger of program mail (`program_notifications`) and the last CONFIRMED schedule of a program
     * (`program_schedule_states`).
     *
     * Ledger: the row is inserted FIRST; `dedupe_key` is UNIQUE (191 chars so it stays inside the utf8mb4 index limit), so two
     * workers racing for the same mail cannot both create it, and only the creator dispatches. `notification_log_id` links to
     * notification_logs (plain id, no FK: that table is pruned on its own schedule).
     *
     * State: one row per course. A course "has a confirmed schedule" iff the row exists with confirmed_at not null. `snapshot` is the
     * list of {occurrence_id, code, starts_at, ends_at, status} at the moment it was confirmed (the «previous» times of an update mail).
     */
    public function up(): void
    {
        Schema::create('program_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->foreignId('occurrence_id')->nullable()->constrained('program_occurrences')->nullOnDelete();
            $table->string('type', 48);
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recipient_email', 191);
            $table->string('dedupe_key', 190)->unique();
            $table->string('schedule_hash', 64)->nullable();
            $table->json('payload')->nullable();
            $table->string('status', 16)->default('pending');   // pending | queued | sent | failed | skipped
            $table->unsignedBigInteger('notification_log_id')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->index(['course_id', 'type'], 'program_notif_course_type_index');
            $table->index('recipient_email', 'program_notif_email_index');
        });

        Schema::create('program_schedule_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained('courses')->cascadeOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            $table->unsignedBigInteger('instructor_id')->nullable();        // instructors.id the schedule was confirmed with
            $table->unsignedBigInteger('instructor_user_id')->nullable();   // that instructor's users.id (what the dedupe keys use)
            $table->string('schedule_hash', 64)->nullable();
            $table->json('snapshot')->nullable();
            $table->string('last_cause', 32)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_schedule_states');
        Schema::dropIfExists('program_notifications');
    }
};
