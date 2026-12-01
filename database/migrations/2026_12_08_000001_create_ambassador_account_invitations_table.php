<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «إنشاء حساب سفير وإرسال دعوة»: one row per invitation LINK. Only the SHA-256 of the token is stored (the token itself exists only in
     * the message), and the link is single use (`used_at`) and expiring (`expires_at`). Sending a new link revokes the previous one
     * (`revoked_at`). The account the invitation created is `user_id`; it stays inactive until the invitation is completed.
     */
    public function up(): void
    {
        Schema::create('ambassador_account_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ambassador_application_id')->constrained('ambassador_applications')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expires_at');   // NOT timestamp(): on MariaDB a NOT NULL timestamp silently gets ON UPDATE CURRENT_TIMESTAMP and every update would rewrite the expiry
            $table->dateTime('used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('email_log_id')->nullable();
            $table->timestamps();

            $table->index(['ambassador_application_id', 'used_at', 'revoked_at'], 'aai_application_state_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ambassador_account_invitations');
    }
};
