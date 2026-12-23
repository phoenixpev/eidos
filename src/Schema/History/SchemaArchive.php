<?php

declare(strict_types=1);

namespace Eidos\Forms\Schema\History;

use Carbon\CarbonImmutable;
use Composer\InstalledVersions;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Events\SchemaVersionArchived;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSchemaVersion;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\SchemaHasher;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Archive repository for immutable compiled static form schemas.
 *
 * Schema hash domains (NOT interchangeable):
 * - {@see SchemaArchiveContract::ensure()} / {@see SchemaArchiveContract::hash()} compute the
 *   **archive snapshot hash** (presentation-inclusive). This is the canonical value stored in
 *   every DB `schema_hash` column referencing `form_schema_versions`:
 *   `form_submissions`, `form_drafts`, `form_autosaves`, `form_revisions`, and
 *   `form_consent_snapshots`.
 * - {@see SchemaSerializer::computeSchemaHash()} computes the **runtime wire/blueprint drift hash**
 *   (minimal nodes) and MUST NOT be substituted for `form_schema_versions.schema_hash`.
 */
final class SchemaArchive implements SchemaArchiveContract
{
    public const FORMAT_VERSION = 1;

    public const DEFAULT_TABLE = 'form_schema_versions';

    public const DEFAULT_KNOWN_CACHE_TTL = 86400;

    public const COMPRESSION_THRESHOLD_BYTES = 65536;

    private const CACHE_KEY_PREFIX = 'fb:schema-history:known:';

    private const IDENTIFIER_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*\z/';

    private const HASH_PATTERN = '/\A[0-9a-f]{64}\z/';

    private const PRUNE_CHUNK_SIZE = 500;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** @var WeakMap<AbstractForm, array{hash: string, formVersion: int, locale: string, archive: array<string, mixed>}> */
    private WeakMap $compiledByForm;

    /** @var array<string, string> */
    private array $referenceTables = [];

    public function __construct(
        private readonly ?Container $container = null,
        private readonly ?SchemaSerializer $serializer = null,
        private readonly ?CacheFactory $cacheFactory = null,
        private readonly ?ConfigRepository $config = null,
    ) {
        $this->compiledByForm = new WeakMap;
    }

    public static function knownHashCacheKey(string $schemaHash): string
    {
        return self::CACHE_KEY_PREFIX.$schemaHash;
    }

    public function hash(AbstractForm $form): string
    {
        return $this->compileStaticPayload($form)['hash'];
    }

    public function ensure(AbstractForm $form): string
    {
        $compiled = $this->compileStaticPayload($form);
        $hash = $compiled['hash'];

        if (! $this->readBool('form-builder.schema_history.enabled', true)) {
            return $hash;
        }

        $cache = $this->resolveCache();
        $cacheKey = self::knownHashCacheKey($hash);
        if ($cache !== null && $cache->get($cacheKey) === true) {
            return $hash;
        }

        $json = json_encode($compiled['archive'], self::JSON_FLAGS);
        $sizeBytes = strlen($json);
        $storedSchema = $this->maybeCompress($json, $sizeBytes);
        $now = CarbonImmutable::now('UTC');
        $tenantId = $this->resolveTenantId();
        $table = $this->tableName();

        $connection = $this->connection();
        $inserted = $connection->table($table)->insertOrIgnore([
            'schema_hash' => $hash,
            'tenant_id' => $tenantId,
            'form_key' => $form->id(),
            'form_class' => $form::class,
            'form_version' => $compiled['formVersion'],
            'package_version' => $this->resolvePackageVersion(),
            'format_version' => self::FORMAT_VERSION,
            'locale' => $compiled['locale'],
            'compiled_schema' => $storedSchema,
            'size_bytes' => $sizeBytes,
            'first_seen_at' => $now->toDateTimeString(),
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
        ]);

        $ttl = $cache !== null
            ? max(1, $this->readInt('form-builder.schema_history.known_hash_cache_ttl', self::DEFAULT_KNOWN_CACHE_TTL))
            : null;
        $formId = $form->id();
        $formVersion = $compiled['formVersion'];

        $finalize = function () use ($cache, $cacheKey, $ttl, $inserted, $hash, $formId, $formVersion): void {
            if ($cache !== null) {
                $cache->put($cacheKey, true, $ttl);
            }

            if ($inserted > 0) {
                $this->dispatch(new SchemaVersionArchived(
                    schemaHash: $hash,
                    formKey: $formId,
                    formVersion: $formVersion,
                ));
            }
        };

        if ($connection->transactionLevel() > 0) {
            if ($connection instanceof Connection) {
                $connection->afterCommit($finalize);
            }
        } else {
            $finalize();
        }

        return $hash;
    }

    public function find(string $schemaHash): ?ArchivedSchema
    {
        $normalized = strtolower(trim($schemaHash));
        if (preg_match(self::HASH_PATTERN, $normalized) !== 1) {
            return null;
        }

        $model = FormSchemaVersion::query()
            ->where('schema_hash', $normalized)
            ->first();

        return $model instanceof FormSchemaVersion ? ArchivedSchema::fromModel($model) : null;
    }

    /**
     * Register a table column referencing `form_schema_versions.schema_hash` to protect rows from pruning.
     */
    public function registerReferenceTable(string $table, string $column = 'schema_hash'): void
    {
        $normalizedTable = trim($table);
        $normalizedColumn = trim($column);

        if (preg_match(self::IDENTIFIER_PATTERN, $normalizedTable) !== 1) {
            throw new InvalidArgumentException("Invalid reference table identifier [{$table}].");
        }

        if (preg_match(self::IDENTIFIER_PATTERN, $normalizedColumn) !== 1) {
            throw new InvalidArgumentException("Invalid reference column identifier [{$column}].");
        }

        $this->referenceTables[$normalizedTable] = $normalizedColumn;
    }

    /**
     * @return array<string, string>
     */
    public function getReferenceTables(): array
    {
        return $this->referenceTables;
    }

    /**
     * Count archived schemas older than `$olderThanDays` that are not referenced by any registered table.
     */
    public function countUnreferenced(int $olderThanDays = 365): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subDays(max(0, $olderThanDays))->toDateTimeString();
        $connection = $this->connection();
        if (! $connection instanceof Connection) {
            throw new RuntimeException('Schema archive connection must be an instance of '.Connection::class.'.');
        }

        $schemaTable = $this->tableName();
        $activeReferences = $this->resolveActiveReferenceTables($connection);

        $query = $connection->table($schemaTable)
            ->where('first_seen_at', '<', $cutoff);

        $this->applyActiveReferenceGuards($query, $schemaTable, $activeReferences);

        return $query->count();
    }

    /**
     * Delete archived schemas older than `$olderThanDays` that are not referenced by any registered table.
     */
    public function pruneUnreferenced(int $olderThanDays = 365): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subDays(max(0, $olderThanDays))->toDateTimeString();
        $connection = $this->connection();
        if (! $connection instanceof Connection) {
            throw new RuntimeException('Schema archive connection must be an instance of '.Connection::class.'.');
        }

        $schemaTable = $this->tableName();
        $activeReferences = $this->resolveActiveReferenceTables($connection);
        $cache = $this->resolveCache();
        $totalDeleted = 0;
        /** @var int|string|null $lastId */
        $lastId = null;

        while (true) {
            $query = $connection->table($schemaTable)
                ->select(['id', 'schema_hash'])
                ->where('first_seen_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::PRUNE_CHUNK_SIZE);

            if ($lastId !== null) {
                $query->where('id', '>', $lastId);
            }

            $this->applyActiveReferenceGuards($query, $schemaTable, $activeReferences);

            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }

            $ids = [];
            $hashes = [];
            /** @var int|string|null $batchLastId */
            $batchLastId = null;

            foreach ($rows as $row) {
                if (property_exists($row, 'id') && (is_int($row->id) || is_string($row->id))) {
                    $ids[] = $row->id;
                    $batchLastId = $row->id;
                }
                if (property_exists($row, 'schema_hash') && is_string($row->schema_hash)) {
                    $hashes[] = $row->schema_hash;
                }
            }

            if ($batchLastId === null) {
                break;
            }

            $lastId = $batchLastId;

            // Forget candidate cache entries before deleting so concurrent ensure() calls fall through
            // to insertOrIgnore() rather than skipping archival on a stale warm cache hit.
            if ($cache !== null && $hashes !== []) {
                $cacheKeys = array_map(
                    static fn (string $hash): string => self::knownHashCacheKey($hash),
                    $hashes,
                );
                $cache->deleteMultiple($cacheKeys);
            }

            $deleted = $connection->transaction(function () use ($connection, $schemaTable, $ids, $activeReferences): int {
                $deleteQuery = $connection->table($schemaTable)->whereIn('id', $ids);
                $this->applyActiveReferenceGuards($deleteQuery, $schemaTable, $activeReferences);

                return $deleteQuery->delete();
            });

            $totalDeleted += $deleted;

            if ($rows->count() < self::PRUNE_CHUNK_SIZE) {
                break;
            }
        }

        return $totalDeleted;
    }

    /**
     * @return array<string, string>
     */
    private function resolveActiveReferenceTables(Connection $connection): array
    {
        $schemaBuilder = $connection->getSchemaBuilder();

        /** @var array<string, string> $activeReferences */
        $activeReferences = [];
        foreach ($this->referenceTables as $refTable => $refColumn) {
            if ($schemaBuilder->hasTable($refTable) && $schemaBuilder->hasColumn($refTable, $refColumn)) {
                $activeReferences[$refTable] = $refColumn;
            }
        }

        return $activeReferences;
    }

    /**
     * @param  array<string, string>  $activeReferences
     */
    private function applyActiveReferenceGuards(QueryBuilder $query, string $schemaTable, array $activeReferences): void
    {
        foreach ($activeReferences as $refTable => $refColumn) {
            $query->whereNotExists(static function (QueryBuilder $sub) use ($schemaTable, $refTable, $refColumn): void {
                $sub->selectRaw('1')
                    ->from($refTable)
                    ->whereColumn("{$refTable}.{$refColumn}", "{$schemaTable}.schema_hash");
            });
        }
    }

    /**
     * @return array{hash: string, formVersion: int, locale: string, archive: array<string, mixed>}
     */
    private function compileStaticPayload(AbstractForm $form): array
    {
        if (isset($this->compiledByForm[$form])) {
            return $this->compiledByForm[$form];
        }

        $container = $this->resolveContainer();
        $serializer = $this->resolveSerializer($container);
        $fallbackLocale = $this->resolveFallbackLocale();

        $effective = $serializer->resolveEffectiveSchema($form, null, [
            'user' => null,
            'record' => null,
            'form' => $form,
            'request' => null,
        ]);

        $rawNodes = $effective['rawNodes'];
        $config = $effective['config'];
        $formVersion = $effective['version'];

        $computedVariables = $this->compileComputedVariables($config);
        /** @var array<string, array<string, mixed>> $formulaAsts */
        $formulaAsts = [];
        /** @var array<string, array<string, mixed>> $conditionAsts */
        $conditionAsts = [];

        $staticNodes = $this->compileStaticNodes($rawNodes, null, $fallbackLocale, $formulaAsts, $conditionAsts);
        $hash = SchemaHasher::hashCanonical(
            nodes: $staticNodes,
            computedVariables: $computedVariables,
            formulaAsts: $formulaAsts,
            conditionAsts: $conditionAsts,
        );

        $compiled = [
            'hash' => $hash,
            'formVersion' => $formVersion,
            'locale' => $fallbackLocale,
            'archive' => [
                'nodes' => $staticNodes,
                'computedVariables' => $computedVariables,
                'formulaAsts' => $formulaAsts,
                'conditionAsts' => $conditionAsts,
            ],
        ];

        $this->compiledByForm[$form] = $compiled;

        return $compiled;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, array<string, mixed>>  $formulaAsts
     * @param  array<string, array<string, mixed>>  $conditionAsts
     * @param  list<PiiCategoryContract>  $inheritedPiiCategories
     * @return list<array<string, mixed>>
     */
    private function compileStaticNodes(
        array $nodes,
        ?string $trackingPrefix,
        string $fallbackLocale,
        array &$formulaAsts,
        array &$conditionAsts,
        array $inheritedPiiCategories = [],
    ): array {
        $compiled = [];

        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $nextPiiCategories = $inheritedPiiCategories;
                if ($node instanceof AbstractContainer) {
                    if ($node->isNotPii()) {
                        $nextPiiCategories = [];
                    } elseif ($node->getPiiCategories() !== []) {
                        $nextPiiCategories = $node->getPiiCategories();
                    }
                }

                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($trackingPrefix, $node->getName());
                    $dataKey = $node->getDataKey();
                    $compiledBlocks = [];

                    foreach ($node->getBlocks() as $block) {
                        $blockPrefix = "{$containerPath}.{$block->getType()}.{$dataKey}";
                        $visible = $block->getVisibleCondition()?->toArray();
                        if ($visible !== null) {
                            $conditionAsts["{$containerPath}.__block:{$block->getType()}"] = ['visible' => $visible];
                        }

                        $compiledBlocks[] = [
                            'type' => $block->getType(),
                            'label' => $block->getLabel(),
                            'description' => $block->getDescription(),
                            'icon' => $block->getIcon(),
                            'maxInstances' => $block->getMaxInstances(),
                            'canSee' => $this->extractCanSeeMarker($block),
                            'conditions' => ['visible' => $visible],
                            'children' => $this->compileStaticNodes($block->getSchema(), $blockPrefix, $fallbackLocale, $formulaAsts, $conditionAsts, $nextPiiCategories),
                        ];
                    }

                    $compiled[] = [
                        'nodeType' => 'container',
                        'component' => $node->getComponent(),
                        'name' => $node->getName(),
                        'path' => $containerPath,
                        'canSee' => $this->extractCanSeeMarker($node),
                        'blocks' => $compiledBlocks,
                    ];

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($trackingPrefix, $node->getName());
                    $compiled[] = [
                        'nodeType' => 'container',
                        'component' => $node->getComponent(),
                        'name' => $node->getName(),
                        'path' => $containerPath,
                        'canSee' => $this->extractCanSeeMarker($node),
                        'children' => $this->compileStaticNodes(
                            [...$node->getChildren(), ...$node->getPivotSchema()],
                            $containerPath,
                            $fallbackLocale,
                            $formulaAsts,
                            $conditionAsts,
                            $nextPiiCategories,
                        ),
                    ];

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;
                $containerPath = $groupPrefix !== null && $groupPrefix !== ''
                    ? $nextPrefix
                    : CapabilityAllowlistCollector::joinPath($trackingPrefix, $node->getName());

                $compiled[] = [
                    'nodeType' => 'container',
                    'component' => $node instanceof AbstractContainer ? $node->getComponent() : 'container',
                    'name' => $node->getName(),
                    'path' => $containerPath,
                    'canSee' => $this->extractCanSeeMarker($node),
                    'children' => $this->compileStaticNodes(
                        $node->getChildren(),
                        $nextPrefix,
                        $fallbackLocale,
                        $formulaAsts,
                        $conditionAsts,
                        $nextPiiCategories,
                    ),
                ];

                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                $displayPath = CapabilityAllowlistCollector::joinPath($trackingPrefix, $node->getName());
                $compiled[] = [
                    'nodeType' => 'display',
                    'component' => $node->getComponent(),
                    'name' => $node->getName(),
                    'path' => $displayPath,
                    'canSee' => $this->extractCanSeeMarker($node),
                ];

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $fieldPath = CapabilityAllowlistCollector::joinPath($trackingPrefix, $node->getName());
            $compiledNode = [
                'nodeType' => 'field',
                'component' => $node->getComponent(),
                'name' => $node->getName(),
                'path' => $fieldPath,
                'canSee' => $this->extractCanSeeMarker($node),
            ];

            if ($node instanceof AbstractField) {
                $this->attachStaticPresentation($compiledNode, $node, $fallbackLocale);
                $this->attachStaticPrivacy($compiledNode, $node, $inheritedPiiCategories);
                $this->attachFieldFormulaAndConditions($compiledNode, $node, $fieldPath, $formulaAsts, $conditionAsts);
            }

            if ($node instanceof AbstractOptionField && $node->getOptions() !== []) {
                $compiledNode['options'] = array_map(
                    static fn (OptionItem $item): array => $item->toArray(),
                    $node->getOptions(),
                );
            }

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                $detailInherited = $node->isNotPii()
                    ? []
                    : ($node->getPiiCategories() !== [] ? $node->getPiiCategories() : $inheritedPiiCategories);
                $compiledNode['props'] = [
                    'expandableDetailSchema' => $this->compileStaticNodes(
                        $node->getExpandableDetailSchema(),
                        $fieldPath,
                        $fallbackLocale,
                        $formulaAsts,
                        $conditionAsts,
                        $detailInherited,
                    ),
                ];
            }

            $compiled[] = $compiledNode;
        }

        return $compiled;
    }

    /**
     * Persist compact privacy metadata matching `SubmissionsPrivacyResource::collectArchivedNodePrivacy()`.
     * Non-PII fields remain unchanged with no `privacy` key.
     *
     * @param  array<string, mixed>  $compiledNode
     * @param  list<PiiCategoryContract>  $inheritedPiiCategories
     */
    private function attachStaticPrivacy(array &$compiledNode, AbstractField $node, array $inheritedPiiCategories): void
    {
        if ($node->isNotPii()) {
            return;
        }

        $ownCategories = $node->getPiiCategories();
        $effectiveCategories = $ownCategories !== [] ? $ownCategories : $inheritedPiiCategories;
        $isSubjectId = $node->isSubjectIdentifier();

        if ($effectiveCategories === [] && ! $isSubjectId) {
            return;
        }

        $categoryKeys = [];
        foreach ($effectiveCategories as $category) {
            $key = $category->key();
            if (! in_array($key, $categoryKeys, true)) {
                $categoryKeys[] = $key;
            }
        }
        sort($categoryKeys, SORT_STRING);

        $compiledNode['privacy'] = [
            'pii' => true,
            'categories' => $categoryKeys,
        ];
    }

    /**
     * @param  array<string, mixed>  $compiledNode
     */
    private function attachStaticPresentation(array &$compiledNode, AbstractField $node, string $fallbackLocale): void
    {
        $translate = $node->shouldTranslateLabel();
        $fields = [
            'label' => $node->getLabel(),
            'placeholder' => $node->getPlaceholder(),
            'hint' => $node->getHint(),
            'tooltip' => $node->getTooltip(),
        ];

        foreach ($fields as $key => $rawValue) {
            if ($rawValue === null) {
                continue;
            }

            if ($translate) {
                $compiledNode["{$key}Key"] = $rawValue;
                $compiledNode[$key] = $this->translateInLocale($rawValue, $fallbackLocale);
            } else {
                $compiledNode[$key] = $rawValue;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $compiledNode
     * @param  array<string, array<string, mixed>>  $formulaAsts
     * @param  array<string, array<string, mixed>>  $conditionAsts
     */
    private function attachFieldFormulaAndConditions(
        array &$compiledNode,
        AbstractField $node,
        string $fieldPath,
        array &$formulaAsts,
        array &$conditionAsts,
    ): void {
        $formula = $node->getFormula();
        if ($formula !== null && trim($formula) !== '') {
            $ast = $this->resolveFormulaParser()->parse($formula);
            $formulaAsts[$fieldPath] = [
                'expression' => $formula,
                'ast' => $ast->toArray(),
                'dependencies' => $ast->getDependencies(),
            ];
        }

        $defaultFrom = $node->getDefaultFrom();
        if ($defaultFrom !== null && $defaultFrom['kind'] === 'formula') {
            $ast = $this->resolveFormulaParser()->parse($defaultFrom['expression']);
            $formulaAsts["{$fieldPath}.__defaultFrom"] = [
                'expression' => $defaultFrom['expression'],
                'ast' => $ast->toArray(),
                'dependencies' => $ast->getDependencies(),
            ];
        }

        $conditionsMethod = new ReflectionMethod($node, 'serializeConditions');
        $conditions = $conditionsMethod->invoke($node);
        if (
            is_array($conditions)
            && (
                ($conditions['visible'] ?? null) !== null
                || ($conditions['disabled'] ?? null) !== null
                || ($conditions['readonly'] ?? null) !== null
                || ($conditions['required'] ?? null) !== null
            )
        ) {
            /** @var array<string, mixed> $conditions */
            $conditionAsts[$fieldPath] = $conditions;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function compileComputedVariables(FormConfig $config): array
    {
        $rawVariables = $config->getComputedVariables();
        if ($rawVariables === []) {
            return [];
        }

        ksort($rawVariables, SORT_STRING);
        $parser = $this->resolveFormulaParser();
        $compiled = [];

        foreach ($rawVariables as $name => $expression) {
            $ast = $parser->parse($expression);
            $compiled[] = [
                'name' => $name,
                'expression' => $expression,
                'ast' => $ast->toArray(),
                'dependencies' => $ast->getDependencies(),
            ];
        }

        return $compiled;
    }

    /**
     * @return bool|array{closure: true}|array{ability: string}
     */
    private function extractCanSeeMarker(object $node): bool|array
    {
        /** @var bool|array{closure: true}|array{ability: string} $marker */
        $marker = true;

        foreach (['canSeeRule', 'canSee'] as $propertyName) {
            if (! property_exists($node, $propertyName)) {
                continue;
            }

            $property = new ReflectionProperty($node, $propertyName);
            $rule = $property->isInitialized($node) ? $property->getValue($node) : null;

            if ($rule === false) {
                return false;
            }

            if ($rule === true) {
                continue;
            }

            if (is_string($rule) && trim($rule) !== '' && $marker === true) {
                $marker = ['ability' => trim($rule)];

                continue;
            }

            $marker = ['closure' => true];
        }

        return $marker;
    }

    private function maybeCompress(string $json, int $sizeBytes): string
    {
        if (! $this->readBool('form-builder.schema_history.compress', true)) {
            return $json;
        }

        if ($sizeBytes <= self::COMPRESSION_THRESHOLD_BYTES) {
            return $json;
        }

        $compressed = gzencode($json, 6);
        if ($compressed === false) {
            return $json;
        }

        return 'gz:'.base64_encode($compressed);
    }

    private function tableName(): string
    {
        $configured = $this->resolveConfig()?->get('form-builder.schema_history.table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }

    private function resolveSerializer(Container $container): SchemaSerializer
    {
        if ($this->serializer !== null) {
            return $this->serializer;
        }

        return $container->bound(SchemaSerializer::class)
            ? $container->make(SchemaSerializer::class)
            : new SchemaSerializer($container);
    }

    private function resolveFormulaParser(): FormulaParser
    {
        $container = $this->resolveContainer();

        return $container->bound(FormulaParser::class)
            ? $container->make(FormulaParser::class)
            : new FormulaParser;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if ($this->config !== null) {
            return $this->config;
        }

        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return null;
        }

        return $container->make('config');
    }

    private function resolveCache(): ?CacheRepository
    {
        if ($this->cacheFactory !== null) {
            return $this->cacheFactory->store();
        }

        $container = $this->resolveContainer();
        if (! $container->bound('cache')) {
            return null;
        }

        return $container->make('cache')->store();
    }

    private function connection(): ConnectionInterface
    {
        return (new FormSchemaVersion)->getConnection();
    }

    private function resolveTenantId(): ?string
    {
        $container = $this->resolveContainer();
        $tenantContext = $container->bound(TenantContext::class)
            ? $container->make(TenantContext::class)
            : new TenantContext($container);

        return $tenantContext->resolveNormalized(enforceStrict: false);
    }

    private function resolveFallbackLocale(): string
    {
        $configured = $this->resolveConfig()?->get('app.fallback_locale', 'en');

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'en';
    }

    private function translateInLocale(string $key, string $locale): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('translator')) {
            return $key;
        }

        $translated = $container->make('translator')->get($key, [], $locale);

        return is_string($translated) ? $translated : $key;
    }

    private function resolvePackageVersion(): string
    {
        try {
            if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('eidos/laravel-forms')) {
                $version = InstalledVersions::getPrettyVersion('eidos/laravel-forms');
                if (is_string($version) && trim($version) !== '') {
                    return Str::substr(trim($version), 0, 32);
                }
            }
        } catch (Throwable) {
            // Fall through to default dev version string.
        }

        return 'dev';
    }

    private function readBool(string $key, bool $default): bool
    {
        $value = $this->resolveConfig()?->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function readInt(string $key, int $default): int
    {
        $value = $this->resolveConfig()?->get($key, $default);
        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : $default;
    }

    private function dispatch(object $event): void
    {
        $container = $this->resolveContainer();
        if (! $container->bound('events')) {
            return;
        }

        $container->make('events')->dispatch($event);
    }
}
