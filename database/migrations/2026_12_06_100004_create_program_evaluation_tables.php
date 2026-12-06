<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Post-program evaluation.
     *
     * - `program_evaluation_templates`: the versioned question set per kind (workshop | course). An edit is a NEW version.
     * - `program_evaluation_invitations`: ONE per participant per program (UNIQUE course_id + user_id). `questions_snapshot` is the frozen
     *   copy of the questions used for THIS program, so a later template version never changes what was asked. Only the SHA-256 of the
     *   emailed token is stored (`token_hash`, char 64, UNIQUE).
     * - `program_evaluation_responses`: the single answer of an invitation (UNIQUE invitation_id).
     */
    public function up(): void
    {
        Schema::create('program_evaluation_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('version');
            $table->string('kind', 16);                  // workshop | course
            $table->json('questions');
            $table->string('source', 191)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['kind', 'version'], 'program_eval_tpl_kind_version_unique');
        });

        Schema::create('program_evaluation_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('program_evaluation_templates')->nullOnDelete();
            $table->json('questions_snapshot');
            $table->char('token_hash', 64)->unique();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->timestamps();

            $table->unique(['course_id', 'user_id'], 'program_eval_inv_course_user_unique');
        });

        Schema::create('program_evaluation_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->unique()->constrained('program_evaluation_invitations')->cascadeOnDelete();
            $table->json('answers');
            $table->dateTime('submitted_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_evaluation_responses');
        Schema::dropIfExists('program_evaluation_invitations');
        Schema::dropIfExists('program_evaluation_templates');
    }
};
