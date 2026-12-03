<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\InstructorInvitationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InstructorInvitation\InviteInstructorEmailRequest;
use App\Models\Course;
use App\Models\InstructorCourseInvitation;
use App\Services\InstructorInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «دعوة مدرب جديد» for programs staff, from the course create / edit page. The routes already require the admin-courses role list AND the
 * `instructor_invitations.manage` permission; every action re-checks the permission here (like the ambassador account actions).
 *
 *   POST admin/instructor-invitations/lookup             {email, course_id?}  what is behind an email: available | instructor | needs_review |
 *                                                                       open_invitation (the panel only when it is on `course_id`)
 *   POST admin/courses/{course}/instructor-invitations      {email}     invite (201), or the same open invitation again (200, no new message)
 *   GET  admin/courses/{course}/instructor-invitation                   the latest invitation of the course, or null
 *   POST admin/courses/{course}/instructor-invitations/{invitation}/resend
 *   POST admin/courses/{course}/instructor-invitations/{invitation}/cancel
 *
 * An answer carries the invitation as `data` (the «panel»: state, the delivery state of the message, who may resend / cancel) and never the
 * token or the link. A refusal is {success: false, code, message} plus what the screen needs (`data` = the panel under review, `instructor`).
 */
class AdminInstructorInvitationController extends Controller
{
    public function __construct(private readonly InstructorInvitationService $invitations)
    {
    }

    public function lookup(InviteInstructorEmailRequest $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        try {
            $data = $this->invitations->lookup($request->validated('email'), $request->user(), $request->validated('course_id') !== null ? (int) $request->validated('course_id') : null);
        } catch (InstructorInvitationException $e) {
            return $this->refusal($e);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function store(InviteInstructorEmailRequest $request, Course $course): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        try {
            $r = $this->invitations->invite($course, $request->validated('email'), $request->user());
        } catch (InstructorInvitationException $e) {
            return $this->refusal($e);
        }

        $panel = $this->invitations->panel($r['invitation'], $request->user());

        return response()->json([
            'success'     => true,
            'message'     => ! ($r['created'] || $r['renewed']) ? 'توجد دعوة مفتوحة لهذا البريد على هذه الدورة؛ لم تُرسل رسالة جديدة.'
                : match ($r['mail_state']) {
                    'queued'  => $r['renewed'] ? 'كانت دعوة هذا البريد قد انتهت، فجُدّدت وأُرسل رابط جديد.' : 'أُرسلت دعوة المدرب إلى البريد.',
                    'skipped' => 'حُفظت الدعوة لكن الإرسال موقوف من إعدادات البريد، فلم تُرسل أي رسالة. أعد إرسال الدعوة بعد استئناف الإرسال.',
                    default   => 'حُفظت الدعوة لكن تعذّر إدراج رسالتها في قائمة الإرسال. أعد إرسال الدعوة.',
                },
            'created'     => $r['created'],
            'renewed'     => $r['renewed'],
            'mail_queued' => ($r['created'] || $r['renewed']) ? $r['mail_queued'] : null,
            'mail_state'  => ($r['created'] || $r['renewed']) ? $r['mail_state'] : null,
            'data'        => $panel,
        ], $r['created'] ? 201 : 200);
    }

    public function show(Request $request, Course $course): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        $inv = $this->invitations->latestFor($course);

        return response()->json(['success' => true, 'data' => $inv ? $this->invitations->panel($inv, $request->user()) : null]);
    }

    public function resend(Request $request, Course $course, InstructorCourseInvitation $invitation): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        try {
            $r = $this->invitations->resend($course, $invitation, $request->user());
        } catch (InstructorInvitationException $e) {
            return $this->refusal($e);
        }

        return response()->json([
            'success'     => true,
            'message'     => match ($r['mail_state']) {
                'queued'  => 'أُرسل رابط دعوة جديد، وتوقّف الرابط السابق عن العمل.',
                'skipped' => 'الإرسال موقوف من إعدادات البريد، فلم تُرسل أي رسالة.',
                default   => 'جُدّدت الدعوة لكن تعذّر إدراج رسالتها في قائمة الإرسال. أعد المحاولة.',
            },
            'mail_queued' => $r['mail_queued'],
            'mail_state'  => $r['mail_state'],
            'data'        => $this->invitations->panel($r['invitation'], $request->user()),
        ]);
    }

    public function cancel(Request $request, Course $course, InstructorCourseInvitation $invitation): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        try {
            $inv = $this->invitations->cancel($course, $invitation, $request->user());
        } catch (InstructorInvitationException $e) {
            return $this->refusal($e);
        }

        return response()->json(['success' => true, 'message' => 'أُلغيت الدعوة وتوقّف رابطها عن العمل.', 'data' => $this->invitations->panel($inv, $request->user())]);
    }

    private function deny(Request $request): ?JsonResponse
    {
        return InstructorInvitationService::canManage($request->user())
            ? null
            : response()->json(['success' => false, 'code' => 'forbidden', 'message' => 'ليست لديك صلاحية دعوة المدربين الجدد.'], 403);
    }

    private function refusal(InstructorInvitationException $e): JsonResponse
    {
        $body = ['success' => false, 'code' => $e->reason, 'message' => $e->getMessage()];
        $context = $e->context;
        if (array_key_exists('invitation', $context)) {
            $body['data'] = $context['invitation'];
            unset($context['invitation']);
        }

        $response = response()->json($body + $context, $e->httpStatus);
        if (isset($context['retry_after'])) {
            $response->header('Retry-After', (string) $context['retry_after']);
        }

        return $response;
    }
}
