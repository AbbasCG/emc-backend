<?php

namespace App\Http\Controllers\Public;

use App\Exceptions\InstructorInvitationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InstructorInvitation\AcceptInstructorInvitationRequest;
use App\Http\Requests\InstructorInvitation\InspectInstructorInvitationRequest;
use App\Services\InstructorInvitationService;
use Illuminate\Http\JsonResponse;

/**
 * The page behind the link in the instructor invitation message. Public, but only a valid, unexpired, unused token does anything; the token
 * is taken from the request BODY (never a URL, so it is not in an access log), and every wrong token gets the same answer shape.
 *
 *   POST /api/instructor-invitations/inspect  {token}
 *        → {success, state: valid | expired | used | cancelled | unavailable, and for `valid` only: course_title, email_masked, expires_at,
 *           required_fields, optional_fields, limits}. Always HTTP 200, so the page decides from `state`.
 *   POST /api/instructor-invitations/accept   multipart {token, name, title, bio, country_code, city, timezone, image?, password, password_confirmation, terms_accepted, age_confirmed}
 *        → {success: true, message, login_url}, or {success: false, code, message} with code
 *          validation_failed (422) | expired | used | cancelled | unavailable (410) | needs_review (409)
 */
class InstructorInvitationController extends Controller
{
    public function __construct(private readonly InstructorInvitationService $invitations)
    {
    }

    public function inspect(InspectInstructorInvitationRequest $request): JsonResponse
    {
        $result = $this->invitations->inspect($request->validated('token'));

        return response()->json(['success' => $result['state'] === 'valid'] + $result);
    }

    public function accept(AcceptInstructorInvitationRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $this->invitations->accept($data['token'], [
                'name'     => $data['name'],
                'title'    => $data['title'],
                'bio'      => $data['bio'],
                'country_code' => $data['country_code'],
                'city'     => $data['city'],
                'timezone' => $data['timezone'],
                'password' => $data['password'],
            ], $request->file('image'));
        } catch (InstructorInvitationException $e) {
            return response()->json(['success' => false, 'code' => $e->reason, 'message' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json([
            'success'   => true,
            'message'   => 'اكتمل ملفك التدريبي وفُعّل حسابك. يمكنك الآن تسجيل الدخول بكلمة المرور التي اخترتها.',
            'login_url' => InstructorInvitationService::loginUrl(),
        ]);
    }
}
