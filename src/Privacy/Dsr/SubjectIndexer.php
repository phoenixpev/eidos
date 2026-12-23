<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Privacy\Models\FormSubjectIndex;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SubjectIndexer
{
    private readonly Container $container;

    public function __construct(
        private readonly SubjectNormalizer $normalizer,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Synchronise blind-index entries for a payload-bearing record using its form schema.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @param  list<array{type: string, value: string, fieldPath?: string|null, role?: 'subject'|'mention'}>  $extraIdentifiers
     */
    public function indexPayload(
        string $resource,
        string $recordId,
        int|string|null $tenantId,
        array $nodes,
        array $values,
        array $extraIdentifiers = [],
        int $keyVersion = 1,
    ): int {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $indexMentions = $this->shouldIndexMentions();

        /** @var list<array{identifier_type: string, identifier_hash: string, field_path: string|null, role: 'subject'|'mention'}> $entries */
        $entries = [];
        $this->collectFromNodes($nodes, $values, null, null, $indexMentions, $entries);

        foreach ($extraIdentifiers as $extra) {
            $trimmed = trim($extra['value']);
            if ($trimmed === '') {
                continue;
            }

            $entries[] = [
                'identifier_type' => strtolower(trim($extra['type'])),
                'identifier_hash' => $this->normalizer->hash($extra['type'], $trimmed),
                'field_path' => $extra['fieldPath'] ?? null,
                'role' => $extra['role'] ?? 'subject',
            ];
        }

        $seen = [];
        $now = CarbonImmutable::now();
        /** @var list<array<string, mixed>> $rows */
        $rows = [];

        foreach ($entries as $entry) {
            $scopeHash = FormSubjectIndex::computeScopeHash(
                tenantId: $normalizedTenant,
                resource: $resource,
                recordId: $recordId,
                fieldPath: $entry['field_path'],
                identifierType: $entry['identifier_type'],
                identifierHash: $entry['identifier_hash'],
            );

            if (isset($seen[$scopeHash])) {
                continue;
            }
            $seen[$scopeHash] = true;

            $rows[] = [
                'id' => strtolower((string) Str::ulid()),
                'scope_hash' => $scopeHash,
                'tenant_id' => $normalizedTenant,
                'identifier_type' => $entry['identifier_type'],
                'identifier_hash' => $entry['identifier_hash'],
                'resource' => $resource,
                'record_id' => $recordId,
                'field_path' => $entry['field_path'],
                'role' => $entry['role'],
                'key_version' => $keyVersion,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // Replace existing rows for this record/key version atomically.
        DB::transaction(static function () use ($resource, $recordId, $keyVersion, $normalizedTenant, $rows): void {
            FormSubjectIndex::query()
                ->where('resource', $resource)
                ->where('record_id', $recordId)
                ->where('key_version', $keyVersion)
                ->when(
                    $normalizedTenant !== null,
                    static fn ($q) => $q->where('tenant_id', $normalizedTenant),
                    static fn ($q) => $q->whereNull('tenant_id'),
                )
                ->delete();

            foreach (array_chunk($rows, 500) as $batch) {
                FormSubjectIndex::query()->insert($batch);
            }
        });

        return count($rows);
    }

    /**
     * Determine whether a schema contains any fields that `indexPayload()` would index.
     *
     * Recurses `BlockBuilder`, `Repeater` (including `pivotSchema`), and nested containers.
     * Mention-only PII fields count only when `index_mentions` is enabled; `RichText`
     * mention providers are excluded until mention extraction is implemented.
     *
     * @param  list<NodeContract>  $nodes
     */
    public function hasIndexableFields(array $nodes, ?bool $indexMentions = null): bool
    {
        $effectiveIndexMentions = $indexMentions ?? $this->shouldIndexMentions();

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                foreach ($node->getBlocks() as $block) {
                    if ($this->hasIndexableFields($block->getSchema(), $effectiveIndexMentions)) {
                        return true;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                if ($this->hasIndexableFields([...$node->getChildren(), ...$node->getPivotSchema()], $effectiveIndexMentions)) {
                    return true;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                if ($this->hasIndexableFields($node->getChildren(), $effectiveIndexMentions)) {
                    return true;
                }

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            if ($node->isSubjectIdentifier()) {
                return true;
            }

            if (! $effectiveIndexMentions) {
                continue;
            }

            foreach ($node->getPiiCategories() as $category) {
                if (SubjectIdentifierType::inferFromCategory($category) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Upsert a single blind-index entry without clearing sibling entries.
     */
    public function upsertEntry(
        string $resource,
        string $recordId,
        int|string|null $tenantId,
        string $identifierType,
        string $rawValue,
        ?string $fieldPath = null,
        string $role = 'subject',
        int $keyVersion = 1,
    ): ?FormSubjectIndex {
        $trimmed = trim($rawValue);
        if ($trimmed === '') {
            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $typeKey = strtolower(trim($identifierType));
        $hash = $this->normalizer->hash($typeKey, $trimmed);
        $scopeHash = FormSubjectIndex::computeScopeHash(
            tenantId: $normalizedTenant,
            resource: $resource,
            recordId: $recordId,
            fieldPath: $fieldPath,
            identifierType: $typeKey,
            identifierHash: $hash,
        );

        /** @var FormSubjectIndex $row */
        $row = FormSubjectIndex::query()->updateOrCreate(
            ['scope_hash' => $scopeHash],
            [
                'tenant_id' => $normalizedTenant,
                'identifier_type' => $typeKey,
                'identifier_hash' => $hash,
                'resource' => $resource,
                'record_id' => $recordId,
                'field_path' => $fieldPath,
                'role' => $role === 'mention' ? 'mention' : 'subject',
                'key_version' => $keyVersion,
            ],
        );

        return $row;
    }

    public function deleteForRecord(string $resource, string $recordId, int|string|null $tenantId = null): int
    {
        $query = FormSubjectIndex::query()
            ->where('resource', $resource)
            ->where('record_id', $recordId);

        if ($tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($tenantId));
        }

        return $query->delete();
    }

    /**
     * @param  list<string>  $fieldPaths
     */
    public function deleteForFields(string $resource, string $recordId, array $fieldPaths, int|string|null $tenantId = null): int
    {
        if ($fieldPaths === []) {
            return 0;
        }

        $query = FormSubjectIndex::query()
            ->where('resource', $resource)
            ->where('record_id', $recordId)
            ->whereIn('field_path', $fieldPaths);

        if ($tenantId !== null) {
            $query->where('tenant_id', TenantContext::normalize($tenantId));
        }

        return $query->delete();
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @param  list<array{identifier_type: string, identifier_hash: string, field_path: string|null, role: 'subject'|'mention'}>  $entries
     */
    private function collectFromNodes(
        array $nodes,
        array $values,
        ?string $prefix,
        ?string $dataPrefix,
        bool $indexMentions,
        array &$entries,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerDataPath = CapabilityAllowlistCollector::joinPath($dataPrefix, $node->getName());
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $rows = PathResolver::get($values, $containerDataPath);
                if (! is_array($rows)) {
                    continue;
                }

                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $rowType = $row[$node->getTypeKey()] ?? null;
                    if (! is_string($rowType)) {
                        continue;
                    }
                    $block = $node->getBlock($rowType);
                    $rowData = $row[$node->getDataKey()] ?? null;
                    if ($block !== null && is_array($rowData)) {
                        /** @var array<string, mixed> $rowData */
                        $this->collectFromNodes(
                            $block->getSchema(),
                            $rowData,
                            "{$containerPath}.{$rowIndex}.{$node->getDataKey()}",
                            null,
                            $indexMentions,
                            $entries,
                        );
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerDataPath = CapabilityAllowlistCollector::joinPath($dataPrefix, $node->getName());
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $rows = PathResolver::get($values, $containerDataPath);
                if (! is_array($rows)) {
                    continue;
                }

                $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    /** @var array<string, mixed> $row */
                    $this->collectFromNodes(
                        $children,
                        $row,
                        "{$containerPath}.{$rowIndex}",
                        null,
                        $indexMentions,
                        $entries,
                    );
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;
                $nextDataPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($dataPrefix, $groupPrefix)
                    : $dataPrefix;

                $this->collectFromNodes($node->getChildren(), $values, $nextPrefix, $nextDataPrefix, $indexMentions, $entries);

                continue;
            }

            if (! $node instanceof FieldContract || ! $node instanceof AbstractField) {
                continue;
            }

            $fieldPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $valuePath = CapabilityAllowlistCollector::joinPath($dataPrefix, $node->getName());
            $value = PathResolver::get($values, $valuePath);
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }

            $raw = trim((string) $value);
            if ($raw === '') {
                continue;
            }

            if ($node->isSubjectIdentifier()) {
                $type = $node->getSubjectIdentifierType();
                if ($type !== null) {
                    $entries[] = [
                        'identifier_type' => $type,
                        'identifier_hash' => $this->normalizer->hash($type, $raw),
                        'field_path' => $fieldPath,
                        'role' => 'subject',
                    ];
                }

                continue;
            }

            if (! $indexMentions) {
                continue;
            }

            foreach ($node->getPiiCategories() as $category) {
                $inferred = SubjectIdentifierType::inferFromCategory($category);
                if ($inferred !== null) {
                    $entries[] = [
                        'identifier_type' => $inferred->value,
                        'identifier_hash' => $this->normalizer->hash($inferred->value, $raw),
                        'field_path' => $fieldPath,
                        'role' => 'mention',
                    ];
                }
            }
        }
    }

    private function shouldIndexMentions(): bool
    {
        if (! $this->container->bound('config')) {
            return false;
        }

        return $this->container->make('config')->get('form-builder.privacy.dsr.index_mentions', false) === true;
    }
}
