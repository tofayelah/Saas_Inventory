<?php

namespace App\Services;

class IdempotentOperationResult
{
    public function __construct(
        public readonly string $type,
        public readonly int $status,
        public readonly array $payload,
        public readonly ?string $referenceType = null,
        public readonly ?int $referenceId = null,
        public readonly ?int $journalEntryId = null,
    ) {}

    public static function redirect(
        string $redirectTo,
        string $successMessage,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $journalEntryId = null,
        array $extra = [],
        int $status = 302
    ): self {
        return new self(
            type: 'redirect',
            status: $status,
            payload: [
                'redirect_to' => $redirectTo,
                'flash_success' => $successMessage,
                'meta' => $extra,
            ],
            referenceType: $referenceType,
            referenceId: $referenceId,
            journalEntryId: $journalEntryId,
        );
    }

    public static function json(
        array $body,
        int $status = 200,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $journalEntryId = null
    ): self {
        return new self(
            type: 'json',
            status: $status,
            payload: $body,
            referenceType: $referenceType,
            referenceId: $referenceId,
            journalEntryId: $journalEntryId,
        );
    }
}
