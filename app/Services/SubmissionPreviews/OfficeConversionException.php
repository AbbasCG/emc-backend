<?php

namespace App\Services\SubmissionPreviews;

use RuntimeException;

/** A document could not be turned into a PDF. `$code` is one of {@see DocumentPreviewService::FAILURES}. */
final class OfficeConversionException extends RuntimeException
{
    public function __construct(public readonly string $failureCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $failureCode);
    }
}
