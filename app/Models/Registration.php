<?php

namespace App\Models;

use App\Enums\RegistrationStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Registration extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'course_id',
        'user_id',
        'track_id',
        'workshop_id',
        'learning_path_id',
        'full_name',
        'phone',
        'email',
        'city',
        'country',
        'country_code',
        'phone_country_code',
        'gender',
        'notes',
        'status',
        'levels_purchased',
    ];

    protected static function booted(): void
    {
        // Round 7: `acquisition_source` (not fillable; see App\Support\RegistrationSource) is written once and never overwritten: a
        // pending registration that becomes active keeps where it came from, and a later write of another value is dropped.
        static::updating(function (Registration $registration) {
            if ($registration->isDirty('acquisition_source') && $registration->getOriginal('acquisition_source') !== null) {
                $registration->acquisition_source = $registration->getOriginal('acquisition_source');
            }
        });
        // The program journey: a participant whose registration BECOMES active (registered, or payment confirmed: a card webhook, a manual
        // payment, an admin action...) gets their confirmation, once. Only a change of status counts (or a row created already active),
        // so editing a name or a note on an active registration does nothing here.
        static::saved(function (Registration $registration) {
            if ($registration->wasChanged('status') && self::isJourneyActive($registration)) {
                \App\Services\ProgramLifecycle::dispatchRegistrationActivated($registration);
            }
        });
        // Eloquent reports no «changes» for an INSERT: a row created already active has its own hook.
        static::created(function (Registration $registration) {
            if (self::isJourneyActive($registration)) {
                \App\Services\ProgramLifecycle::dispatchRegistrationActivated($registration);
            }
        });
    }

    private static function isJourneyActive(Registration $registration): bool
    {
        $status = $registration->status instanceof \BackedEnum ? $registration->status->value : (string) $registration->status;

        return in_array($status, self::JOURNEY_ACTIVE_STATUSES, true);
    }

    /** Statuses a registration enters when the participant is really in: the one that sends the participant's confirmation. */
    public const JOURNEY_ACTIVE_STATUSES = ['registered', 'payment_confirmed', 'Registered', 'Payment Confirmed'];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function track()
    {
        return $this->belongsTo(Track::class);
    }

    public function workshop()
    {
        return $this->belongsTo(Workshop::class);
    }

    public function learningPath()
    {
        return $this->belongsTo(LearningPath::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    /** Match registrations owned by the authenticated student (user_id or email). */
    public function scopeForStudent(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $q) use ($user) {
            $q->where('user_id', $user->id)
                ->orWhere('email', $user->email);
        });
    }

    /**
     * Round 7: the registrations of this account as the dashboard reads them: by account, and by e-mail only once the account's e-mail
     * is verified (the rule of ProgramAccess::effectiveUserIds), so an unverified account cannot claim a guest registration of an
     * address it does not own.
     */
    public function scopeForStudentVerified(Builder $query, User $user): Builder
    {
        if ($user->email_verified_at === null) {
            return $query->where('user_id', $user->id);
        }

        return $this->scopeForStudent($query, $user);
    }

    /**
     * The guest registrations (no account) of this account's address that RegistrationController::store counts as «already registered»
     * (not cancelled, LOWER(TRIM(email)) equal). An account whose e-mail is not verified cannot claim them (scopeForStudentVerified),
     * yet cannot register again either: the program journey tells it to verify its e-mail to link the earlier registration.
     */
    public function scopeUnclaimedGuestOf(Builder $query, User $user): Builder
    {
        $email = mb_strtolower(trim((string) $user->email));

        return $query->whereNull('user_id')
            ->where('status', '!=', RegistrationStatus::CANCELLED->value)
            ->when($email === '', fn (Builder $q) => $q->whereRaw('1 = 0'), fn (Builder $q) => $q->whereRaw('LOWER(TRIM(email)) = ?', [$email]));
    }

    /** Statuses that grant LMS access — must stay aligned with StudentRegistrationsController::courses. */
    public function scopeActiveEnrollment(Builder $query): Builder
    {
        return $query->whereIn('status', RegistrationStatus::activeEnrollment());
    }
}
