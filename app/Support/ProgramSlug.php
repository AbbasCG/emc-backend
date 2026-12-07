<?php

namespace App\Support;

use App\Models\Course;
use App\Models\CourseSlugAlias;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The readable, name-based slug of a program (course or workshop): `/programs/التسويق-الرقمي`, `/programs/digital-marketing`.
 *
 *  - Arabic letters stay Arabic (never transliterated), Latin letters are lower-cased (accented Latin folded to ASCII), digits kept
 *    (Arabic-Indic digits become 0-9); diacritics and tatweel are dropped; every other run (spaces, punctuation, emoji, «») is ONE hyphen.
 *  - A slug that changes leaves the old one behind as an alias of the same course (Course model hook), so links already sent keep working.
 *  - A slug is free only when no OTHER course has it, live or soft-deleted, and no OTHER course owns it as an alias.
 */
final class ProgramSlug
{
    public const MAX_LENGTH = 80;

    public const FALLBACK = 'program';

    /** The slug a title produces (not yet checked for uniqueness). */
    public static function fromTitle(string $title): string
    {
        return self::normalize($title);
    }

    /** A slug an admin typed: the same normalization, so Arabic is accepted as Arabic. A pasted, percent-encoded slug is decoded first. */
    public static function normalizeInput(string $input): string
    {
        $input = trim($input);
        if (str_contains($input, '%')) {
            $decoded = rawurldecode($input);
            if (mb_check_encoding($decoded, 'UTF-8')) {
                $input = $decoded;
            }
        }

        return self::normalize($input);
    }

    /** Whether a title (or slug) carries Arabic letters. */
    public static function hasArabic(string $text): bool
    {
        return preg_match('/[\x{0621}-\x{064A}\x{0671}-\x{06D3}\x{06D5}\x{06FA}-\x{06FF}]/u', $text) === 1;
    }

    /** `$base`, or `$base-2`, `$base-3` ... the first one that is free for this course. */
    public static function unique(string $base, ?int $ignoreCourseId = null): string
    {
        $base = trim($base, '-');
        if ($base === '') {
            $base = self::FALLBACK;
        }

        $slug = $base;
        $n    = 2;
        while (self::isTaken($slug, $ignoreCourseId)) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }

    /** Whether another course uses this slug (as its slug, soft-deleted rows included, or as one of its aliases). */
    public static function isTaken(string $slug, ?int $ignoreCourseId = null): bool
    {
        $course = Course::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreCourseId, fn ($q) => $q->whereKeyNot($ignoreCourseId))
            ->exists();
        if ($course) {
            return true;
        }

        return self::aliasesReady() && CourseSlugAlias::query()
            ->where('slug', $slug)
            ->when($ignoreCourseId, fn ($q) => $q->where('course_id', '!=', $ignoreCourseId))
            ->exists();
    }

    /**
     * The course behind a slug from a link: its current slug first, else an old slug kept as an alias.
     *
     * @return array{0: Course, 1: bool}|null  the course, and whether it was reached through an alias
     */
    public static function resolve(string $slug, ?callable $scope = null): ?array
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }

        $query = fn () => tap(Course::query(), fn ($q) => $scope ? $scope($q) : null);

        $course = $query()->where('slug', $slug)->first();
        if ($course !== null) {
            return [$course, false];
        }

        if (! self::aliasesReady()) {
            return null;
        }
        $courseId = CourseSlugAlias::query()->where('slug', $slug)->value('course_id');
        if ($courseId === null) {
            return null;
        }
        $course = $query()->whereKey($courseId)->first();

        return $course !== null ? [$course, true] : null;
    }

    /** Whether the alias table exists (a deploy that has not migrated yet keeps working without aliases). */
    public static function aliasesReady(): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }

        return $ready = Schema::hasTable('course_slug_aliases');
    }

    // ── normalization ────────────────────────────────────────────────────────

    private static function normalize(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        }

        // diacritics (harakat, Quranic marks, superscript alef) and tatweel
        $text = (string) preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $text);
        // Arabic-Indic and Eastern Arabic-Indic digits
        $text = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        $out = '';
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $out .= self::mapChar($char);
        }

        // one hyphen per run of separators, none at the ends
        $out = trim((string) preg_replace('/-+/', '-', $out), '-');

        return self::cap($out);
    }

    /** One character: kept (Arabic letter, Latin letter lower-cased, digit), folded (accented Latin), or a separator. */
    private static function mapChar(string $char): string
    {
        if (preg_match('/^[a-z0-9]$/', $char)) {
            return $char;
        }
        if (preg_match('/^[A-Z]$/', $char)) {
            return strtolower($char);
        }
        if (self::hasArabic($char)) {
            return $char;
        }
        // Arabic presentation forms (ﻻ, ﺍ ...) are compatibility characters: their plain letters are kept
        if (preg_match('/^[\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]$/u', $char) && class_exists(\Normalizer::class)) {
            $plain = (string) \Normalizer::normalize($char, \Normalizer::FORM_KC);
            if ($plain !== $char && $plain !== '') {
                return implode('', array_map(fn ($c) => self::mapChar($c), preg_split('//u', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: []));
            }

            return '-';
        }
        // any other letter (é, ß, full-width Latin ...): its ASCII form, never applied to Arabic
        if (preg_match('/^\p{L}$/u', $char)) {
            $ascii = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($char)));

            return $ascii !== '' ? $ascii : '-';
        }
        if (preg_match('/^\p{Nd}$/u', $char)) {
            $ascii = (string) preg_replace('/[^0-9]/', '', Str::ascii($char));

            return $ascii !== '' ? $ascii : '-';
        }

        return '-';
    }

    /** At most MAX_LENGTH characters, cut at a hyphen when the cut would split a word. */
    private static function cap(string $slug): string
    {
        if (mb_strlen($slug) <= self::MAX_LENGTH) {
            return $slug;
        }

        $cut = mb_substr($slug, 0, self::MAX_LENGTH);
        if (mb_substr($slug, self::MAX_LENGTH, 1) !== '-') {
            $last = mb_strrpos($cut, '-');
            if ($last !== false && $last > 0) {
                $cut = mb_substr($cut, 0, $last);
            }
        }

        return trim($cut, '-');
    }
}
