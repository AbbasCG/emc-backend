<?php

namespace App\Services\AiDraft;

use Illuminate\Http\UploadedFile;

/**
 * The one image a draft request may carry, validated from its BYTES (never from the client-claimed name or MIME type):
 * a real raster image in an accepted format, within the size and pixel caps. Holds only what goes into the provider request.
 * The bytes are forwarded as-is (no server re-encode): the frontend's redaction re-encode is what strips EXIF/metadata.
 */
final class AiDraftImage
{
    private function __construct(
        public readonly string $mediaType,
        public readonly string $base64,
        public readonly int $bytes,
    ) {}

    /** Arabic reason (no values, no file name) when the upload is not acceptable, otherwise the image. */
    public static function fromUpload(UploadedFile $file): self|string
    {
        if (! $file->isValid()) {
            return 'تعذّر رفع الصورة. أعد المحاولة بصورة أصغر.';
        }

        $maxBytes = max(1, (int) config('ai_draft.limits.max_image_kb')) * 1024;
        $size = (int) $file->getSize();
        if ($size <= 0) {
            return 'الصورة فارغة.';
        }
        if ($size > $maxBytes) {
            return 'حجم الصورة أكبر من الحد المسموح (' . self::megabytes($maxBytes) . ' ميغابايت).';
        }

        $bytes = @file_get_contents($file->getRealPath());
        if ($bytes === false || $bytes === '') {
            return 'تعذّر قراءة الصورة.';
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        $accepted = (array) config('ai_draft.limits.accepted_mimes');
        if (! in_array($mime, $accepted, true)) {
            return 'نوع الصورة غير مدعوم. الأنواع المقبولة: JPEG وPNG وWebP وGIF.';
        }

        // getimagesizefromstring also proves the bytes decode as an image of that type (a renamed file with a fake header fails here).
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ($info['mime'] ?? '') !== $mime) {
            return 'الملف ليس صورة صالحة.';
        }

        $maxDim = max(1, (int) config('ai_draft.limits.max_image_dimension'));
        if ($info[0] < 1 || $info[1] < 1 || $info[0] > $maxDim || $info[1] > $maxDim) {
            return 'أبعاد الصورة خارج الحد المسموح (' . $maxDim . ' بكسل لكل بُعد).';
        }

        return new self($mime, base64_encode($bytes), $size);
    }

    private static function megabytes(int $bytes): string
    {
        $mb = $bytes / 1048576;

        return rtrim(rtrim(number_format($mb, 1, '.', ''), '0'), '.');
    }
}
