<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\Instructor;
use App\Models\User;
use App\Services\AccountErasureService;
use App\Services\AuditLogService;
use App\Support\VolunteerProfileLock;
use App\Services\PersonalDataExportService;
use App\Services\AvatarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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

    // ─── PUT /api/profile/timezone ───────────────────────────────────────────

    /**
     * «منطقتي الزمنية»: the person's own IANA timezone. Program times (mail, screens, calendar) are shown to them in it; with none, in
     * the Netherlands time the programs are scheduled in. Saving it is also the confirmation (timezone_confirmed_at), so the prompt
     * that asks for it stops asking. Open to every authenticated role, and to a volunteer too (it is not profile data kept by the
     * organisation).
     */
    public function updateTimezone(Request $request): JsonResponse
    {
        $data = $request->validate([
            'timezone' => ['required', 'string', 'max:64', 'timezone:all'],
        ], [
            'timezone.required' => 'المنطقة الزمنية مطلوبة.',
            'timezone.timezone' => 'المنطقة الزمنية غير صالحة.',
        ]);

        $user = $request->user();
        $zone = \App\Support\RecipientLocalTime::validZone($data['timezone']) ?? $data['timezone'];   // the canonical spelling of the id
        $old  = $user->timezone;

        $user->forceFill(['timezone' => $zone, 'timezone_confirmed_at' => now()])->save();

        AuditLogService::log('timezone_updated', 'User', $user->id, $user->name, ['timezone' => $old], ['timezone' => $zone], null, $request);

        return response()->json([
            'success'               => true,
            'timezone'              => $user->timezone,
            'timezone_confirmed_at' => $user->timezone_confirmed_at?->toIso8601String(),
        ]);
    }

    // ─── PUT /api/profile ────────────────────────────────────────────────────

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        // EMC-TCK-2026-081: a volunteer's profile data is not self-service (the avatar upload is not affected)
        if ($locked = VolunteerProfileLock::refusal($request, $user)) {
            return $locked;
        }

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

    // ─── POST /api/profile/export ────────────────────────────────────────────

    /**
     * «تصدير بياناتي» (AVG art. 15 / 20): a downloadable JSON copy of the personal data held about the signed-in person.
     * It is a POST that needs the CURRENT password: the copy holds everything about the person, so a stolen session or token must not be
     * enough to take it.
     */
    public function export(Request $request, PersonalDataExportService $export): JsonResponse
    {
        $user = $request->user();

        if ($refusal = $this->passwordRefusal($request, 'ACCOUNT_EXPORT_FAILED', 'لم يُنزَّل شيء.')) {
            return $refusal;
        }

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
     * The current password is required, so a stolen session cannot erase an account; only a settled student account may erase itself
     * (everyone else asks the administration), and the session that made the request is ended.
     */
    public function destroy(Request $request, AccountErasureService $erasure): JsonResponse
    {
        $user = $request->user();

        if ($refusal = $this->passwordRefusal($request, 'ACCOUNT_ERASURE_FAILED', 'لم يُحذف الحساب.')) {
            return $refusal;
        }

        // checked again inside the erasure, under the row lock, so a checkout started in another tab a moment ago cannot slip through
        if ($blocker = $erasure->erase($user)) {
            return response()->json([
                'success' => false,
                'reason'  => $blocker['code'],
                'message' => $blocker['message'],
                'errors'  => ['account' => [$blocker['message']]],
            ], 422);
        }

        // end the cookie session this request came in on, whatever the session driver is
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'success' => true,
            'message' => 'Your account has been deleted.',
        ]);
    }

    /**
     * The current password, from the request BODY only (never the query string, which ends up in access logs). A wrong attempt is
     * audited, like a failed login.
     */
    private function passwordRefusal(Request $request, string $auditAction, string $suffix): ?JsonResponse
    {
        $user = $request->user();
        $password = $request->isJson() ? $request->json('password') : $request->request->get('password');

        if (! is_string($password) || $password === '' || strlen($password) > 1024 || ! Hash::check($password, (string) $user->password)) {
            AuditLogService::log($auditAction, 'User', $user->id, null, null, null, ['reason' => 'wrong_password'], $request);

            return response()->json([
                'success' => false,
                'message' => 'كلمة المرور غير صحيحة؛ '.$suffix,
                'errors'  => ['password' => ['كلمة المرور غير صحيحة.']],
            ], 422);
        }

        return null;
    }

}
