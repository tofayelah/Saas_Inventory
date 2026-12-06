<?php

namespace App\Exceptions;

use RuntimeException;

class InvalidIdempotencyKeyException extends RuntimeException
{
    public function __construct(
        string $message = 'Invalid or missing idempotency key.',
        public readonly string $reason = 'invalid_idempotency_key',
    ) {
        parent::__construct($message);
    }
}
