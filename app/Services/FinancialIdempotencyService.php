<?php

namespace App\Services;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InvalidIdempotencyKeyException;
use App\Models\FinancialIdempotencyKey;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class FinancialIdempotencyService
{
    /**
     * Extract and validate an idempotency key from header or request body.
     *
     * Throws InvalidIdempotencyKeyException (HTTP 422) for malformed keys,
     * conflicting header/body keys, or missing keys when strict mode is enabled.
     */
    public function resolveKey(Request $request): ?string
    {
        $headerHas = $request->headers->has('Idempotency-Key');
        $headerRaw = $headerHas ? (string) $request->header('Idempotency-Key') : null;
        $headerVal = $headerHas ? trim($headerRaw) : null;

        $inputAll = $request->all();
        $hasUnderscoreField = array_key_exists('_idempotency_key', $inputAll);
        $hasPlainField = array_key_exists('idempotency_key', $inputAll);
        $bodyHas = $hasUnderscoreField || $hasPlainField;

        $bodyRaw = $hasUnderscoreField ? $inputAll['_idempotency_key'] : ($hasPlainField ? $inputAll['idempotency_key'] : null);
        if ($bodyHas && !is_scalar($bodyRaw)) {
            throw new InvalidIdempotencyKeyException(
                'Malformed idempotency key: key must be a string.',
                'malformed_idempotency_key'
            );
        }
        $bodyVal = $bodyHas ? trim((string) $bodyRaw) : null;

        if ($headerHas && $headerVal === '') {
            throw new InvalidIdempotencyKeyException(
                'Malformed Idempotency-Key header: value cannot be empty.',
                'malformed_idempotency_key'
            );
        }

        if ($bodyHas && $bodyVal === '') {
            throw new InvalidIdempotencyKeyException(
                'Malformed idempotency key field: value cannot be empty.',
                'malformed_idempotency_key'
            );
        }

        if ($headerVal !== null && $bodyVal !== null && $headerVal !== $bodyVal) {
            throw new InvalidIdempotencyKeyException(
                'Conflicting idempotency keys provided in Idempotency-Key header and request body.',
                'conflicting_idempotency_keys'
            );
        }

        $key = $headerVal ?? $bodyVal;

        if ($key === null) {
            if (config('idempotency.mode', 'hybrid') === 'strict') {
                throw new InvalidIdempotencyKeyException(
                    'Idempotency key is required for this financial operation.',
                    'missing_idempotency_key'
                );
            }

            return null;
        }

        $pattern = (string) config('idempotency.key_pattern', '/^[A-Za-z0-9][A-Za-z0-9._:-]{7,127}$/');
        if (!preg_match($pattern, $key)) {
            throw new InvalidIdempotencyKeyException(
                'Malformed idempotency key. Expected 8-128 characters matching [A-Za-z0-9._:-] starting with an alphanumeric character.',
                'malformed_idempotency_key'
            );
        }

        return $key;
    }

    /**
     * Compute deterministic SHA-256 hash of normalized operation + payload.
     */
    public function computePayloadHash(Request $request, int $teamId, string $operationType): string
    {
        $attrKey = "_idempotency_hash_{$teamId}_{$operationType}";
        if ($request->attributes->has($attrKey)) {
            return (string) $request->attributes->get($attrKey);
        }

        $routeParams = [];
        foreach ($request->route()?->parameters() ?? [] as $k => $v) {
            if ($v instanceof \Illuminate\Database\Eloquent\Model) {
                $routeParams[$k] = $v->getKey();
            } elseif (is_scalar($v) || $v === null) {
                $routeParams[$k] = $v;
            }
        }
        ksort($routeParams);

        $payload = $request->all();
        unset($payload['_token'], $payload['_method'], $payload['_idempotency_key'], $payload['idempotency_key']);

        $normalized = $this->normalizeValue($payload);

        $canonical = [
            'team_id' => $teamId,
            'operation' => $operationType,
            'method' => strtoupper($request->method()),
            'path' => trim($request->path(), '/'),
            'route' => $routeParams,
            'payload' => $normalized,
        ];

        $hash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        $request->attributes->set($attrKey, $hash);

        return $hash;
    }

    /**
     * Perform pre-validation idempotency check (validates key, replays completed, blocks payload conflicts).
     */
    public function precheck(Request $request, string $operationType, int $teamId): ?HttpResponse
    {
        $key = $this->resolveKey($request);
        if ($key === null) {
            return null;
        }

        $requestHash = $this->computePayloadHash($request, $teamId, $operationType);

        $existing = FinancialIdempotencyKey::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('operation_type', $operationType)
            ->where('idempotency_key', $key)
            ->first();

        if (!$existing) {
            return null;
        }

        return $this->evaluateExistingRecord($existing, $requestHash, $key, $operationType);
    }

    /**
     * Execute a financial operation atomically with tenant-scoped idempotency protection.
     *
     * @param callable(): IdempotentOperationResult $callback
     */
    public function execute(
        Request $request,
        string $operationType,
        int $teamId,
        ?int $actorId,
        callable $callback
    ): HttpResponse {
        $key = $this->resolveKey($request);

        if ($key === null) {
            try {
                Log::warning('IDEMPOTENCY_LEGACY_UNKEYED: Unkeyed legacy financial request executed in hybrid mode', [
                    'team_id' => $teamId,
                    'actor_id' => $actorId,
                    'operation_type' => $operationType,
                    'route_name' => $request->route()?->getName(),
                    'method' => strtoupper($request->method()),
                    'path' => '/' . ltrim($request->path(), '/'),
                    'correlation_id' => $request->header('X-Request-Id') ?: (string) Str::uuid(),
                    'ip_address' => $request->ip(),
                ]);
            } catch (\Throwable) {
                // Telemetry failure never blocks financial transaction
            }

            /** @var IdempotentOperationResult $result */
            $result = DB::transaction(fn () => $callback());
            $response = $this->toHttpResponse($result);
            $response->headers->set('X-Idempotency-Mode', 'legacy-optional');
            return $response;
        }

        $requestHash = $this->computePayloadHash($request, $teamId, $operationType);

        $fastExisting = FinancialIdempotencyKey::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('operation_type', $operationType)
            ->where('idempotency_key', $key)
            ->first();

        if ($fastExisting) {
            $replay = $this->evaluateExistingRecord($fastExisting, $requestHash, $key, $operationType);
            if ($replay !== null) {
                return $replay;
            }
        }

        $lockTtl = max(5, (int) config('idempotency.lock_ttl_seconds', 30));
        $callbackEntered = false;

        try {
            $outcome = DB::transaction(function () use ($teamId, $actorId, $operationType, $key, $requestHash, $lockTtl, $fastExisting, $callback, &$callbackEntered) {
                $record = null;

                if (!$fastExisting) {
                    $record = $this->insertProcessingRecord($teamId, $actorId, $operationType, $key, $requestHash, $lockTtl);
                    if (!$record) {
                        return ['race' => true];
                    }
                } else {
                    $locked = FinancialIdempotencyKey::withoutGlobalScopes()
                        ->where('team_id', $teamId)
                        ->where('operation_type', $operationType)
                        ->where('idempotency_key', $key)
                        ->lockForUpdate()
                        ->first();

                    if ($locked) {
                        if ($locked->status === FinancialIdempotencyKey::STATUS_COMPLETED) {
                            if (!hash_equals((string) $locked->request_hash, $requestHash)) {
                                throw new IdempotencyConflictException(
                                    'Idempotency conflict: this idempotency key was already completed with a different request payload.',
                                    'idempotency_payload_mismatch',
                                    $operationType
                                );
                            }

                            return ['replayed' => true, 'record' => $locked];
                        }

                        if ($locked->status === FinancialIdempotencyKey::STATUS_PROCESSING && $locked->locked_until && $locked->locked_until->isFuture()) {
                            throw new IdempotencyConflictException(
                                'A financial request with this idempotency key is currently in progress. Please retry shortly.',
                                'idempotency_in_progress',
                                $operationType
                            );
                        }

                        if (!hash_equals((string) $locked->request_hash, $requestHash)) {
                            throw new IdempotencyConflictException(
                                'Idempotency conflict: this idempotency key cannot be reused with a different request payload.',
                                'idempotency_payload_mismatch',
                                $operationType
                            );
                        }

                        $locked->forceFill([
                            'actor_id' => $actorId,
                            'status' => FinancialIdempotencyKey::STATUS_PROCESSING,
                            'error_message' => null,
                            'locked_until' => now()->addSeconds($lockTtl),
                            'completed_at' => null,
                        ])->save();
                        $record = $locked;
                    } else {
                        $record = $this->insertProcessingRecord($teamId, $actorId, $operationType, $key, $requestHash, $lockTtl);
                        if (!$record) {
                            return ['race' => true];
                        }
                    }
                }

                $callbackEntered = true;

                /** @var IdempotentOperationResult $result */
                $result = $callback();

                $record->forceFill([
                    'status' => FinancialIdempotencyKey::STATUS_COMPLETED,
                    'response_status' => $result->status,
                    'response_type' => $result->type,
                    'response_payload' => $result->payload,
                    'reference_type' => $result->referenceType,
                    'reference_id' => $result->referenceId,
                    'journal_entry_id' => $result->journalEntryId,
                    'error_message' => null,
                    'locked_until' => null,
                    'completed_at' => now(),
                ])->save();

                return ['replayed' => false, 'result' => $result, 'record' => $record];
            });
        } catch (IdempotencyConflictException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if (!$callbackEntered && $this->isConcurrencyRaceOrUnique($e)) {
                $outcome = ['race' => true];
            } else {
                $this->recordFailureOutsideTransaction($teamId, $actorId, $operationType, $key, $requestHash, $e);
                throw $e;
            }
        }

        if (!empty($outcome['race'])) {
            $winner = $this->waitForCompletedOrTerminal($teamId, $operationType, $key);
            if ($winner) {
                $replay = $this->evaluateExistingRecord($winner, $requestHash, $key, $operationType, allowFailedNull: false);
                if ($replay !== null) {
                    return $replay;
                }
            }

            throw new IdempotencyConflictException(
                'Concurrent duplicate request detected; original transaction did not complete cleanly. Please retry.',
                'idempotency_concurrent_conflict',
                $operationType
            );
        }

        if (!empty($outcome['replayed']) && $outcome['record'] instanceof FinancialIdempotencyKey) {
            return $this->buildReplayResponse($outcome['record'], $key);
        }

        /** @var IdempotentOperationResult $result */
        $result = $outcome['result'];
        $response = $this->toHttpResponse($result);
        $response->headers->set('X-Idempotency-Key', $key);
        $response->headers->set('X-Idempotency-Replayed', 'false');
        if ($result->referenceType) {
            $response->headers->set('X-Idempotency-Reference-Type', $result->referenceType);
        }
        if ($result->referenceId !== null) {
            $response->headers->set('X-Idempotency-Reference-Id', (string) $result->referenceId);
        }

        return $response;
    }

    protected function evaluateExistingRecord(
        FinancialIdempotencyKey $record,
        string $requestHash,
        string $key,
        string $operationType,
        bool $allowFailedNull = true
    ): ?HttpResponse {
        if ($record->status === FinancialIdempotencyKey::STATUS_PROCESSING) {
            if ($record->locked_until && $record->locked_until->isFuture()) {
                $awaited = $this->waitForCompletedOrTerminal($record->team_id, $operationType, $key);
                if ($awaited && $awaited->status !== FinancialIdempotencyKey::STATUS_PROCESSING) {
                    $record = $awaited;
                } else {
                    throw new IdempotencyConflictException(
                        'A financial request with this idempotency key is currently processing. Please retry shortly.',
                        'idempotency_in_progress',
                        $operationType
                    );
                }
            } else {
                return null;
            }
        }

        if ($record->status === FinancialIdempotencyKey::STATUS_COMPLETED) {
            if (!hash_equals((string) $record->request_hash, $requestHash)) {
                throw new IdempotencyConflictException(
                    'Idempotency conflict: key already used with a different request payload.',
                    'idempotency_payload_mismatch',
                    $operationType
                );
            }

            return $this->buildReplayResponse($record, $key);
        }

        if ($record->status === FinancialIdempotencyKey::STATUS_FAILED) {
            if (!hash_equals((string) $record->request_hash, $requestHash)) {
                throw new IdempotencyConflictException(
                    'Idempotency conflict: previously failed key cannot be reused with a different request payload.',
                    'idempotency_payload_mismatch',
                    $operationType
                );
            }

            return $allowFailedNull ? null : null;
        }

        return null;
    }

    protected function waitForCompletedOrTerminal(int $teamId, string $operationType, string $key): ?FinancialIdempotencyKey
    {
        $maxWaitMs = max(0, (int) config('idempotency.wait_timeout_ms', 2500));
        $intervalUs = max(10000, (int) config('idempotency.wait_interval_us', 50000));
        $deadline = microtime(true) + ($maxWaitMs / 1000);

        do {
            $row = FinancialIdempotencyKey::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('operation_type', $operationType)
                ->where('idempotency_key', $key)
                ->first();

            if ($row && $row->status !== FinancialIdempotencyKey::STATUS_PROCESSING) {
                return $row;
            }

            if (microtime(true) >= $deadline) {
                return $row;
            }

            usleep($intervalUs);
        } while (true);
    }

    protected function buildReplayResponse(FinancialIdempotencyKey $record, string $key): HttpResponse
    {
        $payload = $record->response_payload ?? [];
        $status = $record->response_status ?: ($record->response_type === 'json' ? 200 : 302);

        if ($record->response_type === 'json') {
            $response = response()->json($payload, $status);
        } else {
            $redirectTo = $payload['redirect_to'] ?? url()->previous();
            $redirect = redirect()->to($redirectTo);
            if (!empty($payload['flash_success'])) {
                $redirect->with('success', $payload['flash_success']);
            }
            $response = $redirect;
        }

        $response->headers->set('X-Idempotency-Key', $key);
        $response->headers->set('X-Idempotency-Replayed', 'true');
        if ($record->reference_type) {
            $response->headers->set('X-Idempotency-Reference-Type', $record->reference_type);
        }
        if ($record->reference_id !== null) {
            $response->headers->set('X-Idempotency-Reference-Id', (string) $record->reference_id);
        }

        return $response;
    }

    protected function toHttpResponse(IdempotentOperationResult $result): HttpResponse
    {
        if ($result->type === 'json') {
            return response()->json($result->payload, $result->status);
        }

        $redirectTo = $result->payload['redirect_to'] ?? url()->previous();
        $redirect = redirect()->to($redirectTo);
        if (!empty($result->payload['flash_success'])) {
            $redirect->with('success', $result->payload['flash_success']);
        }

        return $redirect;
    }

    protected function recordFailureOutsideTransaction(
        int $teamId,
        ?int $actorId,
        string $operationType,
        string $key,
        string $requestHash,
        \Throwable $e
    ): void {
        try {
            $now = now();
            $existing = DB::table('financial_idempotency_keys')
                ->where('team_id', $teamId)
                ->where('operation_type', $operationType)
                ->where('idempotency_key', $key)
                ->first();

            if ($existing && $existing->status === FinancialIdempotencyKey::STATUS_COMPLETED) {
                return;
            }

            $msg = Str::limit($e->getMessage(), 490);
            if ($existing) {
                DB::table('financial_idempotency_keys')
                    ->where('id', $existing->id)
                    ->where('status', '!=', FinancialIdempotencyKey::STATUS_COMPLETED)
                    ->update([
                        'status' => FinancialIdempotencyKey::STATUS_FAILED,
                        'error_message' => $msg,
                        'locked_until' => null,
                        'completed_at' => $now,
                        'updated_at' => $now,
                    ]);
            } else {
                DB::table('financial_idempotency_keys')->insert([
                    'team_id' => $teamId,
                    'actor_id' => $actorId,
                    'operation_type' => $operationType,
                    'idempotency_key' => $key,
                    'request_hash' => $requestHash,
                    'status' => FinancialIdempotencyKey::STATUS_FAILED,
                    'error_message' => $msg,
                    'locked_until' => null,
                    'completed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        } catch (\Throwable) {
            // Never suppress the original business/domain exception
        }
    }

    protected function normalizeValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->normalizeValue($item), $value);
        }

        ksort($value);
        $sorted = [];
        foreach ($value as $k => $v) {
            $sorted[$k] = $this->normalizeValue($v);
        }

        return $sorted;
    }

    /**
     * Insert a fresh processing row inside a nested savepoint so unique/deadlock races never poison an outer transaction.
     */
    protected function insertProcessingRecord(
        int $teamId,
        ?int $actorId,
        string $operationType,
        string $key,
        string $requestHash,
        int $lockTtl
    ): ?FinancialIdempotencyKey {
        try {
            return DB::transaction(function () use ($teamId, $actorId, $operationType, $key, $requestHash, $lockTtl) {
                $model = new FinancialIdempotencyKey([
                    'actor_id' => $actorId,
                    'operation_type' => $operationType,
                    'idempotency_key' => $key,
                    'request_hash' => $requestHash,
                    'status' => FinancialIdempotencyKey::STATUS_PROCESSING,
                    'locked_until' => now()->addSeconds($lockTtl),
                ]);
                $model->team_id = $teamId;
                $model->save();

                return $model;
            });
        } catch (\Throwable $e) {
            if ($this->isConcurrencyRaceOrUnique($e)) {
                return null;
            }
            throw $e;
        }
    }

    protected function isConcurrencyRaceOrUnique(\Throwable $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return true;
        }

        if ($e instanceof QueryException) {
            $sqlState = $e->errorInfo[0] ?? $e->getCode();
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if (
                $sqlState === '23505'
                || $sqlState === '40001'
                || $driverCode === 1062
                || $driverCode === 19
                || $driverCode === 1213
                || $driverCode === 1205
                || str_contains(strtolower($e->getMessage()), 'unique constraint')
                || str_contains(strtolower($e->getMessage()), 'deadlock')
            ) {
                return true;
            }
        }

        return false;
    }
}
