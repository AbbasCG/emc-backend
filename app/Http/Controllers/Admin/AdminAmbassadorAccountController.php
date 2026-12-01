<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\AmbassadorActivationException;
use App\Http\Controllers\Controller;
use App\Models\AmbassadorApplication;
use App\Services\AmbassadorActivationService;
use App\Services\AmbassadorInvitationService;
use App\Services\AmbassadorVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The account side of an approved ambassador, for someone who holds `ambassadors.activate_account` (the route's permission AND re-checked
 * here, like link-account / activate-account):
 *
 *   POST admin/ambassador-applications/{id}/invite-account            «إنشاء حساب سفير وإرسال دعوة»
 *   POST admin/ambassador-applications/{id}/resend-invitation         a new link for an invitation that expired or was lost
 *   POST admin/ambassador-applications/{id}/send-email-verification   «إرسال رسالة توثيق البريد» (the existing, unverified account)
 *   POST admin/ambassador-applications/verification-batch             «إرسال التوثيق للمحدّدين»: `mode` = preview | send
 *
 * Every answer is the state only, never the applicant's data. Refusals carry a machine `reason`, an Arabic `message` and, where a person has
 * to review something (an existing account that blocked an invitation), the `accounts` to look at.
 */
class AdminAmbassadorAccountController extends Controller
{
    public function __construct(
        private readonly AmbassadorInvitationService $invitations,
        private readonly AmbassadorVerificationService $verification,
    ) {
    }

    public function invite(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        if ($denied = $this->deny($request, 'ليست لديك صلاحية إنشاء حساب سفير وإرسال دعوة.')) {
            return $denied;
        }

        try {
            $result = $this->invitations->invite($ambassadorApplication, $request->user());
        } catch (AmbassadorActivationException $e) {
            return $this->refusal($e);
        }

        return response()->json([
            'success' => true,
            'message' => $result['already'] ? 'أُنشئ الحساب وأُرسلت الدعوة من قبل؛ لم يتغير شيء.'
                : (($result['mail_queued'] ?? true) ? 'أُنشئ حساب السفير وأُرسلت إليه رسالة الدعوة.' : 'أُنشئ الحساب لكن تعذّر إدراج رسالة الدعوة. أرسل رابطًا جديدًا.'),
            'data'    => ['id' => $ambassadorApplication->id, 'already' => $result['already'], 'user_id' => $result['user_id'], 'mail_queued' => $result['mail_queued'] ?? true],
        ]);
    }

    public function resendInvitation(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        if ($denied = $this->deny($request, 'ليست لديك صلاحية إرسال دعوة السفير.')) {
            return $denied;
        }

        try {
            $this->invitations->reissue($ambassadorApplication, $request->user());
        } catch (AmbassadorActivationException $e) {
            return $this->refusal($e);
        }

        return response()->json(['success' => true, 'message' => 'أُرسل رابط دعوة جديد، وتوقّف الرابط السابق عن العمل.', 'data' => ['id' => $ambassadorApplication->id]]);
    }

    public function cancelInvitation(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        if ($denied = $this->deny($request, 'ليست لديك صلاحية إلغاء دعوة السفير.')) {
            return $denied;
        }

        try {
            $r = $this->invitations->cancel($ambassadorApplication, $request->user());
        } catch (AmbassadorActivationException $e) {
            return $this->refusal($e);
        }

        return response()->json([
            'success' => true,
            'message' => $r['account_deleted'] ? 'أُلغيت الدعوة وحُذف الحساب الذي لم يُستخدم؛ البريد متاح من جديد.' : 'أُلغيت الدعوة وفُكّ ارتباط السجل بالحساب.',
            'data'    => ['id' => $ambassadorApplication->id, 'account_deleted' => $r['account_deleted']],
        ]);
    }

    public function sendVerification(Request $request, AmbassadorApplication $ambassadorApplication): JsonResponse
    {
        if ($denied = $this->deny($request, 'ليست لديك صلاحية إرسال رسالة التوثيق.')) {
            return $denied;
        }

        $r = $this->verification->sendOne($ambassadorApplication, $request->user());
        if ($r['sent']) {
            return response()->json(['success' => true, 'message' => 'أُرسلت رسالة توثيق البريد الإلكتروني. لا يتغير دور الحساب ولا يُفعَّل ملف السفير بإرسالها.', 'data' => ['id' => $ambassadorApplication->id]]);
        }

        $reason = (string) $r['reason'];
        $payload = ['success' => false, 'reason' => $reason, 'message' => AmbassadorVerificationService::REASONS[$reason] ?? 'تعذّر إرسال رسالة التوثيق.'];
        if ($r['retry_after'] !== null) {
            $payload['retry_after'] = $r['retry_after'];
        }

        return response()->json($payload + ['errors' => ['verification' => [$payload['message']]]], $reason === 'throttled' ? 429 : 409);
    }

    public function verificationBatch(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'ليست لديك صلاحية إرسال رسائل التوثيق.')) {
            return $denied;
        }

        $max = max(1, (int) config('ambassadors.verification_batch_max', 200));
        $data = $request->validate([
            'mode'       => ['required', 'in:preview,send'],
            'ids'        => ['required', 'array', 'min:1', 'max:'.$max],
            'ids.*'      => ['integer', 'min:1'],
            'request_id' => ['required_if:mode,send', 'nullable', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        if ($data['mode'] === 'preview') {
            return response()->json(['success' => true, 'data' => $this->verification->preview($data['ids'], $request->user())]);
        }

        try {
            $result = $this->verification->sendBatch($data['ids'], (string) $data['request_id'], $request->user());
        } catch (AmbassadorActivationException $e) {
            return $this->refusal($e);
        }

        return response()->json([
            'success' => true,
            'message' => $result['replayed'] ? 'هذا الطلب نُفّذ من قبل؛ لم يُرسل شيء جديد.' : "أُرسلت {$result['sent']} رسالة توثيق واستُبعد {$result['excluded']}.",
            'data'    => $result,
        ]);
    }

    private function deny(Request $request, string $message): ?JsonResponse
    {
        return AmbassadorActivationService::canActivate($request->user()) ? null : response()->json(['success' => false, 'message' => $message], 403);
    }

    private function refusal(AmbassadorActivationException $e): JsonResponse
    {
        return response()->json([
            'success' => false,
            'reason'  => $e->reason,
            'message' => $e->getMessage(),
            'errors'  => ['account' => [$e->getMessage()]],
        ] + $e->context, $e->httpStatus);
    }
}
