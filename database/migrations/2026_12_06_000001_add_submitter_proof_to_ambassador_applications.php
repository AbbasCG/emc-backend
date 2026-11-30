<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `submitter_proof`: HOW `created_by` was established. It is `first_party_session` only when the application (or its draft) was written
 * from a real first-party sign-in (a session or a first-party token), never from impersonation, a scoped credential, or a form field.
 *
 * Why a marker and not just `created_by`: before this column the public form recorded `$request->user()` for ANY authenticated request
 * (an impersonation token included) and kept a draft's `created_by` when somebody else finalized it, so for an application that already
 * exists nobody can prove where its `created_by` came from. Every existing row therefore starts as NULL = «not proven» and is excluded
 * from automatic linking and activation; an authorised admin links and activates it by hand after verifying ownership. Nothing else
 * about the existing rows is changed. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ambassador_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('ambassador_applications', 'submitter_proof')) {
                $table->string('submitter_proof', 24)->nullable()->after('created_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ambassador_applications', function (Blueprint $table) {
            if (Schema::hasColumn('ambassador_applications', 'submitter_proof')) {
                $table->dropColumn('submitter_proof');
            }
        });
    }
};
