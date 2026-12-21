<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Schema;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\SchemaDriverContract;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\SchemaHasher;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

/**
 * @phpstan-type SchemaDefinitionRecord array{
 *     id: string,
 *     scope_hash: string,
 *     tenant_id: string|null,
 *     form_key: string,
 *     version: int,
 *     status: string,
 *     schema_hash: string,
 *     definition: list<array<string, mixed>>,
 *     config_overrides: array<string, mixed>|null,
 *     created_by: string|null,
 *     published_at: string|null,
 *     created_at: string|null,
 *     updated_at: string|null,
 * }
 */
final class DatabaseSchemaDriver implements SchemaDriverContract
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    private const FIELD_NAME_PATTERN = '/\A[A-Za-z][A-Za-z0-9_-]*\z/';

    /** @var list<string> */
    private const ALLOWED_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_ARCHIVED,
    ];

    public function __construct(
        private readonly ConnectionResolverInterface|ConnectionInterface $connection,
        private readonly SchemaDefinitionHydrator $hydrator = new SchemaDefinitionHydrator,
        private readonly string $table = 'form_schema_definitions',
        private readonly bool $allowGlobalFallback = true,
    ) {}

    public function name(): string
    {
        return 'database';
    }

    /**
     * @return list<NodeContract>
     */
    public function resolve(AbstractForm $form, int|string|null $tenantId = null): array
    {
        return $this->resolveWithMetadata($form, $tenantId)['nodes'];
    }

    public function fingerprint(AbstractForm $form, int|string|null $tenantId = null): string
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $formKey = $this->validateFormKey($form->id());

        $row = $this->findActiveMetadataRow($formKey, $normalizedTenant);
        if ($row === null) {
            return $this->buildFallbackFingerprint($formKey, $normalizedTenant, $form->version());
        }

        return $this->buildRecordFingerprint(
            $formKey,
            $this->stringProperty($row, 'tenant_id'),
            $this->intProperty($row, 'version', 1),
            $this->stringProperty($row, 'schema_hash') ?? '',
        );
    }

    /**
     * Resolve schema nodes alongside driver metadata using a single database query.
     *
     * @return array{
     *     nodes: list<NodeContract>,
     *     fingerprint: string,
     *     schemaHash: string|null,
     *     version: int,
     *     definitionId: string|null,
     *     configOverrides: array<string, mixed>|null,
     * }
     */
    public function resolveWithMetadata(AbstractForm $form, int|string|null $tenantId = null): array
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $formKey = $this->validateFormKey($form->id());

        $record = $this->find(
            formKey: $formKey,
            version: null,
            tenantId: $normalizedTenant,
            status: self::STATUS_PUBLISHED,
            allowGlobalFallback: $this->allowGlobalFallback,
        );

        if ($record === null) {
            return [
                'nodes' => $form->resolvedSchema(),
                'fingerprint' => $this->buildFallbackFingerprint($formKey, $normalizedTenant, $form->version()),
                'schemaHash' => null,
                'version' => $form->version(),
                'definitionId' => null,
                'configOverrides' => null,
            ];
        }

        return [
            'nodes' => $this->hydrator->hydrate($record['definition']),
            'fingerprint' => $this->buildRecordFingerprint(
                $formKey,
                $record['tenant_id'],
                $record['version'],
                $record['schema_hash'],
            ),
            'schemaHash' => $record['schema_hash'],
            'version' => $record['version'],
            'definitionId' => $record['id'],
            'configOverrides' => $record['config_overrides'],
        ];
    }

    /**
     * Create or update a tenant-scoped schema definition version.
     *
     * @param  list<array<string, mixed>>  $definition
     * @param  array<string, mixed>|null  $configOverrides
     * @return SchemaDefinitionRecord
     */
    public function save(
        string $formKey,
        array $definition,
        int $version = 1,
        int|string|null $tenantId = null,
        ?array $configOverrides = null,
        string $status = self::STATUS_DRAFT,
        ?string $createdBy = null,
    ): array {
        $validatedFormKey = $this->validateFormKey($formKey);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $validatedVersion = $this->validateVersion($version);
        $validatedStatus = $this->validateStatus($status);
        $validatedCreatedBy = $this->validateCreatedBy($createdBy);

        $this->hydrator->hydrate($definition);
        $this->validateFieldNames($definition);

        if ($configOverrides !== null) {
            $this->hydrator->assertSafeKeysRecursive($configOverrides, 'config_overrides');
        }

        $now = CarbonImmutable::now('UTC');
        $nowString = $now->toDateTimeString();
        $scopeHash = ScopeHash::make($normalizedTenant, $validatedFormKey, 'v'.$validatedVersion, null);
        $encodedDefinition = json_encode($definition, JSON_THROW_ON_ERROR);
        $encodedOverrides = $configOverrides !== null ? json_encode($configOverrides, JSON_THROW_ON_ERROR) : null;
        $schemaHash = SchemaHasher::hashCanonical(
            nodes: $definition,
            conditionAsts: $configOverrides !== null ? ['__config_overrides' => $configOverrides] : [],
        );

        $connection = $this->connection();

        /** @var object $saved */
        $saved = $connection->transaction(function () use (
            $connection,
            $scopeHash,
            $normalizedTenant,
            $validatedFormKey,
            $validatedVersion,
            $validatedStatus,
            $schemaHash,
            $encodedDefinition,
            $encodedOverrides,
            $validatedCreatedBy,
            $nowString,
        ): object {
            $existing = $connection->table($this->table)
                ->where('scope_hash', $scopeHash)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $publishedAt = $this->resolveUpdatedPublishedAt($existing, $validatedStatus, $nowString);

                $connection->table($this->table)
                    ->where('scope_hash', $scopeHash)
                    ->update([
                        'status' => $validatedStatus,
                        'schema_hash' => $schemaHash,
                        'definition' => $encodedDefinition,
                        'config_overrides' => $encodedOverrides,
                        'created_by' => $validatedCreatedBy,
                        'published_at' => $publishedAt,
                        'updated_at' => $nowString,
                    ]);
            } else {
                $publishedAt = $validatedStatus === self::STATUS_PUBLISHED ? $nowString : null;
                $insertRow = [
                    'id' => Str::uuid()->toString(),
                    'scope_hash' => $scopeHash,
                    'tenant_id' => $normalizedTenant,
                    'form_key' => $validatedFormKey,
                    'version' => $validatedVersion,
                    'status' => $validatedStatus,
                    'schema_hash' => $schemaHash,
                    'definition' => $encodedDefinition,
                    'config_overrides' => $encodedOverrides,
                    'created_by' => $validatedCreatedBy,
                    'published_at' => $publishedAt,
                    'created_at' => $nowString,
                    'updated_at' => $nowString,
                ];

                try {
                    // Nested transaction emits a SAVEPOINT on PostgreSQL so a unique violation does not abort the outer transaction (SQLSTATE 25P02).
                    $connection->transaction(function () use ($connection, $insertRow): void {
                        $connection->table($this->table)->insert($insertRow);
                    });
                } catch (QueryException $exception) {
                    if (! $this->isUniqueConstraintViolation($exception)) {
                        throw $exception;
                    }

                    $colliding = $connection->table($this->table)
                        ->where('scope_hash', $scopeHash)
                        ->lockForUpdate()
                        ->first();

                    if ($colliding === null) {
                        throw $exception;
                    }

                    $publishedAt = $this->resolveUpdatedPublishedAt($colliding, $validatedStatus, $nowString);

                    $connection->table($this->table)
                        ->where('scope_hash', $scopeHash)
                        ->update([
                            'status' => $validatedStatus,
                            'schema_hash' => $schemaHash,
                            'definition' => $encodedDefinition,
                            'config_overrides' => $encodedOverrides,
                            'created_by' => $validatedCreatedBy,
                            'published_at' => $publishedAt,
                            'updated_at' => $nowString,
                        ]);
                }
            }

            $reloaded = $connection->table($this->table)
                ->where('scope_hash', $scopeHash)
                ->first();

            if ($reloaded === null) {
                throw new InvalidSchemaDefinitionException("Unable to reload saved schema definition [{$validatedFormKey}] v{$validatedVersion}.");
            }

            return $reloaded;
        });

        return $this->hydrateRow($saved);
    }

    /**
     * Publish an exact tenant-scoped schema version (never modifies global rows for a tenant request).
     *
     * @return SchemaDefinitionRecord|null
     */
    public function publish(string $formKey, int $version, int|string|null $tenantId = null): ?array
    {
        $validatedFormKey = $this->validateFormKey($formKey);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $validatedVersion = $this->validateVersion($version);
        $scopeHash = ScopeHash::make($normalizedTenant, $validatedFormKey, 'v'.$validatedVersion, null);
        $connection = $this->connection();

        /** @var object|null $updated */
        $updated = $connection->transaction(function () use ($connection, $scopeHash): ?object {
            $existing = $connection->table($this->table)
                ->where('scope_hash', $scopeHash)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                return null;
            }

            $record = $this->hydrateRow($existing);
            $this->hydrator->hydrate($record['definition']);

            $nowString = CarbonImmutable::now('UTC')->toDateTimeString();

            $connection->table($this->table)
                ->where('scope_hash', $scopeHash)
                ->update([
                    'status' => self::STATUS_PUBLISHED,
                    'published_at' => $nowString,
                    'updated_at' => $nowString,
                ]);

            return $connection->table($this->table)
                ->where('scope_hash', $scopeHash)
                ->first();
        });

        return $updated !== null ? $this->hydrateRow($updated) : null;
    }

    /**
     * Archive an exact tenant-scoped schema version (never modifies global rows for a tenant request).
     *
     * @return SchemaDefinitionRecord|null
     */
    public function archive(string $formKey, int $version, int|string|null $tenantId = null): ?array
    {
        $validatedFormKey = $this->validateFormKey($formKey);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $validatedVersion = $this->validateVersion($version);
        $scopeHash = ScopeHash::make($normalizedTenant, $validatedFormKey, 'v'.$validatedVersion, null);
        $connection = $this->connection();

        /** @var object|null $updated */
        $updated = $connection->transaction(function () use ($connection, $scopeHash): ?object {
            $existing = $connection->table($this->table)
                ->where('scope_hash', $scopeHash)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                return null;
            }

            $nowString = CarbonImmutable::now('UTC')->toDateTimeString();

            $connection->table($this->table)
                ->where('scope_hash', $scopeHash)
                ->update([
                    'status' => self::STATUS_ARCHIVED,
                    'updated_at' => $nowString,
                ]);

            return $connection->table($this->table)
                ->where('scope_hash', $scopeHash)
                ->first();
        });

        return $updated !== null ? $this->hydrateRow($updated) : null;
    }

    /**
     * Find a schema definition by exact version (via ScopeHash) or latest matching version,
     * with optional read-only global fallback when tenantId is non-null.
     *
     * @return SchemaDefinitionRecord|null
     */
    public function find(
        string $formKey,
        ?int $version = null,
        int|string|null $tenantId = null,
        ?string $status = self::STATUS_PUBLISHED,
        ?bool $allowGlobalFallback = null,
    ): ?array {
        $validatedFormKey = $this->validateFormKey($formKey);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $validatedVersion = $version !== null ? $this->validateVersion($version) : null;
        $validatedStatus = $status !== null ? $this->validateStatus($status) : null;
        $useFallback = $allowGlobalFallback ?? $this->allowGlobalFallback;

        $row = $this->querySingleRow($validatedFormKey, $normalizedTenant, $validatedVersion, $validatedStatus);

        if ($row === null && $useFallback && $normalizedTenant !== null) {
            $row = $this->querySingleRow($validatedFormKey, null, $validatedVersion, $validatedStatus);
        }

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    /**
     * List schema definition versions for a form, strictly isolated to tenant unless $includeGlobal is true.
     *
     * @return list<SchemaDefinitionRecord>
     */
    public function listVersions(
        string $formKey,
        int|string|null $tenantId = null,
        ?string $status = null,
        bool $includeGlobal = false,
        ?int $limit = 50,
    ): array {
        $validatedFormKey = $this->validateFormKey($formKey);
        $normalizedTenant = TenantContext::normalize($tenantId);
        $validatedStatus = $status !== null ? $this->validateStatus($status) : null;

        $query = $this->connection()->table($this->table)
            ->where('form_key', $validatedFormKey);

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } elseif ($includeGlobal) {
            $query->where(static function (Builder $nested) use ($normalizedTenant): void {
                $nested->where('tenant_id', $normalizedTenant)
                    ->orWhereNull('tenant_id');
            });
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        if ($validatedStatus !== null) {
            $query->where('status', $validatedStatus);
        }

        $query->orderByDesc('version')
            ->orderByRaw('CASE WHEN tenant_id IS NULL THEN 1 ELSE 0 END ASC');

        if ($limit !== null) {
            $query->limit(max(1, min(500, $limit)));
        }

        $rows = $query->get();

        /** @var list<SchemaDefinitionRecord> $records */
        $records = [];
        foreach ($rows as $row) {
            $records[] = $this->hydrateRow($row);
        }

        usort($records, static function (array $a, array $b): int {
            $versionCmp = $b['version'] <=> $a['version'];
            if ($versionCmp !== 0) {
                return $versionCmp;
            }

            $aGlobal = $a['tenant_id'] === null ? 1 : 0;
            $bGlobal = $b['tenant_id'] === null ? 1 : 0;

            return $aGlobal <=> $bGlobal;
        });

        return $records;
    }

    private function findActiveMetadataRow(string $formKey, ?string $tenantId): ?object
    {
        $row = $this->querySingleRow($formKey, $tenantId, null, self::STATUS_PUBLISHED, ['id', 'tenant_id', 'version', 'schema_hash']);

        if ($row === null && $this->allowGlobalFallback && $tenantId !== null) {
            $row = $this->querySingleRow($formKey, null, null, self::STATUS_PUBLISHED, ['id', 'tenant_id', 'version', 'schema_hash']);
        }

        return $row;
    }

    /**
     * @param  list<string>|null  $columns
     */
    private function querySingleRow(
        string $formKey,
        ?string $tenantId,
        ?int $version,
        ?string $status,
        ?array $columns = null,
    ): ?object {
        $query = $this->connection()->table($this->table);

        if ($columns !== null) {
            $query->select($columns);
        }

        if ($version !== null) {
            $query->where('scope_hash', ScopeHash::make($tenantId, $formKey, 'v'.$version, null));
        } else {
            $query->where('form_key', $formKey);
            if ($tenantId === null) {
                $query->whereNull('tenant_id');
            } else {
                $query->where('tenant_id', $tenantId);
            }
            $query->orderByDesc('version');
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query->first();
    }

    /**
     * @return SchemaDefinitionRecord
     */
    private function hydrateRow(object $row): array
    {
        $rawDefinition = property_exists($row, 'definition') ? $row->definition : null;
        if (! is_string($rawDefinition) || $rawDefinition === '') {
            throw new InvalidSchemaDefinitionException('Stored schema definition payload is missing or empty.');
        }

        try {
            $decodedDefinition = json_decode($rawDefinition, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidSchemaDefinitionException('Stored schema definition payload contains invalid JSON.', [], $exception);
        }

        if (! is_array($decodedDefinition) || ! array_is_list($decodedDefinition)) {
            throw new InvalidSchemaDefinitionException('Stored schema definition payload must decode to a list of node definitions.');
        }

        /** @var list<array<string, mixed>> $definition */
        $definition = [];
        foreach ($decodedDefinition as $entry) {
            if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                throw new InvalidSchemaDefinitionException('Stored schema definition node must be an associative object.');
            }
            /** @var array<string, mixed> $entry */
            $definition[] = $entry;
        }

        $configOverrides = null;
        $rawOverrides = property_exists($row, 'config_overrides') ? $row->config_overrides : null;
        if (is_string($rawOverrides) && $rawOverrides !== '') {
            try {
                $decodedOverrides = json_decode($rawOverrides, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidSchemaDefinitionException('Stored schema config_overrides contains invalid JSON.', [], $exception);
            }

            if (! is_array($decodedOverrides)) {
                throw new InvalidSchemaDefinitionException('Stored schema config_overrides must decode to an object.');
            }

            /** @var array<string, mixed> $decodedOverrides */
            $configOverrides = $decodedOverrides;
        }

        return [
            'id' => $this->stringProperty($row, 'id') ?? '',
            'scope_hash' => $this->stringProperty($row, 'scope_hash') ?? '',
            'tenant_id' => $this->stringProperty($row, 'tenant_id'),
            'form_key' => $this->stringProperty($row, 'form_key') ?? '',
            'version' => $this->intProperty($row, 'version', 1),
            'status' => $this->stringProperty($row, 'status') ?? self::STATUS_DRAFT,
            'schema_hash' => $this->stringProperty($row, 'schema_hash') ?? '',
            'definition' => $definition,
            'config_overrides' => $configOverrides,
            'created_by' => $this->stringProperty($row, 'created_by'),
            'published_at' => $this->timestampProperty($row, 'published_at'),
            'created_at' => $this->timestampProperty($row, 'created_at'),
            'updated_at' => $this->timestampProperty($row, 'updated_at'),
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->connection instanceof ConnectionResolverInterface
            ? $this->connection->connection()
            : $this->connection;
    }

    private function resolveUpdatedPublishedAt(object $existing, string $status, string $nowString): ?string
    {
        if ($status !== self::STATUS_PUBLISHED) {
            return $this->sqlTimestampProperty($existing, 'published_at');
        }

        return $this->sqlTimestampProperty($existing, 'published_at') ?? $nowString;
    }

    private function buildRecordFingerprint(string $formKey, ?string $tenantId, int $version, string $schemaHash): string
    {
        return hash('sha256', implode('|', [
            'database',
            $tenantId ?? 'global',
            $formKey,
            'v'.$version,
            $schemaHash,
        ]));
    }

    private function buildFallbackFingerprint(string $formKey, ?string $tenantId, int $version): string
    {
        return hash('sha256', implode('|', [
            'database',
            'none',
            $tenantId ?? 'global',
            $formKey,
            'v'.$version,
        ]));
    }

    /**
     * Enforce the field-name contract on newly saved schema definitions without breaking legacy stored rows.
     *
     * @param  array<mixed, mixed>  $nodes
     */
    private function validateFieldNames(array $nodes, string $path = 'schema'): void
    {
        foreach ($nodes as $index => $node) {
            if (! is_array($node)) {
                continue;
            }

            $nodePath = "{$path}[{$index}]";
            $name = $node['name'] ?? null;
            if (is_string($name) && $name !== '' && preg_match(self::FIELD_NAME_PATTERN, $name) !== 1) {
                throw new InvalidSchemaDefinitionException(
                    "Schema node name [{$name}] at [{$nodePath}] must match /^[A-Za-z][A-Za-z0-9_-]*$/.",
                    ['path' => $nodePath, 'name' => $name],
                );
            }

            foreach (['children', 'pivotSchema'] as $nestedKey) {
                $nested = $node[$nestedKey] ?? null;
                if (is_array($nested)) {
                    $this->validateFieldNames($nested, "{$nodePath}.{$nestedKey}");
                }
            }

            $blocks = $node['blocks'] ?? null;
            if (is_array($blocks)) {
                foreach ($blocks as $blockIndex => $block) {
                    if (is_array($block) && is_array($block['schema'] ?? null)) {
                        $this->validateFieldNames($block['schema'], "{$nodePath}.blocks[{$blockIndex}].schema");
                    }
                }
            }
        }
    }

    private function validateFormKey(string $formKey): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $formKey) === 1) {
            throw new InvalidArgumentException('Form key contains invalid control characters.');
        }

        $trimmed = trim($formKey);
        if ($trimmed === '' || strlen($trimmed) > 120) {
            throw new InvalidArgumentException('Form key must be between 1 and 120 characters.');
        }

        return $trimmed;
    }

    private function validateVersion(int $version): int
    {
        if ($version < 1) {
            throw new InvalidArgumentException('Schema definition version must be a positive integer.');
        }

        return $version;
    }

    private function validateStatus(string $status): string
    {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException("Invalid schema definition status [{$status}].");
        }

        return $status;
    }

    private function validateCreatedBy(?string $createdBy): ?string
    {
        if ($createdBy === null) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $createdBy) === 1) {
            throw new InvalidArgumentException('Schema definition created_by contains invalid control characters.');
        }

        $trimmed = trim($createdBy);
        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) > 120) {
            throw new InvalidArgumentException('Schema definition created_by must not exceed 120 characters.');
        }

        return $trimmed;
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) $exception->getCode();

        return in_array($sqlState, ['23000', '23505'], true);
    }

    private function stringProperty(object $row, string $property): ?string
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

    private function intProperty(object $row, string $property, int $default): int
    {
        if (! property_exists($row, $property)) {
            return $default;
        }

        $value = $row->{$property};

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function sqlTimestampProperty(object $row, string $property): ?string
    {
        if (! property_exists($row, $property)) {
            return null;
        }

        $value = $row->{$property};
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC')->toDateTimeString();
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC')->toDateTimeString();
        }

        return null;
    }

    private function timestampProperty(object $row, string $property): ?string
    {
        if (! property_exists($row, $property)) {
            return null;
        }

        $value = $row->{$property};
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC')->format(DateTimeInterface::ATOM);
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC')->format(DateTimeInterface::ATOM);
        }

        return null;
    }
}
