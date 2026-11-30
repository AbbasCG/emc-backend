<?php

namespace App\Exceptions;

use RuntimeException;

/** A refusal to activate an ambassador account, with a stable machine code for the screen and an HTTP status for the API. */
class AmbassadorActivationException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
