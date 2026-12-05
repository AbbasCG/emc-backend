<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The person's own IANA timezone (program times are always shown to them in it) and when they confirmed it.
     * NULL = never chosen: the screens and the mail fall back to Europe/Amsterdam and say so. dateTime, not timestamp (MariaDB trap).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'timezone')) {
                $table->string('timezone', 64)->nullable();
            }
            if (! Schema::hasColumn('users', 'timezone_confirmed_at')) {
                $table->dateTime('timezone_confirmed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['timezone_confirmed_at', 'timezone'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
