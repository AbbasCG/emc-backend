<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An old slug of a program, kept so links already sent keep working (see App\Support\ProgramSlug). */
class CourseSlugAlias extends Model
{
    protected $fillable = ['course_id', 'slug'];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
