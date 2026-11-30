<?php

namespace App\Support;

use App\Services\SubmissionPreviews\DocumentPreviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The HTTP answer for «show this Word attachment»; one place so every endpoint that can show it answers the same way.
 * Access was ALREADY decided by the caller, for the attachment the bytes came from.
 *
 *   200  the PDF (inline, private, uncached)
 *   202  still being prepared: ask again after `retry_after` seconds (the first request queues the conversion)
 *   422  this document cannot be previewed (corrupt, password protected, unsafe, too big, too slow) + the download
 *   503  the server has no (or no isolated) converter, or is busy with too many conversions (+ Retry-After)
 */
final class DocumentPreviewResponse
{
    /**
     * @param  array{state:string, preview?:\App\Models\SubmissionDocumentPreview, code?:string, message?:string, retryable?:bool}  $result  from DocumentPreviewService::request()
     * @param  array<string,string>  $safeHeaders  the hardening headers every response of the endpoint carries
     */
    public static function make(DocumentPreviewService $service, array $result, string $downloadUrl, string $originalName, array $safeHeaders): StreamedResponse|JsonResponse
    {
        if ($result['state'] === 'ready') {
            $service->touchServed($result['preview']);

            return Storage::disk($service->disk())->response(
                $result['preview']->pdf_path,
                pathinfo($originalName, PATHINFO_FILENAME).'.pdf',
                $safeHeaders + ['Content-Type' => 'application/pdf', 'X-Preview-Source' => 'converted'],
                'inline',
            );
        }

        if ($result['state'] === 'preparing') {
            return response()->json([
                'success'     => true,
                'code'        => 'PREVIEW_PREPARING',
                'status'      => $result['preview']->status,
                'retry_after' => 2,
                'message'     => 'جارٍ تجهيز المعاينة…',
            ], 202, $safeHeaders + ['Retry-After' => '2']);
        }

        // 503 = a condition of the SERVER (no converter here, or too many conversions at once), not a verdict about the document
        $unavailable = in_array($result['code'], ['UNAVAILABLE', 'BUSY'], true);

        return response()->json([
            'success'      => false,
            'code'         => 'PREVIEW_FAILED',
            'reason'       => $result['code'],
            'message'      => $result['message'],
            'retryable'    => $result['retryable'],
            'download_url' => $downloadUrl,
        ], $unavailable ? 503 : 422, $unavailable ? $safeHeaders + ['Retry-After' => '30'] : $safeHeaders);
    }
}
