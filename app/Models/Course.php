<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Department;
use App\Models\Instructor;
use App\Models\CourseFeature;
use App\Models\User;

class Course extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    use \App\Models\Concerns\GuardsInstructorAssignment;

    /**
     * Adds `seats_taken_count`: the registrations that hold a seat (see EnrollmentAvailability::seatStatuses). Every public seat
     * indicator reads it, one query, the same definition enforcement uses.
     */
    public function scopeWithSeatsTaken($query)
    {
        return $query->withCount(['registrations as seats_taken_count' => fn ($r) => $r->whereIn('status', \App\Services\EnrollmentAvailability::seatStatuses())]);
    }

    /** Seats held, from `withSeatsTaken()` when it was loaded, otherwise counted now with the same definition. */
    public function seatsTaken(): int
    {
        return (int) ($this->seats_taken_count ?? app(\App\Services\EnrollmentAvailability::class)->seatsTaken($this));
    }

    public function seatsRemaining(): ?int
    {
        return $this->capacity !== null && (int) $this->capacity > 0 ? max(0, (int) $this->capacity - $this->seatsTaken()) : null;
    }

    /** Course columns whose change can confirm, change or cancel a program's schedule (see booted()). */
    public const SCHEDULE_FIELDS = ['start_date', 'end_date', 'start_time', 'end_time', 'program_type', 'session_format'];

    public const JOURNEY_FIELDS = ['status', 'instructor_id', 'finance_approval_status', 'start_date', 'end_date', 'start_time', 'end_time', 'program_type', 'session_format'];

    /**
     * The cause the program journey is told after a save (it picks the wording of the mail). Meant for the save that just ran: read from
     * the changes of THAT save. A publish wins over a finance approval, then an instructor assignment, then a schedule change.
     */
    public function journeyCause(bool $created = false): string
    {
        $changed = fn (string $field): bool => $created ? filled($this->{$field}) : $this->wasChanged($field);

        if ($changed('status') && \App\Support\ProgramPublication::isPublished($this->status)) {
            return \App\Services\ProgramLifecycle::CAUSE_PUBLISH;
        }
        if ($changed('finance_approval_status') && $this->finance_approval_status === 'approved') {
            return \App\Services\ProgramLifecycle::CAUSE_FINANCE_APPROVAL;
        }
        if ($changed('instructor_id') && $this->instructor_id) {
            return \App\Services\ProgramLifecycle::CAUSE_INSTRUCTOR;
        }

        return \App\Services\ProgramLifecycle::CAUSE_SCHEDULE_CHANGED;
    }

    protected static function booted(): void
    {
        // A program link must never die: when the slug changes (any write path), the old one is kept as an alias of this course, and
        // renaming back to one of its own aliases removes that alias (the slug lives in one place only).
        static::updated(function (Course $course) {
            if (! $course->wasChanged('slug') || ! \App\Support\ProgramSlug::aliasesReady()) {
                return;
            }
            $old = trim((string) $course->getOriginal('slug'));
            $new = (string) $course->slug;
            if ($old !== '' && $old !== $new) {
                $kept = CourseSlugAlias::query()->insertOrIgnore([
                    'course_id' => $course->id, 'slug' => $old, 'created_at' => now(), 'updated_at' => now(),
                ]);
                // ignored because ANOTHER program already owns that slug as an alias: links sent with it reach that program, not this one
                $owner = $kept === 0 ? CourseSlugAlias::query()->where('slug', $old)->value('course_id') : null;
                if ($owner !== null && (int) $owner !== (int) $course->id) {
                    \Illuminate\Support\Facades\Log::warning('course.slug_alias_not_kept', [
                        'course_id' => $course->id, 'slug' => $old, 'owned_by_course_id' => (int) $owner,
                    ]);
                }
            }
            if ($new !== '') {
                CourseSlugAlias::query()->where('course_id', $course->id)->where('slug', $new)->delete();
            }
        });

        // «دعوة مدرب جديد»: an open invitation of this course must never be able to change its assignment later. Choosing an instructor
        // (through ANY path: the course form, assign-instructor, a learning path...) or deleting the course closes it, so the emailed link
        // becomes «cancelled». The service never throws into this write.
        static::saved(function (Course $course) {
            if ($course->wasChanged('instructor_id') && $course->instructor_id) {
                app(\App\Services\InstructorInvitationService::class)->closeOpenForCourse((int) $course->id, 'instructor_changed');
            }
            // the invitation is for a DRAFT: published or archived while a link is out, the link must die with it
            if ($course->wasChanged('status') && $course->status !== 'draft') {
                app(\App\Services\InstructorInvitationService::class)->closeOpenForCourse((int) $course->id, 'not_draft');
            }

            // The program journey: keep the schedule truth (program_occurrences) in step, then tell the lifecycle. Only the fields that
            // can change who is told what are watched, so an unrelated save (a title, a description, a cover) does nothing here.
            if ($course->wasChanged(self::JOURNEY_FIELDS)) {
                $occurrences = app(\App\Services\ProgramOccurrenceService::class);
                if ($course->wasChanged(self::SCHEDULE_FIELDS)) {
                    $occurrences->guard(fn () => $occurrences->syncFromCourse($course, scheduleEdited: true));
                }
                \App\Services\ProgramLifecycle::dispatchCourseChanged($course, $course->journeyCause());
            }
        });
        // Eloquent reports no «changes» for an INSERT (and `wasRecentlyCreated` stays true on the instance for its whole life), so a new
        // program has its own hook: its schedule is synced, and it reaches the lifecycle only when it is created already published
        // (a draft can confirm nothing).
        static::created(function (Course $course) {
            $occurrences = app(\App\Services\ProgramOccurrenceService::class);
            $occurrences->guard(fn () => $occurrences->syncFromCourse($course));
            if (\App\Support\ProgramPublication::isPublished($course->status)) {
                \App\Services\ProgramLifecycle::dispatchCourseChanged($course, $course->journeyCause(created: true));
            }
        });
        static::deleted(function (Course $course) {
            app(\App\Services\InstructorInvitationService::class)->closeOpenForCourse((int) $course->id, 'course_deleted');
            $occurrences = app(\App\Services\ProgramOccurrenceService::class);
            $occurrences->guard(fn () => $occurrences->cancelForCourse($course));
            // the confirmed state of a deleted program is cleared (silently: nobody is mailed about a deletion here)
            \App\Services\ProgramLifecycle::dispatchCourseChanged($course, \App\Services\ProgramLifecycle::CAUSE_SCHEDULE_CHANGED);
        });
    }

    protected function instructorConflictScope(): array
    {
        // A new course has no learners yet.
        return ['courses' => $this->exists ? [(int) $this->id] : [], 'path' => null];
    }

    protected $fillable = [
        'track_id',
        'instructor_id',
        'department_id',
        'created_by',
        'updated_by',
        'assigned_by',
        'title',
        'slug',
        'catalog_code',
        'description',
        'short_description',
        'type',
        'price',
        'is_free',
        'program_type',
        'session_format',
        'location',
        'location_type',
        'meeting_link',
        'is_online',
        'start_date',
        'start_time',
        'end_date',
        'end_time',
        'capacity',
        'registration_open',
        'registration_status',
        'requires_registration_code',
        'registration_code',
        'status',
        'notes',
        'duration',
        'training_hours',
        'target_audience',
        'language',
        'level',
        'study_days',
        'study_time',
        'certificate',
        'certificate_available',
        'certificate_type',
        'learning_outcomes',
        'requirements',
        'curriculum_topics',
        'keywords',
        'course_image',
        'course_thumbnail',
        'requires_placement_test',
        'placement_test_type',
        'whatsapp_community_url',
        'is_paid',
        'currency',
        'stripe_product_id',
        'stripe_price_id',
        'finance_approval_status',
        'submitted_for_finance_at',
        'is_institute',
        'pricing_options',
    ];

    protected $casts = [
        'start_date'            => 'date:Y-m-d',
        'end_date'              => 'date:Y-m-d',
        'learning_outcomes'     => 'array',
        'requirements'          => 'array',
        'curriculum_topics'     => 'array',
        'keywords'              => 'array',
        'is_online'             => 'boolean',
        'is_free'               => 'boolean',
        'is_paid'               => 'boolean',
        'price'                 => 'decimal:2',
        'registration_open'     => 'boolean',
        'certificate_available'  => 'boolean',
        'requires_placement_test'=> 'boolean',
        'requires_registration_code' => 'boolean',
        'submitted_for_finance_at'   => 'datetime',
        'finance_approval_status'    => 'string',
        'is_institute'               => 'boolean',
        'pricing_options'            => 'array',
    ];

    public function instructor()
    {
        return $this->belongsTo(Instructor::class);
    }

    public function track()
    {
        return $this->belongsTo(Track::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function financeApproval()
    {
        return $this->morphOne(ProgramFinanceApproval::class, 'approvable');
    }

    public function isPaid(): bool
    {
        return $this->is_paid
            || $this->type === 'paid'
            || (float) $this->price > 0;
    }

    public function isFree(): bool
    {
        return ! $this->isPaid();
    }

    public function requiresFinanceApproval(): bool
    {
        return $this->isPaid();
    }

    public function assignedBy()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** Old slugs of this program, kept so links already sent keep working. */
    public function slugAliases(): HasMany
    {
        return $this->hasMany(CourseSlugAlias::class);
    }

    public function features()
    {
        return $this->hasMany(CourseFeature::class)->orderBy('sort_order');
    }

    public function workshops(): HasMany
    {
        return $this->hasMany(Workshop::class)->orderBy('sort_order');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(LmsSession::class, 'course_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class, 'course_id');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(CourseMaterial::class, 'course_id')->orderBy('sort_order');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * Registrations that genuinely count as enrolled — canonical eligibility
     * per Registration::scopeActiveEnrollment() (paid-course rows still on
     * pending_payment, or any cancelled/no_show row, are excluded). Use this
     * — not the raw registrations() count — anywhere a "تسجيلات" style
     * enrollment count must reflect real completed registrations.
     */
    public function activeRegistrations(): HasMany
    {
        return $this->registrations()->activeEnrollment();
    }

    public function modules(): HasMany
    {
        return $this->hasMany(CourseModule::class)->orderBy('sort_order');
    }

    public function courseSessions(): HasMany
    {
        return $this->hasMany(CourseSession::class)->orderBy('sort_order');
    }

    public function courseAssignments(): HasMany
    {
        return $this->hasMany(CourseAssignment::class)->orderBy('sort_order');
    }

    public function quizzes(): HasMany
    {
        return $this->hasMany(Quiz::class);
    }

    public function placementTestAttempts(): HasMany
    {
        return $this->hasMany(PlacementTestAttempt::class);
    }

    public function oralAssessmentSlots(): HasMany
    {
        return $this->hasMany(OralAssessmentSlot::class);
    }

    public function oralAssessmentBookings(): HasMany
    {
        return $this->hasMany(OralAssessmentBooking::class);
    }

    public function learningPaths(): BelongsToMany
    {
        return $this->belongsToMany(LearningPath::class, 'learning_path_items')
            ->withPivot('sort_order')
            ->orderBy('learning_path_items.sort_order');
    }

    public function learningPathItems(): HasMany
    {
        return $this->hasMany(LearningPathItem::class);
    }

    /** Returns the first active/published learning path this course belongs to, or null. */
    public function activeLearningPath(): ?LearningPath
    {
        return $this->learningPaths()
            ->whereIn('learning_paths.status', ['published', 'active'])
            ->first();
    }

    public function requiresPlacement(): bool
    {
        return (bool) $this->requires_placement_test;
    }

    /**
     * Scope: exclude courses owned by an active/published learning path.
     * Such courses are only reachable through their learning path's detail page,
     * never as standalone catalog items.
     */
    public function scopePubliclyVisible($query)
    {
        return $query->whereDoesntHave('learningPaths', function ($q) {
            $q->whereIn('learning_paths.status', ['published', 'active']);
        });
    }

    /**
     * Listed on the public /workshops page (and NOT on /courses): a one-session program (the same rule as CourseDisplay::isOneSession,
     * which is how the program form saves a workshop: program_type 'one_session' + session_format 'workshop_single_session') or a
     * legacy row with program_type 'workshop'. Every column is COALESCEd so the negation (scopeNotListedAsWorkshop) keeps NULL rows.
     */
    public function scopeListedAsWorkshop($query)
    {
        return $query->where(fn ($q) => self::workshopListingCondition($q));
    }

    /** Everything scopeListedAsWorkshop leaves out: what the public /courses catalog lists. */
    public function scopeNotListedAsWorkshop($query)
    {
        return $query->whereNot(fn ($q) => self::workshopListingCondition($q));
    }

    private static function workshopListingCondition($q): void
    {
        $q->whereRaw("LOWER(TRIM(COALESCE(courses.program_type, ''))) IN ('workshop', 'one_session', 'workshop_one_session')")
            ->orWhereRaw("LOWER(TRIM(COALESCE(courses.session_format, ''))) IN ('workshop_single_session', 'workshop_one_session')")
            ->orWhereRaw("LOWER(COALESCE(courses.session_format, '')) LIKE '%one_session%'")
            ->orWhereRaw("COALESCE(courses.session_format, '') LIKE ?", ['%لقاء واحد%']);
    }

    /** Defense in depth: paid catalog entries are public only after finance approval. */
    public function scopeFinanceApprovedForPublic($query)
    {
        return $query->where(function ($outer) {
            $outer->where('finance_approval_status', 'approved')
                ->orWhere(function ($free) {
                    $free->where(fn ($q) => $q->whereNull('type')->orWhere('type', '!=', 'paid'))
                        ->where(fn ($q) => $q->whereNull('is_paid')->orWhere('is_paid', false))
                        ->where(fn ($q) => $q->whereNull('price')->orWhere('price', '<=', 0));
                });
        });
    }

    public function classGroups(): HasMany
    {
        return $this->hasMany(ClassGroup::class);
    }
}
