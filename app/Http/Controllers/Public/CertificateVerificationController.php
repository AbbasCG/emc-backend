<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\CertificateResource;
use App\Models\Certificate;

class CertificateVerificationController extends Controller
{
    public function verify(string $code): \Illuminate\Http\JsonResponse
    {
        $certificate = Certificate::with(['user', 'course', 'track', 'workshop'])
            ->whereRaw('UPPER(verification_code) = ?', [strtoupper($code)])
            ->first();

        if (! $certificate) {
            return response()->json([
                'success' => false,
                'message' => 'Certificate not found. The verification code may be invalid.',
            ], 404);
        }

        if ($certificate->status === 'revoked') {
            return response()->json([
                'success' => false,
                'message' => 'This certificate has been revoked.',
                'data'    => ['status' => 'revoked'],
            ], 410);
        }

        if ($certificate->expires_at && now()->gt($certificate->expires_at)) {
            return response()->json([
                'success' => false,
                'message' => 'This certificate has expired.',
                'data'    => $this->publicView($certificate),
            ], 410);
        }

        return response()->json([
            'success' => true,
            'message' => 'Certificate is valid.',
            'data'    => $this->publicView($certificate),
        ]);
    }

    /** What anyone holding the code may see: never the holder's email address, account id or the file/internal fields (the name is the point of a verifiable certificate). */
    private function publicView(\App\Models\Certificate $certificate): array
    {
        $data = (new CertificateResource($certificate))->resolve(request());
        unset($data['recipient_email'], $data['user'], $data['pdf_info'], $data['metadata']);

        return $data;
    }
}
