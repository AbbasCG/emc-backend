<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The ONE schedule truth of the program journey (workshops and courses): one row per MEETING.
     *
     * - A one-session program (workshop) has exactly one occurrence, synced from courses.start_date + start_time / end_time
     *   (wall clock of `schedule_timezone`, Europe/Amsterdam). A course has one per curriculum session (course_sessions).
     * - `starts_at` / `ends_at` are real UTC instants (dateTime, never `timestamp`: on MariaDB a NOT NULL timestamp silently gets
     *   ON UPDATE CURRENT_TIMESTAMP and every update would rewrite the instant).
     * - `code` is the public, random, never-changing identifier used in share links (/programs/{slug}/sessions/{code}).
     * - `sequence` is a stable ordinal inside the course (max + 1 at creation, never renumbered, so a deleted meeting leaves a gap);
     *   the chronological position is what screens show.
     * - `revision` is the ICS SEQUENCE: +1 whenever the instants change (and when the meeting is cancelled or re-opened).
     * - `course_session_id` is UNIQUE (one occurrence per curriculum session). `lms_session_id` is a plain id (legacy table, no FK).
     */
    public function up(): void
    {
        Schema::create('program_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->string('code', 16)->unique();
            $table->unsignedInteger('sequence');
            $table->string('title', 255)->nullable();
            $table->foreignId('course_session_id')->nullable()->unique('program_occ_course_session_unique')->constrained('course_sessions')->nullOnDelete();
            $table->unsignedBigInteger('lms_session_id')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('schedule_timezone', 64)->default('Europe/Amsterdam');
            $table->string('status', 16)->default('scheduled');   // scheduled | cancelled
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();

            $table->unique(['course_id', 'sequence'], 'program_occ_course_sequence_unique');
            $table->index(['status', 'starts_at'], 'program_occ_status_starts_index');
            $table->index('ends_at', 'program_occ_ends_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_occurrences');
    }
};
