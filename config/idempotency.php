<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Financial Request Idempotency Rollout Mode
    |--------------------------------------------------------------------------
    |
    | Supported modes:
    | - "hybrid": Backward-compatible rollout. Enforces full idempotency for
    |   requests providing Idempotency-Key / _idempotency_key, rejects malformed
    |   keys with HTTP 422, and allows unkeyed legacy callers with a deprecation
    |   warning header (X-Idempotency-Mode: legacy-optional).
    | - "strict": Requires a valid idempotency key on all protected financial
    |   POST operations, rejecting missing keys with HTTP 422.
    |
    */
    'mode' => env('FINANCIAL_IDEMPOTENCY_MODE', 'hybrid'),

    /*
    |--------------------------------------------------------------------------
    | Key Validation Pattern & Concurrency Lock Settings
    |--------------------------------------------------------------------------
    */
    'key_pattern' => '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/',

    'lock_ttl_seconds' => (int) env('FINANCIAL_IDEMPOTENCY_LOCK_TTL', 30),

    'wait_timeout_ms' => (int) env('FINANCIAL_IDEMPOTENCY_WAIT_MS', 2500),

    'wait_interval_us' => 50000,
];
