<?php

namespace App\Support;

/**
 * Guest-only intake endpoints that skip CSRF verification.
 *
 * Sanctum's stateful pipeline (statefulApi) verifies CSRF for any browser request coming from the SPA's own origin. A visitor
 * who is not signed in has no CSRF cookie, so these public forms would answer 419 to the SPA that serves them. They act on
 * nobody's identity, so there is nothing for a forged cross-site request to abuse.
 *
 * Keep this list to EXACT paths of unauthenticated POST routes. PublicIntakePathsTest fails when a path here also matches a
 * route that requires authentication.
 */
final class PublicIntakePaths
{
    public const CSRF_EXEMPT = [
        'api/contact',
        'api/support-tickets',
        'api/workshop-requests',
        'api/volunteer-requests',
        'api/ambassador-applications',
        'api/consultant-applications',
        'api/expert-applications',
        'api/trainer-applications',
        'api/forms/*/submit',
        'api/ambassador-invitations/inspect',   // the person opening an emailed link has no session; the one-time token is the credential
        'api/ambassador-invitations/accept',
        'api/instructor-invitations/inspect',   // same: the emailed link is the credential, the visitor has no session
        'api/instructor-invitations/accept',
        // NOT api/program-evaluations/*: since round 6 the evaluation link works only for its signed-in invitee (auth:sanctum), so
        // it acts on an identity and keeps the normal CSRF check
    ];
}
