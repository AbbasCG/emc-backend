<?php

namespace App\Http\Controllers\Ambassador;

use App\Http\Controllers\Controller;
use App\Models\AmbassadorApplication;
use App\Services\AmbassadorProfileService;
use App\Services\AvatarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «ملف السفير»: the signed-in account's OWN ambassador profile, and nothing else.
 *
 * Scoping is structural, not a check that could be forgotten: the record is found ONLY through `user_id = the authenticated user`
 * (AmbassadorProfileService::visibleRecordFor). These endpoints take no account / ambassador id from the client (a `user_id` or `id` in the
 * query or body is ignored), so there is no parameter to tamper with and no way to read or change another ambassador's profile.
 *
 * The profile stays readable whatever the ambassador's status: a paused ambassador (or one who is no longer an ambassador) still
 * opens it to read their status. Actions meant for ACTIVE ambassadors (changing the photo here) are refused otherwise.
 */
class AmbassadorProfileController extends Controller
{
    /** GET /api/ambassador/profile */
    public function show(Request $request): JsonResponse
    {
        $record = AmbassadorProfileService::visibleRecordFor($request->user());

        if (! $record && AmbassadorProfileService::recordFor($request->user()) !== null) {
            // linked, but neither activated nor proven: the profile opens once an authorised admin activates the account
            return response()->json([
                'success' => false,
                'code'    => 'ACTIVATION_PENDING',
                'message' => 'ملف السفير الخاص بك بانتظار تفعيل الحساب من إدارة السفراء. سيصلك بريد عند اكتمال التفعيل.',
            ], 404);
        }

        if (! $record) {
            return response()->json([
                'success' => false,
                'message' => 'حسابك غير مرتبط بسجل سفير. إن كنت سفيرًا معتمدًا فتواصل مع إدارة السفراء لربط حسابك.',
            ], 404);
        }

        return response()->json(['success' => true, 'data' => $this->shape($request, $record)]);
    }

    /** POST /api/ambassador/profile/photo — the ambassador replaces their own photo (the same account photo the profile page uses). */
    public function updatePhoto(Request $request): JsonResponse
    {
        $record = AmbassadorProfileService::visibleRecordFor($request->user());

        if (! $record) {
            return response()->json(['success' => false, 'message' => 'حسابك غير مرتبط بسجل سفير.'], 404);
        }

        if ($record->ambassador_status !== AmbassadorApplication::AMBASSADOR_ACTIVE) {
            return response()->json([
                'success' => false,
                'message' => 'تغيير الصورة من ملف السفير متاح للسفير النشط فقط. حالتك الحالية: '.$record->ambassadorStatusLabel().'.',
            ], 403);
        }

        $request->validate(['avatar' => AvatarService::RULES]);

        AvatarService::replace($request->user(), $request->file('avatar'));

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث صورتك الشخصية.',
            'data'    => $this->shape($request, $record),
        ]);
    }

    /** When the application was approved: the latest history entry that moved it to «approved», else the last status update. */
    private function approvedAt(AmbassadorApplication $record): ?\Carbon\CarbonInterface
    {
        $entry = $record->statusHistory()->where('to_status', 'approved')->reorder('changed_at', 'desc')->first();

        return $entry?->changed_at ?? ($record->status === 'approved' ? $record->status_updated_at : null);
    }

    /** @return array<string, mixed> */
    private function shape(Request $request, AmbassadorApplication $record): array
    {
        $user = $request->user()->fresh();

        return [
            'name'                    => $record->full_name ?: $user->name,
            'title'                   => 'سفير مركز EMC',
            'ambassador_number'       => $record->ambassador_number,
            'status'                  => $record->ambassador_status,
            'status_label'            => $record->ambassadorStatusLabel(),
            'is_active'               => $record->ambassador_status === AmbassadorApplication::AMBASSADOR_ACTIVE,
            'photo_url'               => $user->avatar_url,
            'university'              => $record->university_name,
            'faculty'                 => $record->faculty,
            'major'                   => $record->major,
            // «بيانات العضوية» and the rest of the academic card: only what is really stored (the screen hides an empty optional field).
            'approved_at'             => $this->approvedAt($record)?->toIso8601String(),
            'study_year'              => $record->study_year,
            'country'                 => $record->country,
            'city'                    => $record->city,
            // The signed-in account's own email, shown to its owner only (this response is the caller's own profile).
            'account_email'           => $user->email,
            'account_activated'       => $record->account_activated_at !== null,
        ];
    }
}
