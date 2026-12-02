<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who the buyer on an order (and its invoice) was, kept with the order itself. An invoice is a record we must keep for 7 years and it must
     * still say who the customer was after that person erased their account (AccountErasureService fills this just before anonymizing).
     * Orders of accounts that were never erased keep NULL here and show the live account, exactly as before.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'buyer_snapshot')) {
                $table->json('buyer_snapshot')->nullable()->after('metadata');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'buyer_snapshot')) {
                $table->dropColumn('buyer_snapshot');
            }
        });
    }
};
