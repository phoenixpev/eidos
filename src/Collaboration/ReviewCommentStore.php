<?php

declare(strict_types=1);

namespace Eidos\Forms\Collaboration;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ReviewCommentStore
{
    public const MAX_BODY_LENGTH = 5000;

    public const MAX_FIELD_PATH_LENGTH = 180;

    /** @var list<string> */
    public const ALLOWED_STATUSES = [
        'comment',
        'changes_requested',
        'approved',
        'resolved',
    ];

    /** @var list<string> */
    public const ALLOWED_TARGET_TYPES = [
        'draft',
        'record',
        'submission',
    ];

    public const DEFAULT_LIST_LIMIT = 500;

    /** @var list<string> */
    public const FORBIDDEN_PATH_SEGMENTS = [
        '__proto__',
        'constructor',
        'prototype',
    ];

    /** @var array<string, list<string>> */
    public const ALLOWED_TRANSITIONS = [
        'comment' => ['resolved'],
        'changes_requested' => ['resolved', 'approved'],
        'approved' => ['changes_requested', 'resolved'],
        'resolved' => ['comment', 'changes_requested', 'approved'],
    ];

    private readonly string $table;

    public function __construct(
        private readonly ?ConnectionResolverInterface $db = null,
        string $table = 'form_review_comments',
    ) {
        $this->table = $table !== '' ? $table : 'form_review_comments';
    }

    public function tableName(): string
    {
        return $this->table;
    }

    /**
     * List review comments for a target grouped by field path in chronological order.
     *
     * @return array<string, list<ReviewCommentRecord>>
     *
     * @throws InvalidArgumentException
     * @throws InvalidTenantContextException
     */
    public function listGrouped(
        string $formKey,
        string $targetType,
        string $targetId,
        int|string|null $tenantId = null,
        ?int $limit = self::DEFAULT_LIST_LIMIT,
    ): array {
        $normalizedTenantId = TenantContext::normalize($tenantId);
        $normalizedFormKey = self::requireNonEmpty($formKey, 'formKey');
        $normalizedTargetType = self::validateTargetType($targetType);
        $normalizedTargetId = self::requireNonEmpty($targetId, 'targetId');

        if ($limit !== null && $limit < 1) {
            return [];
        }

        $query = $this->applyTenantScope($this->connection()->table($this->table), $normalizedTenantId)
            ->where('form_key', $normalizedFormKey)
            ->where('target_type', $normalizedTargetType)
            ->where('target_id', $normalizedTargetId);

        if ($limit !== null) {
            $rows = $query
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->reverse()
                ->values();
        } else {
            $rows = $query
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();
        }

        $grouped = [];
        foreach ($rows as $row) {
            $record = $this->hydrateRow($row);
            $grouped[$record->fieldPath][] = $record;
        }

        return $grouped;
    }

    /**
     * Find a single review comment by ID, strictly scoped to tenant and form.
     *
     * @throws InvalidTenantContextException
     */
    public function find(
        string $id,
        string $formKey,
        int|string|null $tenantId = null,
    ): ?ReviewCommentRecord {
        $normalizedFormKey = trim($formKey);
        if (! Str::isUuid($id) || $normalizedFormKey === '') {
            return null;
        }

        $normalizedTenantId = TenantContext::normalize($tenantId);

        $row = $this->applyTenantScope($this->connection()->table($this->table), $normalizedTenantId)
            ->where('form_key', $normalizedFormKey)
            ->where('id', $id)
            ->first();

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    /**
     * Persist a new review comment anchored to a field path.
     *
     * @throws InvalidArgumentException
     * @throws InvalidTenantContextException
     */
    public function create(
        string $formKey,
        string $targetType,
        string $targetId,
        string $fieldPath,
        string $authorKey,
        string $authorName,
        string $body,
        string $status = 'comment',
        int|string|null $tenantId = null,
    ): ReviewCommentRecord {
        $normalizedTenantId = TenantContext::normalize($tenantId);
        $normalizedFormKey = self::requireNonEmpty($formKey, 'formKey');
        $normalizedTargetType = self::validateTargetType($targetType);
        $normalizedTargetId = self::requireNonEmpty($targetId, 'targetId');
        $normalizedFieldPath = self::validateFieldPath($fieldPath);
        $normalizedAuthorKey = self::requireNonEmpty($authorKey, 'authorKey');
        $normalizedAuthorName = self::requireNonEmpty($authorName, 'authorName');
        $normalizedStatus = self::validateStatus($status);
        $normalizedBody = self::validateBody($body, $normalizedStatus);

        $now = CarbonImmutable::now('UTC');
        $nowDb = $now->toDateTimeString();
        $id = Str::orderedUuid()->toString();
        $resolvedBy = $normalizedStatus === 'resolved' ? $normalizedAuthorKey : null;
        $resolvedAtDb = $normalizedStatus === 'resolved' ? $nowDb : null;
        $resolvedAtIso = $normalizedStatus === 'resolved' ? $now->format(DateTimeInterface::ATOM) : null;

        $this->connection()->table($this->table)->insert([
            'id' => $id,
            'tenant_id' => $normalizedTenantId,
            'form_key' => $normalizedFormKey,
            'target_type' => $normalizedTargetType,
            'target_id' => $normalizedTargetId,
            'field_path' => $normalizedFieldPath,
            'author_key' => $normalizedAuthorKey,
            'author_name' => $normalizedAuthorName,
            'status' => $normalizedStatus,
            'body' => $normalizedBody,
            'resolved_by' => $resolvedBy,
            'resolved_at' => $resolvedAtDb,
            'created_at' => $nowDb,
            'updated_at' => $nowDb,
        ]);

        $nowIso = $now->format(DateTimeInterface::ATOM);

        return new ReviewCommentRecord(
            id: $id,
            tenantId: $normalizedTenantId,
            formKey: $normalizedFormKey,
            targetType: $normalizedTargetType,
            targetId: $normalizedTargetId,
            fieldPath: $normalizedFieldPath,
            authorKey: $normalizedAuthorKey,
            authorName: $normalizedAuthorName,
            status: $normalizedStatus,
            body: $normalizedBody,
            resolvedBy: $resolvedBy,
            resolvedAt: $resolvedAtIso,
            createdAt: $nowIso,
            updatedAt: $nowIso,
        );
    }

    /**
     * Atomically transition a review comment's status within the allowlist.
     *
     * Sets `resolved_by`/`resolved_at` when transitioning to `'resolved'` and clears them otherwise.
     *
     * @throws InvalidArgumentException
     * @throws InvalidTenantContextException
     */
    public function updateStatus(
        string $id,
        string $formKey,
        string $status,
        string $actorKey,
        int|string|null $tenantId = null,
    ): ?ReviewCommentRecord {
        $normalizedStatus = self::validateStatus($status);
        $normalizedFormKey = self::requireNonEmpty($formKey, 'formKey');
        $normalizedActorKey = self::requireNonEmpty($actorKey, 'actorKey');

        if (! Str::isUuid($id)) {
            return null;
        }

        $normalizedTenantId = TenantContext::normalize($tenantId);
        $connection = $this->connection();

        /** @var ReviewCommentRecord|null $updated */
        $updated = $connection->transaction(function () use (
            $connection,
            $id,
            $normalizedFormKey,
            $normalizedStatus,
            $normalizedActorKey,
            $normalizedTenantId,
        ): ?ReviewCommentRecord {
            $row = $this->applyTenantScope($connection->table($this->table), $normalizedTenantId)
                ->where('form_key', $normalizedFormKey)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }

            $currentStatus = self::stringProperty($row, 'status') ?? '';
            if ($currentStatus === $normalizedStatus) {
                return $this->hydrateRow($row);
            }

            $allowedNext = self::ALLOWED_TRANSITIONS[$currentStatus] ?? [];
            if (! in_array($normalizedStatus, $allowedNext, true)) {
                throw new InvalidArgumentException("Invalid review comment status transition from [{$currentStatus}] to [{$normalizedStatus}].");
            }

            $now = CarbonImmutable::now('UTC');
            $nowDb = $now->toDateTimeString();
            $resolvedBy = $normalizedStatus === 'resolved' ? $normalizedActorKey : null;
            $resolvedAtDb = $normalizedStatus === 'resolved' ? $nowDb : null;

            $affected = $this->applyTenantScope($connection->table($this->table), $normalizedTenantId)
                ->where('form_key', $normalizedFormKey)
                ->where('id', $id)
                ->where('status', $currentStatus)
                ->update([
                    'status' => $normalizedStatus,
                    'resolved_by' => $resolvedBy,
                    'resolved_at' => $resolvedAtDb,
                    'updated_at' => $nowDb,
                ]);

            if ($affected !== 1) {
                return null;
            }

            $current = $this->hydrateRow($row);

            return new ReviewCommentRecord(
                id: $current->id,
                tenantId: $current->tenantId,
                formKey: $current->formKey,
                targetType: $current->targetType,
                targetId: $current->targetId,
                fieldPath: $current->fieldPath,
                authorKey: $current->authorKey,
                authorName: $current->authorName,
                status: $normalizedStatus,
                body: $current->body,
                resolvedBy: $resolvedBy,
                resolvedAt: $normalizedStatus === 'resolved' ? $now->format(DateTimeInterface::ATOM) : null,
                createdAt: $current->createdAt,
                updatedAt: $now->format(DateTimeInterface::ATOM),
            );
        });

        return $updated;
    }

    private function hydrateRow(object $row): ReviewCommentRecord
    {
        $nowIso = CarbonImmutable::now('UTC')->format(DateTimeInterface::ATOM);

        return new ReviewCommentRecord(
            id: self::stringProperty($row, 'id') ?? '',
            tenantId: self::stringProperty($row, 'tenant_id'),
            formKey: self::stringProperty($row, 'form_key') ?? '',
            targetType: self::stringProperty($row, 'target_type') ?? '',
            targetId: self::stringProperty($row, 'target_id') ?? '',
            fieldPath: self::stringProperty($row, 'field_path') ?? '',
            authorKey: self::stringProperty($row, 'author_key') ?? '',
            authorName: self::stringProperty($row, 'author_name') ?? '',
            status: self::stringProperty($row, 'status') ?? '',
            body: self::stringProperty($row, 'body') ?? '',
            resolvedBy: self::stringProperty($row, 'resolved_by'),
            resolvedAt: self::formatIsoUtc(property_exists($row, 'resolved_at') ? $row->resolved_at : null),
            createdAt: self::formatIsoUtc(property_exists($row, 'created_at') ? $row->created_at : null) ?? $nowIso,
            updatedAt: self::formatIsoUtc(property_exists($row, 'updated_at') ? $row->updated_at : null) ?? $nowIso,
        );
    }

    private function applyTenantScope(Builder $query, ?string $normalizedTenantId): Builder
    {
        if ($normalizedTenantId === null) {
            return $query->whereNull('tenant_id');
        }

        return $query->where('tenant_id', $normalizedTenantId);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db !== null
            ? $this->db->connection()
            : DB::connection();
    }

    private static function requireNonEmpty(string $value, string $field): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException("The [{$field}] value must not be empty.");
        }

        return $trimmed;
    }

    private static function validateTargetType(string $targetType): string
    {
        if (! in_array($targetType, self::ALLOWED_TARGET_TYPES, true)) {
            throw new InvalidArgumentException("Invalid review comment target type [{$targetType}].");
        }

        return $targetType;
    }

    private static function validateStatus(string $status): string
    {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException("Invalid review comment status [{$status}].");
        }

        return $status;
    }

    private static function validateFieldPath(string $fieldPath): string
    {
        $trimmed = self::requireNonEmpty($fieldPath, 'fieldPath');
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException('The [fieldPath] value must not contain control characters.');
        }

        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_FIELD_PATH_LENGTH) {
            throw new InvalidArgumentException('The [fieldPath] value must not exceed '.self::MAX_FIELD_PATH_LENGTH.' characters.');
        }

        foreach (explode('.', $trimmed) as $segment) {
            if (in_array($segment, self::FORBIDDEN_PATH_SEGMENTS, true)) {
                throw new InvalidArgumentException('The [fieldPath] value contains a forbidden segment.');
            }
        }

        return $trimmed;
    }

    private static function validateBody(string $body, string $status = 'comment'): string
    {
        $trimmed = $status === 'comment'
            ? self::requireNonEmpty($body, 'body')
            : trim($body);

        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_BODY_LENGTH) {
            throw new InvalidArgumentException('The [body] value must not exceed '.self::MAX_BODY_LENGTH.' characters.');
        }

        return $trimmed;
    }

    private static function stringProperty(object $row, string $property): ?string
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
}
