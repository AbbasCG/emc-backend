<?php

namespace App\Http\Controllers;

use App\Models\AssignmentSubmission;
use App\Models\AssignmentSubmissionFile;
use App\Services\AssignmentUploads\AssignmentSubmissionFileService;
use App\Services\SubmissionPreviews\DocumentPreviewService;
use App\Support\DocumentPreviewResponse;
use App\Support\SubmissionAccess;
use App\Support\SubmissionFilePreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubmissionFileDownloadController extends Controller
{
    private const SAFE_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control'          => 'private, no-store',
    ];

    /**
     * GET /api/submissions/{submission}/files/{file}/download
     *
     * Same access rule as /submissions/{id}/download (SubmissionAccess): the submitting student, the instructor of
     * that submission's course, admin / super_admin. Authorization is decided BEFORE the file id is looked up, so a
     * caller without access learns nothing about which file ids exist; the file must belong to THIS submission, so a
     * valid id from another submission is a 404, never a cross-submission read (no IDOR).
     *
     * The response is always an attachment (never rendered inline), is `nosniff`, and anything that is not an image or
     * a PDF is sent as application/octet-stream so a browser can never interpret a stored file as active content.
     */
    public function download(Request $request, AssignmentSubmission $submission, string $file): StreamedResponse|JsonResponse
    {
        if (! SubmissionAccess::canAccess($request->user(), $submission)) {
            return response()->json(['success' => false, 'message' => 'غير مصرح لك بالوصول إلى هذا الملف.'], 403, self::SAFE_HEADERS);
        }

        $row = ctype_digit($file)
            ? AssignmentSubmissionFile::query()->where('submission_id', $submission->id)->whereKey((int) $file)->first()
            : null;

        $service = app(AssignmentSubmissionFileService::class);
        $disk = $service->disk();

        if (! $row || str_contains($row->stored_path, '..') || ! Storage::disk($disk)->exists($row->stored_path)) {
            return response()->json(['success' => false, 'message' => 'الملف غير موجود.'], 404, self::SAFE_HEADERS);
        }

        $inlineSafe = (str_starts_with($row->mime, 'image/') && ! str_contains($row->mime, 'svg')) || $row->mime === 'application/pdf';

        return Storage::disk($disk)->download($row->stored_path, $row->original_name, [
            'Content-Type' => $inlineSafe ? $row->mime : 'application/octet-stream',
        ] + self::SAFE_HEADERS);
    }

    /**
     * GET /api/submissions/{submission}/files/{file}/preview
     *
     * The same access rule and the same file lookup as the download above (authorization first, the file must belong to THIS
     * submission), but for showing a file INSIDE the page: inline, only for the types in App\Support\SubmissionFilePreview
     * (PDF, jpeg / png / webp, plain text / csv up to TEXT_LIMIT bytes, and Word .docx as a PDF converted on this server in a
     * background job: 202 while it is prepared). Any other type is a 415 with an Arabic message and a pointer to the
     * download; nothing is sent to an outside service. Every response is `nosniff`, private and uncached; images and text
     * also carry a locked-down CSP.
     */
    public function preview(Request $request, AssignmentSubmission $submission, string $file): StreamedResponse|Response|JsonResponse
    {
        if (! SubmissionAccess::canAccess($request->user(), $submission)) {
            return response()->json(['success' => false, 'message' => 'غير مصرح لك بالوصول إلى هذا الملف.'], 403, self::SAFE_HEADERS);
        }

        $row = ctype_digit($file)
            ? AssignmentSubmissionFile::query()->where('submission_id', $submission->id)->whereKey((int) $file)->first()
            : null;

        $disk = app(AssignmentSubmissionFileService::class)->disk();

        if (! $row || str_contains($row->stored_path, '..') || ! Storage::disk($disk)->exists($row->stored_path)) {
            return response()->json(['success' => false, 'message' => 'الملف غير موجود.'], 404, self::SAFE_HEADERS);
        }

        $kind = SubmissionFilePreview::kindForMime($row->mime);

        if ($kind === null) {
            return response()->json([
                'success'      => false,
                'code'         => 'PREVIEW_UNSUPPORTED',
                'message'      => 'المعاينة غير متاحة لهذا النوع من الملفات. يمكنك تنزيله.',
                'download_url' => route('submissions.files.download', ['submission' => $submission->id, 'file' => $row->id]),
            ], 415, self::SAFE_HEADERS);
        }

        if ($kind === SubmissionFilePreview::DOCUMENT) {
            return $this->documentPreview($request, $submission, $row, $disk);
        }

        $headers = self::SAFE_HEADERS;

        if ($kind === SubmissionFilePreview::TEXT) {
            $stream = Storage::disk($disk)->readStream($row->stored_path);
            $raw = is_resource($stream) ? (string) stream_get_contents($stream, SubmissionFilePreview::TEXT_LIMIT + 4) : '';
            if (is_resource($stream)) {
                fclose($stream);
            }
            $truncated = strlen($raw) > SubmissionFilePreview::TEXT_LIMIT;
            // The upload check accepts UTF-8, UTF-16 and Windows-1256 text: whatever it is, the instructor reads it as UTF-8.
            $text = SubmissionFilePreview::toUtf8($raw);
            // cut on a character boundary, never in the middle of a multi-byte (Arabic) letter
            if (strlen($text) > SubmissionFilePreview::TEXT_LIMIT) {
                $text = mb_strcut($text, 0, SubmissionFilePreview::TEXT_LIMIT, 'UTF-8');
            }

            return response($text, 200, $headers + [
                'Content-Type'            => 'text/plain; charset=UTF-8',
                'Content-Disposition'     => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $row->original_name, str_replace(['%', '\\', '/'], '', Str::ascii($row->original_name)) ?: 'preview.txt'),
                'Content-Security-Policy' => "default-src 'none'; sandbox",
                'X-Preview-Truncated'     => $truncated ? '1' : '0',
            ]);
        }

        $headers['Content-Type'] = $row->mime;
        if ($kind === SubmissionFilePreview::IMAGE) {
            $headers['Content-Security-Policy'] = "default-src 'none'; sandbox";
        }

        return Storage::disk($disk)->response($row->stored_path, $row->original_name, $headers, 'inline');
    }

    /**
     * A Word attachment, shown as a PDF made by EMC's own server (see DocumentPreviewResponse for the answers). Access was
     * already decided above, by the SAME rule as the download; the PDF is looked up by the attachment's CONTENT, so a
     * replaced attachment can never be given the old one.
     */
    private function documentPreview(Request $request, AssignmentSubmission $submission, AssignmentSubmissionFile $row, string $sourceDisk): StreamedResponse|JsonResponse
    {
        $service = app(DocumentPreviewService::class);
        $result = $service->request($sourceDisk, $row->stored_path, (string) $row->sha256, (int) $row->size_bytes, DocumentPreviewService::mayStartFor($request->user(), $submission));

        return DocumentPreviewResponse::make(
            $service,
            $result,
            route('submissions.files.download', ['submission' => $submission->id, 'file' => $row->id]),
            $row->original_name,
            self::SAFE_HEADERS,
        );
    }
}
