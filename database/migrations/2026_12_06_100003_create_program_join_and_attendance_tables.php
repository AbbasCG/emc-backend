<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Joining and attendance are DIFFERENT facts and live in different tables:
     *
     * - `program_join_attempts`: the participant pressed «انضمام» inside the open window (ONE row per participant per meeting, the
     *   counter grows with every further click). It never changes attendance.
     * - `program_attendances`: the confirmed attendance of one participant at one meeting (present | absent | late | excused), written
     *   by staff (`source` sheet | direct).
     * - `program_attendance_sheets`: the sheet of one meeting (draft | approved); once approved only managers may edit it.
     *
     * dateTime, not timestamp, for every custom date (MariaDB ON UPDATE CURRENT_TIMESTAMP trap).
     */
    public function up(): void
    {
        Schema::create('program_join_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('occurrence_id')->constrained('program_occurrences')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('first_attempt_at');
            $table->dateTime('last_attempt_at');
            $table->unsignedInteger('attempts_count')->default(1);
            $table->timestamps();

            $table->unique(['occurrence_id', 'user_id'], 'program_join_occ_user_unique');
        });

        Schema::create('program_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('occurrence_id')->constrained('program_occurrences')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16);                      // present | absent | late | excused
            $table->string('source', 16)->default('sheet');    // sheet | direct
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('confirmed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['occurrence_id', 'user_id'], 'program_att_occ_user_unique');
            $table->index(['user_id', 'status'], 'program_att_user_status_index');
        });

        Schema::create('program_attendance_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('occurrence_id')->unique()->constrained('program_occurrences')->cascadeOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->string('status', 16)->default('draft');    // draft | approved
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_attendance_sheets');
        Schema::dropIfExists('program_attendances');
        Schema::dropIfExists('program_join_attempts');
    }
};
