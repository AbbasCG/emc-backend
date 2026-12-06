<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A versioned question set per kind (workshop | course). Changing the questions means a NEW version, never an edit in place. */
class ProgramEvaluationTemplate extends Model
{
    protected $table = 'program_evaluation_templates';

    protected $fillable = ['version', 'kind', 'questions', 'source', 'is_active'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'questions' => 'array', 'is_active' => 'boolean'];
    }

    /** The newest active template of a kind. */
    public static function current(string $kind): ?self
    {
        return static::query()->where('kind', $kind)->where('is_active', true)->orderByDesc('version')->first();
    }
}
