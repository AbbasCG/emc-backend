<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account activation of an ambassador («تفعيل حساب السفير»), recorded on the ambassador record itself (no second table):
 *
 *   account_activated_at / account_activated_by   when the account was switched to the ambassador role and the profile turned on, and
 *                                                 by whom (the approver at approval, or the admin who activated it)
 *   activation_role_before                        the role the account held before (the role after is always `ambassador`)
 *   acceptance_email_kind                         which acceptance message was queued: pending_link | pending_activation | activated.
 *                                                 It is what stops a second message for the same event (a double click, a replay)
 *   acceptance_email_log_id                       the notification_logs row of that message, so the admin screen can show its state
 *
 * Existing ambassadors are NOT touched: nothing is activated and no message is sent by the migration; an authorised person activates
 * them one by one from the ambassador details. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ambassador_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('ambassador_applications', 'account_activated_at')) {
                $table->timestamp('account_activated_at')->nullable()->after('ambassador_status');
            }
            if (! Schema::hasColumn('ambassador_applications', 'account_activated_by')) {
                $table->foreignId('account_activated_by')->nullable()->after('account_activated_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('ambassador_applications', 'activation_role_before')) {
                $table->string('activation_role_before', 40)->nullable()->after('account_activated_by');
            }
            if (! Schema::hasColumn('ambassador_applications', 'acceptance_email_kind')) {
                $table->string('acceptance_email_kind', 24)->nullable()->after('activation_role_before');
            }
            if (! Schema::hasColumn('ambassador_applications', 'acceptance_email_log_id')) {
                $table->unsignedBigInteger('acceptance_email_log_id')->nullable()->after('acceptance_email_kind');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ambassador_applications', function (Blueprint $table) {
            if (Schema::hasColumn('ambassador_applications', 'account_activated_by')) {
                $table->dropForeign(['account_activated_by']);
            }
            foreach (['acceptance_email_log_id', 'acceptance_email_kind', 'activation_role_before', 'account_activated_by', 'account_activated_at'] as $column) {
                if (Schema::hasColumn('ambassador_applications', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
