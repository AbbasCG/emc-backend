<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per DISTINCT document content (sha256), not per attachment row: a preview is a pure function of the bytes, so
     * a replaced attachment (new bytes, new sha256) can never be shown the old PDF, and the same bytes are converted once.
     * Who may SEE a preview is decided per request from the attachment it was asked through, never from this table.
     */
    public function up(): void
    {
        Schema::create('submission_document_previews', function (Blueprint $table) {
            $table->id();
            $table->char('sha256', 64)->unique();
            $table->string('status', 16)->default('pending')->index(); // pending | processing | ready | failed
            $table->string('failure_code', 40)->nullable();
            $table->string('pdf_path', 255)->nullable();
            $table->unsignedBigInteger('pdf_size')->nullable();
            $table->unsignedBigInteger('source_size')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('last_served_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_document_previews');
    }
};
