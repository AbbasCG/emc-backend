<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A refusal of the program journey (join, attendance) with a stable machine `code`, the Arabic text in `message`, and the HTTP status.
 * Rendered as {success:false, code, message, ...extra}; clients show `message` as it is and branch on `code`.
 */
class ProgramJourneyException extends RuntimeException
{
    /** @param array<string, mixed> $extra  additional top-level keys of the JSON body (e.g. opens_at, invalid_user_ids) */
    public function __construct(
        public readonly string $errorCode,
        public readonly string $messageAr,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct("{$errorCode}: {$messageAr}");
    }

    public function render(): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $this->errorCode, 'message' => $this->messageAr] + $this->extra, $this->status);
    }
}
