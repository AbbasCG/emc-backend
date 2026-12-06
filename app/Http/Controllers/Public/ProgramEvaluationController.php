<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\ProgramEvaluationAnswerService as Answers;
use App\Support\ApiCredential;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The evaluation form of a finished program. Round 6: the secret link is bound to its invitee — both endpoints require sign-in
 * (auth:sanctum: 401 without it) and the signed-in account must be the invitation's own (403 NOT_INVITEE otherwise, revealing nothing
 * about the program). Both take the token in the request BODY (never a URL), and neither ever reveals another invitee or whether a
 * given person was invited. An administrator previewing the invitee's account may look (inspect) but never answers (submit 403
 * IMPERSONATION_READ_ONLY).
 */
class ProgramEvaluationController extends Controller
{
    public function __construct(private readonly Answers $answers) {}

    /** POST /api/program-evaluations/inspect {token} */
    public function inspect(Request $request): JsonResponse
    {
        $data    = $request->validate(['token' => ['required', 'string', 'max:200']]);
        $payload = $this->answers->inspect($data['token'], $request->user());

        if ($payload['state'] === Answers::NOT_INVITEE) {
            return $this->notInvitee();
        }

        return response()->json($payload)->header('Cache-Control', 'no-store, private');
    }

    /** POST /api/program-evaluations/submit {token, answers} */
    public function submit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token'   => ['required', 'string', 'max:200'],
            'answers' => ['required', 'array'],
        ]);

        $user       = $request->user();
        $invitation = $this->answers->find($data['token']);
        if ($invitation === null) {
            return $this->invalid();
        }
        if ((int) $invitation->user_id !== (int) $user->id) {
            return $this->notInvitee();
        }
        if (ApiCredential::isImpersonating($request)) {
            return response()->json(['success' => false, 'code' => 'IMPERSONATION_READ_ONLY', 'message' => 'لا يمكن إرسال التقييم نيابةً عن مشارك أثناء المعاينة.'], 403);
        }

        $result = $this->answers->submit($data['token'], $data['answers'], $user);

        return match ($result['status']) {
            'created'          => response()->json(['message' => 'شكرًا لك، تم استلام تقييمك.', 'state' => Answers::ANSWERED], 201),
            Answers::ANSWERED  => response()->json(['code' => 'ANSWERED', 'state' => Answers::ANSWERED, 'message' => 'تم إرسال التقييم من هذا الرابط مسبقًا.'], 409),
            Answers::CANCELLED => response()->json(['code' => 'EVALUATION_CANCELLED', 'state' => Answers::CANCELLED, 'message' => Answers::CANCELLED_MESSAGE_AR], 410),
            Answers::EXPIRED   => response()->json(['code' => 'EVALUATION_EXPIRED', 'state' => Answers::EXPIRED, 'message' => Answers::EXPIRED_MESSAGE_AR], 410),
            Answers::PAUSED    => response()->json(['code' => 'EVALUATION_PAUSED', 'state' => Answers::PAUSED, 'message' => Answers::PAUSED_MESSAGE_AR], 409),
            Answers::UNAVAILABLE => response()->json(['code' => 'UNAVAILABLE', 'state' => Answers::UNAVAILABLE, 'message' => Answers::UNAVAILABLE_MESSAGE_AR], 409),
            Answers::NOT_ELIGIBLE => response()->json(['code' => 'NOT_ELIGIBLE', 'state' => Answers::NOT_ELIGIBLE, 'message' => Answers::NOT_ELIGIBLE_MESSAGE_AR], 403),
            Answers::NOT_INVITEE => $this->notInvitee(),
            'rejected'         => response()->json(['message' => 'تحقق من إجاباتك وحاول مرة أخرى.', 'errors' => $result['errors'] ?? []], 422),
            default            => $this->invalid(),
        };
    }

    private function invalid(): JsonResponse
    {
        return response()->json(['code' => 'INVALID', 'state' => Answers::INVALID, 'message' => 'رابط التقييم غير صالح.'], 404);
    }

    private function notInvitee(): JsonResponse
    {
        return response()->json(['code' => 'NOT_INVITEE', 'state' => Answers::NOT_INVITEE, 'message' => Answers::NOT_INVITEE_MESSAGE_AR], 403);
    }
}
