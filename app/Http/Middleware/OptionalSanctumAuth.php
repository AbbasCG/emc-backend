<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * If a valid Sanctum personal access token is sent, authenticate the user
 * without requiring auth for the route (guests can still hit the endpoint).
 */
class OptionalSanctumAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        if (! $token) {
            return $next($request);
        }

        $accessToken = PersonalAccessToken::findToken($token);

        // An expired token is no sign-in at all, exactly as Sanctum's own guard treats it on an `auth:sanctum` route (it answers 401
        // there); on an optional route the caller simply carries on as a guest. Without this an expired or stolen-and-expired token
        // kept acting as its user for ever on every optional-auth route (enrolling, submitting a form, an ambassador application).
        if ($accessToken && $this->isExpired($accessToken)) {
            $accessToken = null;
        }

        $user = $accessToken?->tokenable;

        // EnsureUserIsActive ran BEFORE this middleware (it is appended to the whole api group), when no user was resolved yet, so a
        // suspended account's token would otherwise act as a signed-in user on every optional-auth route (enrolling, submitting a
        // form). A suspended token browses as a guest on safe requests and is refused on anything that changes data.
        if ($user && ! $user->is_active) {
            if (! $request->isMethodSafe()) {
                return response()->json(['success' => false, 'message' => 'Account is suspended.'], 403);
            }

            return $next($request);
        }

        if ($user) {
            // Attach the token, exactly as Sanctum's own guard does, so currentAccessToken() tells a scoped / impersonation
            // token from a first-party one (App\Support\ApiCredential). Without it the request would look like a cookie session.
            $user->withAccessToken($accessToken);
            Auth::guard('sanctum')->setUser($user);
            Auth::shouldUse('sanctum');
        }

        return $next($request);
    }

    /** The same two rules Sanctum's guard applies: the global `sanctum.expiration` (minutes since creation) and the token's own `expires_at`. */
    private function isExpired(PersonalAccessToken $token): bool
    {
        $minutes = config('sanctum.expiration');

        return ($minutes && (! $token->created_at || $token->created_at->lte(now()->subMinutes((int) $minutes))))
            || ($token->expires_at && $token->expires_at->isPast());
    }
}
