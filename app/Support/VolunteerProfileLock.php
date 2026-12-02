<?php

namespace App\Support;

use App\Models\TeamProfile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * EMC-TCK-2026-081: a volunteer's own profile data (name, e-mail, phone, city, country) is kept by the organisation and is not
 * editable by the volunteer. The profile page greys the fields out, but a screen is not a control: the same lock has to hold on
 * every endpoint that writes those columns (PUT/PATCH /profile and PUT /mobile/profile), otherwise one request from the browser
 * console or the mobile app changes the data anyway.
 *
 * The profile picture is deliberately NOT locked (POST /profile/avatar does not call this). A request that does not touch the
 * locked fields is unaffected.
 *
 * Scope (decided by the owner): see appliesTo(). It covers accounts whose users.role is 'volunteer' AND volunteers converted to a
 * department member: an ACTIVE team profile that marks the person as a volunteer, on an account whose role is one conversion
 * produces (LOCKABLE_ROLES). An instructor, admin, partner or any other role that conversion left untouched is never locked by that
 * row. Nothing else counts (not department names, not volunteer_profiles rows, which hour credits create for anyone).
 *
 * What lifts the lock today: deactivating the team profile (team_profiles.is_active = false) or unlinking the user from it
 * (POST /admin/team-profiles/{id}/unlink-user). There is no API to edit a team profile's member_type or source yet, so changing them
 * is not an HR path until such an editor exists.
 */
final class VolunteerProfileLock
{
    /** The profile fields a volunteer may not change themselves (`instructor_bio` is included: a volunteer has no instructor profile). */
    public const LOCKED_FIELDS = ['name', 'email', 'phone', 'city', 'country', 'instructor_bio'];

    /**
     * The roles an account can have after (or while being) converted: VolunteerConversionService promotes a learner (`student` /
     * `volunteer`) to `department_member` and leaves every other role (instructor, admin, partner, ...) as it was. This list
     * mirrors that on purpose (the lock must not depend on the service's private constants); a test pins it against the service.
     */
    public const LOCKABLE_ROLES = ['department_member', 'student', 'volunteer'];

    /**
     * The team_profiles.source values written when a volunteer becomes a member: VolunteerConversionService ('volunteer_request')
     * and VolunteerApprovalService ('volunteer_hr_profile').
     */
    public const VOLUNTEER_SOURCES = ['volunteer_request', 'volunteer_hr_profile'];

    /**
     * THE rule, in one place: role 'volunteer' (no query), OR (the role is in LOCKABLE_ROLES AND the account has an ACTIVE team
     * profile with member_type 'volunteer' OR a volunteer source). One indexed exists-query at most; none for any other role.
     * Also what the profile page reads as `profile_locked`.
     *
     * The `source` leg exists because an already-existing team row is kept as it is when a volunteer is converted: its member_type
     * can stay NULL or 'staff'. (AdminMemberController shows a NULL member_type as 'volunteer'; this rule deliberately does NOT
     * treat NULL on its own as a volunteer, only a NULL/other member_type that came in through a volunteer source.)
     */
    public static function appliesTo(User $user): bool
    {
        if ($user->isVolunteer()) {
            return true;
        }

        if (! $user->getKey() || ! in_array($user->role, self::LOCKABLE_ROLES, true)) {
            return false;
        }

        return TeamProfile::query()
            ->where('user_id', $user->getKey())
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('member_type', 'volunteer')->orWhereIn('source', self::VOLUNTEER_SOURCES))
            ->exists();
    }

    /**
     * A 403 response when $user is a locked volunteer and $request tries to write any locked field; null when the request may go on.
     * A field counts as "written" when its key is present in the request, whatever its value: nothing is compared or guessed.
     */
    public static function refusal(Request $request, User $user): ?JsonResponse
    {
        $touched = array_values(array_filter(self::LOCKED_FIELDS, fn (string $field) => $request->has($field)));
        if ($touched === [] || ! self::appliesTo($user)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'code' => 'volunteer_profile_locked',
            'message' => 'بيانات الملف الشخصي مقفلة لحساب المتطوع. لتصحيحها تواصل مع الإدارة؛ ويمكنك تحديث صورتك الشخصية.',
            'message_en' => 'A volunteer profile is locked. Contact the administration to correct it; you can still update your profile picture.',
            'fields' => $touched,
        ], 403);
    }
}
