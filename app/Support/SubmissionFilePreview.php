<?php

namespace App\Support;

/**
 * Which stored submission files may be shown INSIDE the page (instead of only downloaded), decided from the VERIFIED mime the
 * upload pipeline stored (or, for a legacy single file, from the canonical mime of its extension), never from the stored bytes.
 *
 *  - pdf   : application/pdf                                   -> the browser's own viewer
 *  - image : jpeg / png / webp (never SVG: it can hold script) -> <img>
 *  - text  : text/plain, text/csv                              -> served as inert text/plain, capped at TEXT_LIMIT bytes
 *
 *  - document: .docx only -> converted to a PDF on EMC's own server (LibreOffice headless, background job, private disk)
 *
 * Everything else (Excel, PowerPoint, legacy .doc, archives such as .zip / .rar / .7z, anything unknown) has NO preview: the
 * instructor downloads it. There is deliberately no third-party viewer: a student's work never leaves EMC.
 */
final class SubmissionFilePreview
{
    public const PDF = 'pdf';
    public const IMAGE = 'image';
    public const TEXT = 'text';

    /** A Word (.docx) document: shown as a PDF that EMC's own server converts in the background (DocumentPreviewService). */
    public const DOCUMENT = 'document';

    public const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** At most this many bytes of a text file are sent to the preview (the rest is a download). */
    public const TEXT_LIMIT = 262144;

    /**
     * Text from the upload pipeline arrives as UTF-8, UTF-16 (with its byte-order mark) or Windows-1256 (Arabic exported from Excel).
     * The preview always speaks UTF-8, so the bytes are converted instead of showing replacement characters.
     */
    public static function toUtf8(string $raw): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            return substr($raw, 3);
        }
        if (str_starts_with($raw, "\xFF\xFE")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($raw, "\xFE\xFF")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }
        // valid UTF-8 (a read cut in the middle of the last letter still counts: at most 3 trailing bytes may be a partial sequence)
        for ($cut = 0; $cut <= 3 && $cut < strlen($raw); $cut++) {
            $probe = $cut === 0 ? $raw : substr($raw, 0, -$cut);
            if (mb_check_encoding($probe, 'UTF-8')) {
                return $probe;
            }
        }

        // mbstring has no Windows-1256; iconv does. If it is unavailable or fails, show the bytes as they are rather than nothing.
        $converted = function_exists('iconv') ? @iconv('Windows-1256', 'UTF-8//IGNORE', $raw) : false;

        return $converted !== false ? $converted : mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
    }

    /** @return 'pdf'|'image'|'text'|'document'|null */
    public static function kindForMime(?string $mime): ?string
    {
        $mime = strtolower(trim((string) $mime));

        return match (true) {
            $mime === 'application/pdf' => self::PDF,
            $mime === self::DOCX_MIME => self::DOCUMENT,
            in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) => self::IMAGE,
            in_array($mime, ['text/plain', 'text/csv'], true) => self::TEXT,
            default => null,
        };
    }
}
