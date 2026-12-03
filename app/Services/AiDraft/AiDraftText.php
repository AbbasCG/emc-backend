<?php

namespace App\Services\AiDraft;

/**
 * The ONE text sanitiser for this feature, used on what goes to the model (input) and on what comes back (output).
 */
final class AiDraftText
{
    /**
     * Invisible / steering characters: C0 + C1 controls (not \n, \t, \r), zero-width and directional marks (U+200B-200F), line/paragraph
     * separators and bidi embeddings/overrides (U+2028-202E), word joiner + invisible operators + bidi isolates (U+2060-206F), the Arabic
     * letter mark (U+061C), the BOM and the Unicode "tag" block (U+E0000-E007F, used to smuggle hidden instructions).
     */
    public const INVISIBLE = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{0080}-\x{009F}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{206F}\x{061C}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    public static function isValidUtf8(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8');
    }

    /** Strips the invisible characters, normalises line breaks and trims. Input must already be valid UTF-8. */
    public static function clean(string $value, bool $keepNewlines = true): string
    {
        $value = (string) preg_replace(self::INVISIBLE, '', $value);
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        if (! $keepNewlines) {
            $value = (string) preg_replace('/\s+/u', ' ', $value);
        }

        return trim($value);
    }

    /** Output is plain text: HTML-like tags are removed (repeatedly, so `<scr<b>ipt>` cannot rebuild one); a bare `a < b` is not a tag and stays. */
    public static function stripTags(string $value): string
    {
        for ($i = 0; $i < 5; $i++) {
            $next = (string) preg_replace('/<\/?[A-Za-z!?][^>]*>/u', '', $value);
            if ($next === $value) {
                break;
            }
            $value = $next;
        }

        return $value;
    }

    /** Input side: every angle bracket becomes its fullwidth look-alike, so the text can never open or close a wrapper tag. */
    public static function neutraliseAngles(string $value): string
    {
        return strtr($value, ['<' => '＜', '>' => '＞']);
    }
}
