<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A refusal to activate, link or invite an ambassador account, with a stable machine code for the screen and an HTTP status for the API.
 * `$context` carries what the screen needs to show the case for REVIEW (for example the existing account that blocked an invitation).
 */
class AmbassadorActivationException extends RuntimeException
{
    /** @param array<string, mixed> $context */
    public function __construct(public readonly string $reason, string $message, public readonly int $httpStatus = 422, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
