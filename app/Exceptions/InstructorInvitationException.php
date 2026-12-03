<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A refusal to invite, resend, cancel or complete an instructor invitation, with a stable machine `code` for the screen and an HTTP status
 * for the API. `$context` carries what the screen needs to show the case (the existing instructor, the invitation panel under review...).
 */
class InstructorInvitationException extends RuntimeException
{
    /** @param array<string, mixed> $context */
    public function __construct(public readonly string $reason, string $message, public readonly int $httpStatus = 422, public array $context = [])
    {
        parent::__construct($message);
    }
}
