<?php

namespace App\Support;

/**
 * What «published» means for the program journey.
 *
 * `courses.status` holds `published` for programs published through the admin console and `active` for the same thing through the
 * legacy route (CourseController accepts active|published|draft|archived, and the public catalogue lists both). The journey used to
 * compare against the literal `published`, so a program that was public in the catalogue answered 404 on its share page, never got its
 * schedule mail and never reached the evaluation. «Ended» is not a status: it is computed (CourseComputedStatus) from a published
 * course whose last meeting is over, and an ended program stays published.
 */
final class ProgramPublication
{
    /** @var list<string> */
    public const PUBLISHED_STATUSES = ['published', 'active'];

    public static function isPublished(?string $status): bool
    {
        return $status !== null && in_array(strtolower(trim($status)), self::PUBLISHED_STATUSES, true);
    }
}
