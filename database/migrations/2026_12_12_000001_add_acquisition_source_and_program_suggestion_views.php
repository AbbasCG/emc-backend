<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Round 7: where a registration came from, and which workshop suggestions a signed-in user saw on their own dashboard.
 *
 *   registrations.acquisition_source  dashboard_suggestion | whatsapp | share_link | other; NULL = unknown / legacy. Written once, when the
 *                                     registration is created (App\Support\RegistrationSource), never overwritten (Registration::booted).
 *   program_suggestion_views          one row per (workshop, user): first / last time the suggestion card was seen and how many times.
 *                                     Read by the admin as aggregates only (no per-user list).
 *
 * MariaDB-safe: a short varchar, nullable datetimes (no NOT NULL timestamp that MariaDB would give ON UPDATE CURRENT_TIMESTAMP).
 *
 * Every step checks first (column / index / table), so up() and down() can be re-run from a partial state.
 *
 * Foreign-key trap (MariaDB / MySQL): the implicit index of the `registrations.course_id` foreign key is silently dropped when another
 * index that starts with course_id is created, so after up() the FK lives on `registrations_course_source_index`. Dropping that index
 * would fail with 1553 «needed in a foreign key constraint». down() therefore first makes sure a plain index starting with course_id
 * exists (`registrations_course_id_index`, created only when no other one does) and leaves it in place: it is exactly the index the FK
 * had before up(), only under an explicit name.
 */
return new class extends Migration
{
    private const COURSE_SOURCE_INDEX = 'registrations_course_source_index';

    private const SOURCE_STATUS_INDEX = 'registrations_source_status_index';

    private const COURSE_ID_INDEX = 'registrations_course_id_index';

    public function up(): void
    {
        if (! Schema::hasColumn('registrations', 'acquisition_source')) {
            Schema::table('registrations', function (Blueprint $table) {
                $table->string('acquisition_source', 32)->nullable();
            });
        }

        if (! Schema::hasIndex('registrations', self::COURSE_SOURCE_INDEX)) {
            Schema::table('registrations', function (Blueprint $table) {
                $table->index(['course_id', 'acquisition_source'], self::COURSE_SOURCE_INDEX);
            });
        }

        // the suggestion-impact metrics read every dashboard_suggestion registration by status
        if (! Schema::hasIndex('registrations', self::SOURCE_STATUS_INDEX)) {
            Schema::table('registrations', function (Blueprint $table) {
                $table->index(['acquisition_source', 'status'], self::SOURCE_STATUS_INDEX);
            });
        }

        if (! Schema::hasTable('program_suggestion_views')) {
            Schema::create('program_suggestion_views', function (Blueprint $table) {
                $table->id();
                $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->dateTime('first_seen_at')->nullable();
                $table->dateTime('last_seen_at')->nullable();
                $table->unsignedInteger('times')->default(0);
                $table->timestamps();

                $table->unique(['course_id', 'user_id'], 'program_sugg_views_course_user_unique');
                $table->index('user_id', 'program_sugg_views_user_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('program_suggestion_views');

        if (Schema::hasIndex('registrations', self::SOURCE_STATUS_INDEX)) {
            Schema::table('registrations', function (Blueprint $table) {
                $table->dropIndex(self::SOURCE_STATUS_INDEX);
            });
        }

        if (Schema::hasIndex('registrations', self::COURSE_SOURCE_INDEX)) {
            // keep an index for the course_id foreign key before taking away the one it may be using (see the class comment)
            $otherCourseIndex = collect(Schema::getIndexes('registrations'))->contains(
                fn (array $index) => $index['name'] !== self::COURSE_SOURCE_INDEX && ($index['columns'][0] ?? null) === 'course_id'
            );
            if (! $otherCourseIndex) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->index('course_id', self::COURSE_ID_INDEX);
                });
            }

            Schema::table('registrations', function (Blueprint $table) {
                $table->dropIndex(self::COURSE_SOURCE_INDEX);
            });
        }

        if (Schema::hasColumn('registrations', 'acquisition_source')) {
            Schema::table('registrations', function (Blueprint $table) {
                $table->dropColumn('acquisition_source');
            });
        }
    }
};
