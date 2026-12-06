<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A wall-clock time that cannot be turned into ONE instant in the booking timezone (Europe/Amsterdam): it does not exist (the hour
 * skipped when clocks go forward) or it happens twice (the hour repeated when clocks go back). The message is Arabic and fit to show.
 * Controllers turn it into a 422 on the field that carried the time.
 */
class ScheduleTimeException extends RuntimeException
{
    public const NONEXISTENT = 'nonexistent';
    public const AMBIGUOUS   = 'ambiguous';

    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }

    public static function nonexistent(): self
    {
        return new self(self::NONEXISTENT, 'هذا الوقت غير موجود بتوقيت هولندا يوم التحوّل إلى التوقيت الصيفي، اختر وقتًا آخر');
    }

    public static function ambiguous(): self
    {
        return new self(self::AMBIGUOUS, 'هذا الوقت يتكرر مرتين بتوقيت هولندا يوم التحوّل إلى التوقيت الشتوي، اختر وقتًا آخر');
    }
}
