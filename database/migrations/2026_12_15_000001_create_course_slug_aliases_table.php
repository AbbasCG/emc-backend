<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Old slugs of a program, kept when its slug changes, so every link already sent (mail, calendar, share) keeps resolving to it.
 * A slug lives in ONE place only: a course's current slug or one alias row (unique here, and App\Support\ProgramSlug checks both).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('course_slug_aliases')) {
            return;
        }

        Schema::create('course_slug_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->string('slug', 255)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_slug_aliases');
    }
};
