<?php

namespace App\Http\Controllers\Public;

use App\Exceptions\AmbassadorActivationException;
use App\Http\Controllers\Controller;
use App\Services\AmbassadorInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The page behind the link in the invitation message. Public, but only a valid, unexpired, unused token does anything; the token is
 * taken from the request BODY (never a URL, so it is not in an access log), and every wrong token gets the same answer shape.
 *
 *   POST /api/ambassador-invitations/inspect   {token}                              → can this link still be used? (name + masked email)
 *   POST /api/ambassador-invitations/accept    {token, password, password_confirmation}   → sets the password, verifies the email, activates
 */
class AmbassadorInvitationController extends Controller
{
    public function __construct(private readonly AmbassadorInvitationService $invitations)
    {
    }

    public function inspect(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:200']]);

        $state = $this->invitations->inspect($data['token']);

        return response()->json(['success' => $state['status'] === 'valid', 'data' => $state], $state['status'] === 'valid' ? 200 : 410);
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token'    => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);

        try {
            $this->invitations->accept($data['token'], $data['password']);
        } catch (AmbassadorActivationException $e) {
            return response()->json(['success' => false, 'reason' => $e->reason, 'message' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json(['success' => true, 'message' => 'تم تعيين كلمة المرور وتوثيق بريدك وتفعيل ملف السفير. يمكنك الآن تسجيل الدخول.']);
    }
}
