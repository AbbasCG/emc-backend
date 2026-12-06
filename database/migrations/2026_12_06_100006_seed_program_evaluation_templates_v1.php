<?php

use App\Support\ProgramEvaluationQuestions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Template version 1 for both kinds, so it exists after `migrate` on every environment (and in every test database).
     * updateOrInsert on (kind, version): running it twice, or on a database that already has the row, never duplicates or fails.
     */
    public function up(): void
    {
        foreach (ProgramEvaluationQuestions::KINDS as $kind) {
            DB::table('program_evaluation_templates')->updateOrInsert(
                ['kind' => $kind, 'version' => ProgramEvaluationQuestions::VERSION],
                [
                    'questions'  => json_encode(ProgramEvaluationQuestions::forKind($kind), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'source'     => ProgramEvaluationQuestions::SOURCE,
                    'is_active'  => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        DB::table('program_evaluation_templates')->where('version', ProgramEvaluationQuestions::VERSION)->delete();
    }
};
