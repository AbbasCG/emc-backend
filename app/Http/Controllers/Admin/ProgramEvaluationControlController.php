<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\ProgramEvaluationControl;
use App\Exceptions\ProgramJourneyException;
use App\Services\ProgramEvaluationControlService as Controls;
use App\Support\ApiCredential;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Per-program evaluation control (the «التقييمات» tab of the program details page). Every endpoint answers the full GET payload
 * (ProgramEvaluationControlService::payload). Reading: the program pages' gate. Writing: that gate AND program_evaluations.manage,
 * never while impersonating (403 IMPERSONATION_READ_ONLY). 409 EVALUATION_TRANSITION_NOT_ALLOWED when the current state does not allow
 * the action.
 */
class ProgramEvaluationControlController extends Controller
{
    public function __construct(private readonly Controls $controls) {}

    /** GET /api/admin/programs/{course}/evaluation-control */
    public function show(Request $request, Course $course): JsonResponse
    {
        return $this->respond($request, $course);
    }

    /** POST .../evaluation-control/open */
    public function open(Request $request, Course $course): JsonResponse
    {
        $this->refuseImpersonation($request);

        return $this->act($request, $course, Controls::ACTION_OPEN);
    }

    /** POST .../evaluation-control/pause */
    public function pause(Request $request, Course $course): JsonResponse
    {
        $this->refuseImpersonation($request);

        return $this->act($request, $course, Controls::ACTION_PAUSE);
    }

    /** POST .../evaluation-control/reopen — answers `still_expired: true` when the program stays past its end (reopen never extends). */
    public function reopen(Request $request, Course $course): JsonResponse
    {
        $this->refuseImpersonation($request);

        return $this->act($request, $course, Controls::ACTION_REOPEN);
    }

    /** PUT .../evaluation-control/validity {mode: 7d|30d|custom|none, custom_expires_at_local?: 'YYYY-MM-DDTHH:mm' (Amsterdam)} */
    public function validity(Request $request, Course $course): JsonResponse
    {
        $this->refuseImpersonation($request);

        $data = $request->validate([
            'mode'                     => ['required', 'string', 'in:'.implode(',', ProgramEvaluationControl::MODES)],
            'custom_expires_at_local'  => ['nullable', 'string', 'max:16', 'required_if:mode,'.ProgramEvaluationControl::MODE_CUSTOM],
        ], [
            'mode.required'                       => 'اختر مدة الصلاحية.',
            'mode.in'                             => 'مدة الصلاحية غير معروفة.',
            'custom_expires_at_local.required_if' => 'حدّد تاريخ ووقت انتهاء التقييم.',
        ]);

        $custom = null;
        if ($data['mode'] === ProgramEvaluationControl::MODE_CUSTOM) {
            $custom = Controls::parseLocal((string) $data['custom_expires_at_local']);
            if ($custom === null) {
                throw ValidationException::withMessages(['custom_expires_at_local' => 'صيغة التاريخ والوقت غير صحيحة أو أن هذا الوقت غير موجود بتوقيت هولندا.']);
            }
            if ($custom->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages(['custom_expires_at_local' => 'يجب أن يكون موعد الانتهاء في المستقبل.']);
            }
        }

        return $this->act($request, $course, Controls::ACTION_VALIDITY, ['mode' => $data['mode'], 'custom_expires_at' => $custom]);
    }

    /** POST .../evaluation-control/cancel {confirmation: 'CANCEL'} — final. */
    public function cancel(Request $request, Course $course): JsonResponse
    {
        $this->refuseImpersonation($request);

        $request->validate(
            ['confirmation' => ['required', 'string', 'in:'.Controls::CANCEL_CONFIRMATION]],
            ['confirmation.required' => 'يلزم تأكيد الإلغاء.', 'confirmation.in' => 'يلزم تأكيد الإلغاء.'],
        );

        return $this->act($request, $course, Controls::ACTION_CANCEL);
    }

    /** @param array<string, mixed> $validity */
    private function act(Request $request, Course $course, string $action, array $validity = []): JsonResponse
    {
        $result = $this->controls->apply($course, $action, $request->user(), $validity);

        return $this->respond($request, $course, $action === Controls::ACTION_REOPEN ? ['still_expired' => $result['still_expired']] : []);
    }

    /** An administrator previewing someone's account changes nothing (checked before validation, so nothing about the body leaks). */
    private function refuseImpersonation(Request $request): void
    {
        if (ApiCredential::isImpersonating($request)) {
            throw new ProgramJourneyException('IMPERSONATION_READ_ONLY', 'لا يمكن تغيير حالة التقييم أثناء معاينة حساب مستخدم آخر.', 403);
        }
    }

    /** @param array<string, mixed> $extra */
    private function respond(Request $request, Course $course, array $extra = []): JsonResponse
    {
        $payload = $this->controls->payload($course, $request->user());
        // an impersonated session is read-only (every write is refused), so it is never told it can manage
        if (ApiCredential::isImpersonating($request)) {
            $payload['can_manage'] = false;
        }

        return response()->json($payload + $extra)->header('Cache-Control', 'no-store, private');
    }
}
