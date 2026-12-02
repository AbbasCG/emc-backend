<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * EMC-TCK-2026-081: a volunteer's own profile data (name, e-mail, phone, city, country) is kept by the organisation and is not
 * editable by the volunteer. The profile page greys the fields out, but a screen is not a control: the same lock has to hold on
 * every endpoint that writes those columns (PUT/PATCH /profile and PUT /mobile/profile), otherwise one request from the browser
 * console or the mobile app changes the data anyway.
 *
 * The profile picture is deliberately NOT locked (POST /profile/avatar and DELETE /profile/avatar do not call this).
 * Changing the data is done for the volunteer by HR (volunteer HR profile / team profile), so a request that does not touch the
 * locked fields is unaffected.
 */
final class VolunteerProfileLock
{
    /** The profile fields a volunteer may not change themselves (`instructor_bio` is included: a volunteer has no instructor profile). */
    public const LOCKED_FIELDS = ['name', 'email', 'phone', 'city', 'country', 'instructor_bio'];

    /**
     * A 403 response when $user is a volunteer and $request tries to write any locked field; null when the request may go on.
     * A field counts as "written" when its key is present in the request, whatever its value: nothing is compared or guessed.
     */
    public static function refusal(Request $request, User $user): ?JsonResponse
    {
        if (! $user->isVolunteer()) {
            return null;
        }

        $touched = array_values(array_filter(self::LOCKED_FIELDS, fn (string $field) => $request->has($field)));
        if ($touched === []) {
            return null;
        }

        return response()->json([
            'success' => false,
            'code' => 'volunteer_profile_locked',
            'message' => 'بيانات الملف الشخصي مقفلة لحساب المتطوع. لتعديلها تواصل مع الموارد البشرية؛ ويمكنك تحديث صورتك الشخصية.',
            'message_en' => 'A volunteer profile is locked. Contact HR to change it; you can still update your profile picture.',
            'fields' => $touched,
        ], 403);
    }
}
