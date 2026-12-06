<?php

namespace App\Exceptions;

use RuntimeException;

class IdempotencyConflictException extends RuntimeException
{
    public function __construct(
        string $message = 'Idempotency conflict: key already used with a different payload or currently in progress.',
        public readonly string $errorCode = 'idempotency_conflict',
        public readonly ?string $operationType = null,
    ) {
        parent::__construct($message);
    }
}
