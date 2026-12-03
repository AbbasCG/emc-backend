<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «دعوة مدرب جديد»: one row per INVITATION (not per link) from a draft course to an email that has no account yet.
     *
     * Only the SHA-256 of the current token is stored (the token exists only in the message); sending a new link REPLACES the hash, so
     * the previous link is dead. The link is single use (`state` = completed) and expiring (`expires_at`; a pending row past it is
     * «expired» for the screens, the row itself is only closed by an explicit action).
     *
     * `state` is pending | completed | cancelled | needs_review (varchar 24). needs_review is an invitation that was NOT sent because the
     * email already belongs to an account that must be reviewed by a person (another role, disabled, deleted) or because such an account
     * appeared while the invitation was waiting; nothing about that account is touched.
     *
     * `open_course_id` / `open_email` are the DATABASE guarantee of «one open invitation per course AND per email»: they hold the
     * course id / the email while the row is open (pending or needs_review) and are NULL once it is closed, and each is UNIQUE (several
     * NULLs are allowed). Two requests racing to invite the same course or the same address cannot both insert.
     *
     * Dates are dateTime, not timestamp: on MariaDB a NOT NULL timestamp silently gets ON UPDATE CURRENT_TIMESTAMP and every update would
     * rewrite the expiry. No composite index starts with a foreign-key column (it would replace the FK's own index and break down()).
     */
    public function up(): void
    {
        Schema::create('instructor_course_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->string('email', 255);                       // stored trimmed and lower-cased
            $table->char('token_hash', 64)->unique();
            $table->string('state', 24)->default('pending');
            $table->string('review_reason', 24)->nullable();     // other_role | disabled | deleted | account_appeared
            $table->foreignId('review_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 24)->nullable();     // staff | replaced | course_deleted | instructor_changed | expired | unavailable
            $table->dateTime('expires_at');
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('last_sent_at')->nullable();
            $table->unsignedSmallInteger('send_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();   // whoever sent the CURRENT link (created or resent it): told when it is completed
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();           // the account the invitation created
            $table->foreignId('instructor_id')->nullable()->constrained('instructors')->nullOnDelete(); // its instructor profile
            $table->unsignedBigInteger('email_log_id')->nullable();
            $table->unsignedBigInteger('open_course_id')->nullable()->unique('ici_open_course_unique');
            $table->string('open_email', 255)->nullable()->unique('ici_open_email_unique');
            $table->timestamps();

            $table->index(['state', 'expires_at'], 'ici_state_expires_index');
            $table->index('email', 'ici_email_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instructor_course_invitations');
    }
};
