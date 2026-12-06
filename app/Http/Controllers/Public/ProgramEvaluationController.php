<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\ProgramEvaluationAnswerService as Answers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The public evaluation form of a finished program. No login: the secret link IS the credential. Both endpoints take the token in the
 * request BODY (never a URL), and neither ever reveals another invitee or whether a given person was invited.
 */
class ProgramEvaluationController extends Controller
{
    public function __construct(private readonly Answers $answers) {}

    /** POST /api/program-evaluations/inspect {token} */
    public function inspect(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:200']]);

        return response()->json($this->answers->inspect($data['token']));
    }

    /** POST /api/program-evaluations/submit {token, answers} */
    public function submit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token'   => ['required', 'string', 'max:200'],
            'answers' => ['required', 'array'],
        ]);

        $result = $this->answers->submit($data['token'], $data['answers']);

        return match ($result['status']) {
            'created'          => response()->json(['message' => 'شكرًا لك، تم استلام تقييمك.', 'state' => Answers::ANSWERED], 201),
            Answers::ANSWERED  => response()->json(['code' => 'ANSWERED', 'state' => Answers::ANSWERED, 'message' => 'تم إرسال التقييم من هذا الرابط مسبقًا.'], 409),
            Answers::EXPIRED   => response()->json(['code' => 'EXPIRED', 'state' => Answers::EXPIRED, 'message' => 'انتهت صلاحية رابط التقييم.'], 410),
            Answers::UNAVAILABLE => response()->json(['code' => 'UNAVAILABLE', 'state' => Answers::UNAVAILABLE, 'message' => Answers::UNAVAILABLE_MESSAGE_AR], 409),
            Answers::NOT_ELIGIBLE => response()->json(['code' => 'NOT_ELIGIBLE', 'state' => Answers::NOT_ELIGIBLE, 'message' => Answers::NOT_ELIGIBLE_MESSAGE_AR], 403),
            'rejected'         => response()->json(['message' => 'تحقق من إجاباتك وحاول مرة أخرى.', 'errors' => $result['errors'] ?? []], 422),
            default            => response()->json(['code' => 'INVALID', 'state' => Answers::INVALID, 'message' => 'رابط التقييم غير صالح.'], 404),
        };
    }
}
