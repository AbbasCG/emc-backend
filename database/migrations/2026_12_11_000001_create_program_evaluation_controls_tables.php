<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-program control of the post-program evaluation (round 6).
 *
 * - `program_evaluation_controls`: ONE row per program (UNIQUE course_id), created lazily on the first write or the first issued
 *   invitation; NO row = the defaults. `status` scheduled | open | paused | cancelled (`expired` is derived, never stored).
 *   `validity_mode` 7d | 30d | custom | none. `first_opened_at` = the moment the program's FIRST invitation was issued (stamped once,
 *   inside the issuing transaction, never moved). `expires_at` = the effective end, recomputed by one function on every write
 *   (7d/30d: first_opened_at + N days, null until opened; custom: custom_expires_at; none: null). All datetimes are UTC.
 * - `program_evaluation_control_events`: append-only history of every change (actor null = the system, e.g. `auto_open`).
 * - `program_evaluation_invitations` gets the mail-withholding record: a mail stopped at SEND time (SendLoggedEmailJob) because the
 *   program was paused / cancelled / expired or the person no longer qualified. `mail_round` counts the mails sent for the invitation
 *   (1 = the first one); only a mail withheld because the program was PAUSED is sent again (round + 1) once it is reopened.
 *
 * MariaDB: datetimes are nullable (no NOT NULL timestamp), varchars are short.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('program_evaluation_controls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained('courses')->cascadeOnDelete();
            $table->string('status', 16)->default('scheduled');
            $table->string('validity_mode', 8)->default('30d');
            $table->dateTime('custom_expires_at')->nullable();
            $table->dateTime('first_opened_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paused_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->index(['status', 'expires_at'], 'program_eval_ctrl_status_expires_idx');
        });

        Schema::create('program_evaluation_control_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->string('action', 16);
            // EFFECTIVE states (scheduled_waiting | open | paused | expired | cancelled), so the history reads «منتهي → ملغى»
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->json('old_validity')->nullable();
            $table->json('new_validity')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at')->nullable();

            $table->index(['course_id', 'id'], 'program_eval_ctrl_events_course_idx');
        });

        Schema::table('program_evaluation_invitations', function (Blueprint $table) {
            $table->dateTime('mail_withheld_at')->nullable()->after('answered_at');
            $table->string('mail_withheld_reason', 24)->nullable()->after('mail_withheld_at');
            $table->unsignedTinyInteger('mail_round')->default(1)->after('mail_withheld_reason');

            $table->index(['mail_withheld_reason', 'course_id'], 'program_eval_inv_withheld_idx');
        });
    }

    public function down(): void
    {
        Schema::table('program_evaluation_invitations', function (Blueprint $table) {
            $table->dropIndex('program_eval_inv_withheld_idx');
            $table->dropColumn(['mail_withheld_at', 'mail_withheld_reason', 'mail_round']);
        });

        Schema::dropIfExists('program_evaluation_control_events');
        Schema::dropIfExists('program_evaluation_controls');
    }
};
