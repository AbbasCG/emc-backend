<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\Instructor;
use App\Models\User;
use App\Services\AccountErasureService;
use App\Services\AuditLogService;
use App\Services\PersonalDataExportService;
use App\Services\AvatarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    // ─── GET /api/profile ────────────────────────────────────────────────────

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isTeacher()) {
            $user->loadMissing('instructorProfile');
        }

        return response()->json([
            'success' => true,
            'user'    => UserResource::make($user),
        ]);
    }

    // ─── PUT /api/profile ────────────────────────────────────────────────────

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name'           => 'sometimes|string|max:255',
            'email'          => [
                'sometimes', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'phone'          => 'sometimes|nullable|string|max:30',
            'city'           => 'sometimes|nullable|string|max:100',
            'country'        => 'sometimes|nullable|string|max:100',
            'instructor_bio' => 'sometimes|nullable|string|max:2000',
        ]);

        // Update instructor bio for teacher/instructor roles
        $instructorBio = null;
        $hasBioUpdate  = array_key_exists('instructor_bio', $data);
        if ($hasBioUpdate) {
            $instructorBio = $data['instructor_bio'];
            unset($data['instructor_bio']);

            if ($user->isTeacher()) {
                Instructor::updateOrCreate(
                    ['user_id' => $user->id],
                    ['bio' => $instructorBio, 'name' => $user->name],
                );
            }
        }

        $emailChanged = isset($data['email']) && $data['email'] !== $user->email;

        // The sign-in address is a credential: changing it, then using "forgot password", would hand the impersonator the
        // account for good. Name, phone and the rest stay editable during a preview.
        if ($emailChanged && \App\Support\ApiCredential::isImpersonating($request)) {
            return response()->json([
                'success' => false,
                'code' => 'impersonation_forbidden',
                'message' => 'لا يمكن تغيير البريد الإلكتروني أثناء الدخول بحساب مستخدم آخر.',
                'message_en' => 'The email address cannot be changed while impersonating another user.',
            ], 403);
        }

        if ($emailChanged) {
            // Clear verification — user must re-verify the new address
            $data['email_verified_at'] = null;
        }

        $oldSnap = [
            'name'    => $user->name,
            'email'   => $user->email,
            'phone'   => $user->phone,
            'city'    => $user->city,
            'country' => $user->country,
        ];

        // email_verified_at is deliberately not mass-assignable, so the reset is applied explicitly.
        $user->fill(collect($data)->except('email_verified_at')->all());
        if ($emailChanged) {
            $user->forceFill(['email_verified_at' => null]);
        }
        $user->save();
        $fresh = $user->fresh();
        if ($emailChanged) {
            app(\App\Services\EmailVerificationService::class)->sendInitial($fresh);
        }
        if ($fresh->isTeacher()) {
            $fresh->loadMissing('instructorProfile');
        }

        AuditLogService::log('updated', 'User', $user->id, $fresh->name, $oldSnap, [
            'name'    => $fresh->name,
            'email'   => $fresh->email,
            'phone'   => $fresh->phone,
            'city'    => $fresh->city,
            'country' => $fresh->country,
        ], ['self_profile_update' => true, 'email_changed' => $emailChanged], $request);

        return response()->json([
            'success'       => true,
            'message'       => $emailChanged
                ? 'Profile updated. Email changed — please verify your new address.'
                : 'Profile updated successfully.',
            'email_changed' => $emailChanged,
            'user'          => UserResource::make($fresh),
        ]);
    }

    // ─── POST /api/profile/avatar ─────────────────────────────────────────────

    public function uploadAvatar(Request $request): JsonResponse
    {
        $request->validate(['avatar' => AvatarService::RULES]);

        $user = $request->user();
        $url  = AvatarService::replace($user, $request->file('avatar'));

        return response()->json([
            'success'           => true,
            'message'           => 'Profile photo uploaded successfully.',
            'profile_photo_url' => $url,
            'avatar_url'        => $url, // backward-compat alias
            'user'              => UserResource::make($user->fresh()),
        ]);
    }

    // ─── GET /api/profile/export ─────────────────────────────────────────────

    /** «تصدير بياناتي» (AVG art. 15 / 20): a downloadable JSON copy of the personal data held about the signed-in person. */
    public function export(Request $request, PersonalDataExportService $export): JsonResponse
    {
        $user = $request->user();
        $data = $export->build($user);

        AuditLogService::log('account.data_exported', 'User', $user->id, null, null, null, ['sections' => array_keys($data)], $request);

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="emc-my-data-'.now()->format('Y-m-d').'.json"',
            'Cache-Control'       => 'no-store, private',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    // ─── DELETE /api/profile ─────────────────────────────────────────────────

    /**
     * «حذف حسابي» (AVG art. 17). The person is ANONYMIZED, not removed: see AccountErasureService (financial records are kept for 7 years).
     * The current password is required, so a stolen session cannot erase an account.
     */
    public function destroy(Request $request, AccountErasureService $erasure): JsonResponse
    {
        $user = $request->user();

        if (! is_string($request->input('password')) || ! Hash::check($request->input('password'), (string) $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'كلمة المرور غير صحيحة؛ لم يُحذف الحساب.',
                'errors'  => ['password' => ['كلمة المرور غير صحيحة.']],
            ], 422);
        }

        // Guard: super_admin cannot delete if they are the last one
        if ($user->isSuperAdmin()) {
            $otherSuperAdmins = User::where('role', 'super_admin')
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherSuperAdmins === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete the only super_admin account. Assign another super_admin first.',
                ], 422);
            }
        }

        $erasure->erase($user);

        return response()->json([
            'success' => true,
            'message' => 'Your account has been deleted.',
        ]);
    }

}
