<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

final class DeferredSubmissionStore
{
    private readonly string $table;

    public function __construct(
        private readonly ConnectionResolverInterface $db,
        string $table = 'form_deferred_submissions',
    ) {
        $this->table = $table !== '' ? $table : 'form_deferred_submissions';
    }

    public function tableName(): string
    {
        return $this->table;
    }

    public static function computeIdempotencyHash(
        int|string|null $tenantId,
        string $formKey,
        string $idempotencyKey,
    ): string {
        $tenantPart = $tenantId !== null ? (string) $tenantId : '';

        return hash('sha256', json_encode([$tenantPart, $formKey, $idempotencyKey], JSON_THROW_ON_ERROR));
    }

    public static function encryptionContext(
        int|string|null $tenantId,
        string $formKey,
        string $submissionId,
    ): string {
        $tenantPart = $tenantId !== null ? (string) $tenantId : '';

        return "deferred:{$tenantPart}:{$formKey}:{$submissionId}";
    }

    /**
     * Insert a new encrypted deferred submission row or return the existing row for the same idempotency hash.
     *
     * @param  array<string, mixed>  $envelope
     * @return array{row: object, created: bool}
     */
    public function createOrFind(
        int|string|null $tenantId,
        string $formKey,
        string $formClass,
        int $formVersion,
        string $ownerKey,
        ?string $actorType,
        ?string $actorId,
        ?string $subjectType,
        int|string|null $subjectId,
        ?string $actionName,
        string $idempotencyKey,
        string $status,
        ?string $queueConnection,
        ?string $queueName,
        ?CarbonImmutable $scheduledFor,
        int $maxAttempts,
        array $envelope,
    ): array {
        $idempotencyHash = self::computeIdempotencyHash($tenantId, $formKey, $idempotencyKey);
        $connection = $this->connection();

        $existing = $connection->table($this->table)
            ->where('idempotency_hash', $idempotencyHash)
            ->first();

        if ($existing !== null) {
            return [
                'row' => $existing,
                'created' => false,
            ];
        }

        $submissionId = Str::orderedUuid()->toString();
        $tenantIdString = $tenantId !== null ? (string) $tenantId : null;
        $subjectIdString = $subjectId !== null ? (string) $subjectId : null;
        $context = self::encryptionContext($tenantIdString, $formKey, $submissionId);
        $encryptedPayload = Crypt::encryptString(json_encode([
            '__fb_ctx' => $context,
            ...$envelope,
        ], JSON_THROW_ON_ERROR));

        $now = CarbonImmutable::now('UTC');
        $scheduledUtc = $scheduledFor?->setTimezone('UTC')->toDateTimeString();

        $insertRow = [
            'id' => $submissionId,
            'tenant_id' => $tenantIdString,
            'form_key' => $formKey,
            'form_class' => $formClass,
            'form_version' => $formVersion,
            'owner_key' => $ownerKey,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectIdString,
            'action_name' => $actionName,
            'idempotency_key' => $idempotencyKey,
            'idempotency_hash' => $idempotencyHash,
            'status' => $status,
            'queue_connection' => $queueConnection,
            'queue_name' => $queueName,
            'scheduled_for' => $scheduledUtc,
            'attempts' => 0,
            'max_attempts' => max(1, $maxAttempts),
            'payload' => $encryptedPayload,
            'result' => null,
            'error_message' => null,
            'started_at' => null,
            'completed_at' => null,
            'failed_at' => null,
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
        ];

        try {
            $connection->table($this->table)->insert($insertRow);
        } catch (QueryException $exception) {
            if (! $this->isUniqueConstraintViolation($exception)) {
                throw $exception;
            }

            $colliding = $connection->table($this->table)
                ->where('idempotency_hash', $idempotencyHash)
                ->first();

            if ($colliding !== null) {
                return [
                    'row' => $colliding,
                    'created' => false,
                ];
            }

            throw $exception;
        }

        $inserted = $connection->table($this->table)
            ->where('id', $submissionId)
            ->first();

        return [
            'row' => $inserted ?? (object) $insertRow,
            'created' => true,
        ];
    }

    public function findByIdAndTenant(string $submissionId, int|string|null $tenantId): ?object
    {
        if (! Str::isUuid($submissionId)) {
            return null;
        }

        return $this->applyTenantScope($this->connection()->table($this->table), $tenantId)
            ->where('id', $submissionId)
            ->first();
    }

    public function findScoped(
        string $submissionId,
        int|string|null $tenantId,
        string $formKey,
        string $ownerKey,
    ): ?object {
        if (! Str::isUuid($submissionId)) {
            return null;
        }

        return $this->applyTenantScope($this->connection()->table($this->table), $tenantId)
            ->where('id', $submissionId)
            ->where('form_key', $formKey)
            ->where('owner_key', $ownerKey)
            ->first();
    }

    /**
     * Atomically claim a queued or scheduled submission for processing and increment attempts.
     */
    public function claimForProcessing(string $submissionId, int|string|null $tenantId): bool
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $connection = $this->connection();

        $affected = $this->applyTenantScope($connection->table($this->table), $tenantId)
            ->where('id', $submissionId)
            ->whereIn('status', ['queued', 'scheduled'])
            ->update([
                'status' => 'processing',
                'attempts' => $connection->raw('attempts + 1'),
                'started_at' => $now,
                'updated_at' => $now,
            ]);

        return $affected === 1;
    }

    /**
     * @param  array{message: string|null, receipt: array<string, mixed>|null, redirect: string|null}  $result
     */
    public function markCompleted(string $submissionId, int|string|null $tenantId, array $result): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $this->applyTenantScope($this->connection()->table($this->table), $tenantId)
            ->where('id', $submissionId)
            ->update([
                'status' => 'completed',
                'result' => json_encode($result, JSON_THROW_ON_ERROR),
                'error_message' => null,
                'completed_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function markRequeued(string $submissionId, int|string|null $tenantId, string $errorMessage): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $this->applyTenantScope($this->connection()->table($this->table), $tenantId)
            ->where('id', $submissionId)
            ->where('status', 'processing')
            ->update([
                'status' => 'queued',
                'error_message' => self::sanitizeErrorMessage($errorMessage),
                'updated_at' => $now,
            ]);
    }

    public function markFailed(string $submissionId, int|string|null $tenantId, string $errorMessage): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $this->applyTenantScope($this->connection()->table($this->table), $tenantId)
            ->where('id', $submissionId)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->update([
                'status' => 'failed',
                'error_message' => self::sanitizeErrorMessage($errorMessage),
                'failed_at' => $now,
                'updated_at' => $now,
            ]);
    }

    /**
     * Decrypt and verify context binding (`__fb_ctx`) on a stored deferred submission payload.
     *
     * @return array<string, mixed>
     *
     * @throws DecryptException
     * @throws JsonException
     */
    public function decryptPayload(object $row): array
    {
        $id = self::stringProperty($row, 'id') ?? '';
        $formKey = self::stringProperty($row, 'form_key') ?? '';
        $tenantId = self::stringProperty($row, 'tenant_id');
        $rawPayload = self::stringProperty($row, 'payload');

        if ($id === '' || $formKey === '' || $rawPayload === null || $rawPayload === '') {
            throw new DecryptException('Deferred submission payload is missing or malformed.');
        }

        $plaintext = Crypt::decryptString($rawPayload);
        $decoded = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new DecryptException('Deferred submission payload did not decode to an object.');
        }

        $actualContext = $decoded['__fb_ctx'] ?? null;
        $expectedContext = self::encryptionContext($tenantId, $formKey, $id);

        if (! is_string($actualContext) || ! hash_equals($expectedContext, $actualContext)) {
            throw new DecryptException('Deferred submission payload context mismatch.');
        }

        unset($decoded['__fb_ctx']);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return array{
     *     id: string,
     *     status: string,
     *     scheduledFor: string|null,
     *     attempts: int,
     *     completedAt: string|null,
     *     failedAt: string|null,
     *     result: array<string, mixed>|null,
     *     error: string|null,
     * }
     */
    public function toStatusArray(object $row): array
    {
        $rawResult = self::stringProperty($row, 'result');
        $result = null;
        if ($rawResult !== null && $rawResult !== '') {
            $decoded = json_decode($rawResult, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                $result = $decoded;
            }
        }

        $rawAttempts = property_exists($row, 'attempts') ? $row->attempts : 0;

        return [
            'id' => self::stringProperty($row, 'id') ?? '',
            'status' => self::stringProperty($row, 'status') ?? 'queued',
            'scheduledFor' => self::formatIsoUtc(property_exists($row, 'scheduled_for') ? $row->scheduled_for : null),
            'attempts' => is_int($rawAttempts) ? $rawAttempts : (is_numeric($rawAttempts) ? (int) $rawAttempts : 0),
            'completedAt' => self::formatIsoUtc(property_exists($row, 'completed_at') ? $row->completed_at : null),
            'failedAt' => self::formatIsoUtc(property_exists($row, 'failed_at') ? $row->failed_at : null),
            'result' => $result,
            'error' => self::stringProperty($row, 'error_message'),
        ];
    }

    public static function sanitizeErrorMessage(string $message): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $message);
        $trimmed = trim(is_string($cleaned) ? $cleaned : $message);

        if ($trimmed === '') {
            return 'Deferred submission processing failed.';
        }

        return mb_substr($trimmed, 0, 500);
    }

    public static function stringProperty(object $row, string $property): ?string
    {
        if (! property_exists($row, $property)) {
            return null;
        }

        $value = $row->{$property};
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : null);
    }

    private function applyTenantScope(Builder $query, int|string|null $tenantId): Builder
    {
        if ($tenantId === null) {
            return $query->whereNull('tenant_id');
        }

        return $query->where('tenant_id', (string) $tenantId);
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) $exception->getCode();

        return in_array($sqlState, ['23000', '23505'], true);
    }

    private static function formatIsoUtc(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC')->format(DateTimeInterface::ATOM);
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC')->format(DateTimeInterface::ATOM);
        }

        return null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection();
    }
}
