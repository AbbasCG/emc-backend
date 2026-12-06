<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Round 8: the server-attested «اقتراح اللوحة» source. A click on a suggestion card's action is recorded by the server
 * (POST /api/student/workshop-suggestions/{course}/engage) on the same (workshop, user) row as the views:
 *
 *   engaged_at   the last recorded click (NULL = never clicked). A registration is attributed to the dashboard suggestion only when this
 *                is within program_journey.suggestion_attribution_days (App\Support\RegistrationSource::resolve).
 *   engaged_cta  the action of that click (register_and_join | details_and_register | pay | pending).
 *   engagements  how many clicks were recorded.
 *
 * Read by the admin as aggregates only (no per-user list). Columns only: no index or foreign key is added or dropped, so the r7
 * MariaDB foreign-key / implicit-index trap does not apply. Nullable datetime (never a NOT NULL timestamp that MariaDB would give
 * ON UPDATE CURRENT_TIMESTAMP), a short varchar.
 *
 * Every step checks first, so up() and down() can be re-run from a partial state. up() refuses (throws) when the table itself is
 * missing, so this migration is never recorded as run without its columns.
 */
return new class extends Migration
{
    private const TABLE = 'program_suggestion_views';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            // never recorded as run without its columns: 2026_12_12_000001 creates the table and must run first
            throw new \RuntimeException('Table program_suggestion_views is missing: run 2026_12_12_000001_add_acquisition_source_and_program_suggestion_views first.');
        }

        if (! Schema::hasColumn(self::TABLE, 'engaged_at')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dateTime('engaged_at')->nullable();
            });
        }

        if (! Schema::hasColumn(self::TABLE, 'engaged_cta')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('engaged_cta', 24)->nullable();
            });
        }

        if (! Schema::hasColumn(self::TABLE, 'engagements')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unsignedInteger('engagements')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (['engagements', 'engaged_cta', 'engaged_at'] as $column) {
            if (Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
