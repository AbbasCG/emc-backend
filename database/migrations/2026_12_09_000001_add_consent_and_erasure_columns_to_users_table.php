<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the person agreed to when registering, and when their account was erased (anonymized).
     * dateTime on purpose: on MariaDB a NOT NULL `timestamp` silently gets ON UPDATE CURRENT_TIMESTAMP.
     * Existing accounts keep NULL here: they registered before consent was recorded.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'terms_accepted_at')) {
                $table->dateTime('terms_accepted_at')->nullable()->after('last_login_at');
            }
            if (! Schema::hasColumn('users', 'terms_version')) {
                $table->string('terms_version', 20)->nullable()->after('terms_accepted_at');
            }
            if (! Schema::hasColumn('users', 'age_confirmed_at')) {
                $table->dateTime('age_confirmed_at')->nullable()->after('terms_version');
            }
            if (! Schema::hasColumn('users', 'anonymized_at')) {
                $table->dateTime('anonymized_at')->nullable()->after('age_confirmed_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['anonymized_at', 'age_confirmed_at', 'terms_version', 'terms_accepted_at'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
