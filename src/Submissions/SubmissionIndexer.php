<?php

declare(strict_types=1);

namespace Eidos\Forms\Submissions;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Exceptions\InvalidInboxProjectionException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Privacy\Sensitivity;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Str;
use ReflectionProperty;

final class SubmissionIndexer
{
    public const DEFAULT_MAX_SEARCH_LENGTH = 20000;

    public function __construct(
        private readonly ?int $maxSearchLength = null,
    ) {}

    /**
     * Assert that a field is safe to project into plaintext `index_data` or `search_text`.
     *
     * @param  list<PiiCategoryContract>  $inheritedCategories
     *
     * @throws InvalidInboxProjectionException
     */
    public static function assertProjectable(
        FieldContract $field,
        bool $requireLiteralTrueCanSee = false,
        bool $ancestorHasRestrictedCanSee = false,
        array $inheritedCategories = [],
    ): void {
        $path = $field->getPath();

        if ($field->isEncrypted()) {
            throw InvalidInboxProjectionException::forField($path, 'encrypted fields cannot be projected.');
        }

        if ($field->isRedacted()) {
            throw InvalidInboxProjectionException::forField($path, 'redacted fields cannot be projected.');
        }

        if ($field->isSensitive()) {
            throw InvalidInboxProjectionException::forField($path, 'sensitive fields cannot be projected.');
        }

        if ($field instanceof PasswordInput) {
            throw InvalidInboxProjectionException::forField($path, 'password fields cannot be projected.');
        }

        if ($field instanceof FileUpload) {
            throw InvalidInboxProjectionException::forField($path, 'file upload fields cannot be projected.');
        }

        $notPii = method_exists($field, 'isNotPii') && $field->isNotPii() === true;

        /** @var list<mixed> $categories */
        $categories = [];
        if (! $notPii) {
            if (method_exists($field, 'getPiiCategories')) {
                $rawCategories = $field->getPiiCategories();
                if (is_array($rawCategories)) {
                    $categories = array_values($rawCategories);
                }
            }

            if ($categories === [] && method_exists($field, 'getPiiCategory')) {
                $single = $field->getPiiCategory();
                if ($single !== null) {
                    $categories[] = $single;
                }
            }

            if ($categories === [] && $inheritedCategories !== []) {
                $categories = $inheritedCategories;
            }
        }

        foreach ($categories as $category) {
            if ($category instanceof PiiCategoryContract) {
                $sensitivity = $category->sensitivity();
                if ($sensitivity === Sensitivity::Special || $sensitivity === Sensitivity::Sensitive) {
                    throw InvalidInboxProjectionException::forField(
                        $path,
                        "fields tagged with [{$sensitivity->value}] PII category [{$category->key()}] cannot be projected.",
                    );
                }
            }
        }

        if ($requireLiteralTrueCanSee) {
            if ($ancestorHasRestrictedCanSee || self::hasRestrictedCanSee($field)) {
                throw InvalidInboxProjectionException::forField(
                    $path,
                    'searchableInInbox() requires literal canSee(true) on the field and all enclosing containers.',
                );
            }
        }
    }

    /**
     * Build both projection metadata and `index_data` / `search_text` values for a form submission.
     *
     * @param  array<string, mixed>  $values
     * @param  list<NodeContract>|null  $nodes
     * @return array{
     *     indexData: array<string, mixed>|null,
     *     searchText: string|null,
     *     filterablePaths: list<string>,
     *     searchablePaths: list<string>,
     *     inboxColumns: list<array{path: string, label: string|null, order: int}>,
     * }
     */
    public function index(AbstractForm $form, array $values, ?array $nodes = null): array
    {
        $resolvedNodes = $nodes ?? $form->resolvedSchema();
        $metadata = $this->extractMetadata($resolvedNodes);
        $built = $this->buildIndexFromMetadata($metadata, $values, $this->resolveMaxSearchLength());

        return [
            'indexData' => $built['index_data'],
            'searchText' => $built['search_text'],
            'filterablePaths' => array_keys($metadata['filterable']),
            'searchablePaths' => array_keys($metadata['searchable']),
            'inboxColumns' => array_map(
                static fn (array $col): array => [
                    'path' => $col['path'],
                    'label' => $col['label'],
                    'order' => $col['order'],
                ],
                $metadata['columns'],
            ),
        ];
    }

    /**
     * Compute plaintext `index_data` and `search_text` from resolved schema nodes and values.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @return array{index_data: array<string, mixed>|null, search_text: string|null}
     */
    public function buildIndex(array $nodes, array $values, ?int $maxSearchLength = null): array
    {
        $metadata = $this->extractMetadata($nodes);
        $resolvedMax = $maxSearchLength !== null ? max(1, $maxSearchLength) : $this->resolveMaxSearchLength();

        return $this->buildIndexFromMetadata($metadata, $values, $resolvedMax);
    }

    /**
     * Walk schema nodes, validate every projected field, and return inbox projection metadata.
     *
     * @param  list<NodeContract>  $nodes
     * @return array{
     *     filterable: array<string, FieldContract>,
     *     searchable: array<string, FieldContract>,
     *     columns: list<array{path: string, label: string|null, order: int, field: FieldContract}>,
     *     fieldAncestors: array<string, list<object>>,
     * }
     */
    public function extractMetadata(array $nodes): array
    {
        /** @var array<string, FieldContract> $filterable */
        $filterable = [];
        /** @var array<string, FieldContract> $searchable */
        $searchable = [];
        /** @var list<array{path: string, label: string|null, order: int, idx: int, field: FieldContract}> $columns */
        $columns = [];
        /** @var array<string, list<object>> $fieldAncestors */
        $fieldAncestors = [];
        $sequence = 0;

        $this->walkNodes(
            nodes: $nodes,
            prefix: null,
            ancestors: [],
            ancestorHasRestrictedCanSee: false,
            filterable: $filterable,
            searchable: $searchable,
            columns: $columns,
            fieldAncestors: $fieldAncestors,
            sequence: $sequence,
        );

        usort(
            $columns,
            static fn (array $a, array $b): int => [$a['order'], $a['idx']] <=> [$b['order'], $b['idx']],
        );

        return [
            'filterable' => $filterable,
            'searchable' => $searchable,
            'columns' => array_map(
                static fn (array $col): array => [
                    'path' => $col['path'],
                    'label' => $col['label'],
                    'order' => $col['order'],
                    'field' => $col['field'],
                ],
                $columns,
            ),
            'fieldAncestors' => $fieldAncestors,
        ];
    }

    public static function hasRestrictedCanSee(object $node): bool
    {
        foreach (['canSeeRule', 'canSee'] as $propertyName) {
            if (! property_exists($node, $propertyName)) {
                continue;
            }

            $property = new ReflectionProperty($node, $propertyName);
            if (! $property->isInitialized($node) || $property->getValue($node) !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{
     *     filterable: array<string, FieldContract>,
     *     searchable: array<string, FieldContract>,
     *     columns: list<array{path: string, label: string|null, order: int, field: FieldContract}>,
     *     fieldAncestors: array<string, list<object>>,
     * }  $metadata
     * @param  array<string, mixed>  $values
     * @return array{index_data: array<string, mixed>|null, search_text: string|null}
     */
    private function buildIndexFromMetadata(array $metadata, array $values, int $maxSearchLength): array
    {
        /** @var array<string, mixed> $indexData */
        $indexData = [];

        foreach ($metadata['filterable'] as $path => $field) {
            if (! PathResolver::exists($values, $path)) {
                continue;
            }

            $value = $this->normalizeProjectedValue($field, PathResolver::get($values, $path), $path);
            $indexData[$path] = $value;
        }

        /** @var list<string> $searchParts */
        $searchParts = [];

        foreach ($metadata['searchable'] as $path => $field) {
            if (! PathResolver::exists($values, $path)) {
                continue;
            }

            $value = $this->normalizeProjectedValue($field, PathResolver::get($values, $path), $path);
            $this->collectSearchTerms($value, $searchParts);
        }

        $searchText = null;
        if ($searchParts !== []) {
            $joined = implode(' ', $searchParts);
            $collapsed = preg_replace('/\s+/u', ' ', $joined);
            $normalized = trim(is_string($collapsed) ? $collapsed : $joined);

            if ($normalized !== '') {
                $searchText = Str::substr($normalized, 0, $maxSearchLength, 'UTF-8');
            }
        }

        return [
            'index_data' => $indexData === [] ? null : $indexData,
            'search_text' => $searchText,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<object>  $ancestors
     * @param  array<string, FieldContract>  $filterable
     * @param  array<string, FieldContract>  $searchable
     * @param  list<array{path: string, label: string|null, order: int, idx: int, field: FieldContract}>  $columns
     * @param  array<string, list<object>>  $fieldAncestors
     * @param  list<PiiCategoryContract>  $inheritedCategories
     */
    private function walkNodes(
        array $nodes,
        ?string $prefix,
        array $ancestors,
        bool $ancestorHasRestrictedCanSee,
        array &$filterable,
        array &$searchable,
        array &$columns,
        array &$fieldAncestors,
        int &$sequence,
        array $inheritedCategories = [],
    ): void {
        foreach ($nodes as $node) {
            $restrictedCanSee = $ancestorHasRestrictedCanSee || self::hasRestrictedCanSee($node);
            $nodeCategories = $inheritedCategories;
            if ($node instanceof AbstractContainer) {
                if ($node->isNotPii()) {
                    $nodeCategories = [];
                } elseif ($node->getPiiCategories() !== []) {
                    $nodeCategories = $node->getPiiCategories();
                }
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $dataKey = $node->getDataKey();

                foreach ($node->getBlocks() as $block) {
                    $blockRestricted = $restrictedCanSee || self::hasRestrictedCanSee($block);
                    $blockPrefix = "{$containerPath}.{$block->getType()}.{$dataKey}";

                    $this->walkNodes(
                        nodes: $block->getSchema(),
                        prefix: $blockPrefix,
                        ancestors: [...$ancestors, $node, $block],
                        ancestorHasRestrictedCanSee: $blockRestricted,
                        filterable: $filterable,
                        searchable: $searchable,
                        columns: $columns,
                        fieldAncestors: $fieldAncestors,
                        sequence: $sequence,
                        inheritedCategories: $nodeCategories,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());

                $this->walkNodes(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    prefix: $containerPath,
                    ancestors: [...$ancestors, $node],
                    ancestorHasRestrictedCanSee: $restrictedCanSee,
                    filterable: $filterable,
                    searchable: $searchable,
                    columns: $columns,
                    fieldAncestors: $fieldAncestors,
                    sequence: $sequence,
                    inheritedCategories: $nodeCategories,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkNodes(
                    nodes: $node->getChildren(),
                    prefix: $nextPrefix,
                    ancestors: [...$ancestors, $node],
                    ancestorHasRestrictedCanSee: $restrictedCanSee,
                    filterable: $filterable,
                    searchable: $searchable,
                    columns: $columns,
                    fieldAncestors: $fieldAncestors,
                    sequence: $sequence,
                    inheritedCategories: $nodeCategories,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($path === '') {
                continue;
            }

            $isInboxColumn = method_exists($node, 'isInboxColumn') && $node->isInboxColumn() === true;
            $isFilterable = $isInboxColumn || (method_exists($node, 'isFilterableInInbox') && $node->isFilterableInInbox() === true);
            $isSearchable = method_exists($node, 'isSearchableInInbox') && $node->isSearchableInInbox() === true;

            if (! $isFilterable && ! $isSearchable) {
                continue;
            }

            self::assertProjectable(
                field: $node,
                requireLiteralTrueCanSee: $isSearchable,
                ancestorHasRestrictedCanSee: $ancestorHasRestrictedCanSee,
                inheritedCategories: $inheritedCategories,
            );

            $fieldAncestors[$path] = $ancestors;

            if ($isFilterable) {
                $filterable[$path] = $node;
            }

            if ($isInboxColumn) {
                $rawLabel = method_exists($node, 'getInboxColumnLabel') ? $node->getInboxColumnLabel() : null;
                $rawOrder = method_exists($node, 'getInboxColumnOrder') ? $node->getInboxColumnOrder() : 0;

                $columns[] = [
                    'path' => $path,
                    'label' => is_string($rawLabel) && $rawLabel !== '' ? $rawLabel : null,
                    'order' => is_int($rawOrder) ? $rawOrder : 0,
                    'idx' => $sequence++,
                    'field' => $node,
                ];
            }

            if ($isSearchable) {
                $searchable[$path] = $node;
            }
        }
    }

    private function normalizeProjectedValue(FieldContract $field, mixed $value, string $path): mixed
    {
        if (FieldEncryption::containsMarker($value)) {
            throw InvalidInboxProjectionException::forField($path, 'encrypted envelope values cannot be projected.');
        }

        $cast = $field->getCast();
        if ($cast !== null && is_object($value)) {
            $value = $cast->toFrontend($value);
        }

        if (FieldEncryption::containsMarker($value)) {
            throw InvalidInboxProjectionException::forField($path, 'encrypted envelope values cannot be projected.');
        }

        return $value;
    }

    /**
     * @param  list<string>  $parts
     */
    private function collectSearchTerms(mixed $value, array &$parts): void
    {
        if ($value === null) {
            return;
        }

        if (is_bool($value)) {
            $parts[] = $value ? 'true' : 'false';

            return;
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            $trimmed = trim((string) $value);
            if ($trimmed !== '') {
                $parts[] = $trimmed;
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collectSearchTerms($item, $parts);
            }
        }
    }

    private function resolveMaxSearchLength(): int
    {
        if ($this->maxSearchLength !== null) {
            return max(1, $this->maxSearchLength);
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_MAX_SEARCH_LENGTH;
        }

        $configured = $container->make('config')->get('form-builder.submissions.search.max_length', self::DEFAULT_MAX_SEARCH_LENGTH);
        if (is_int($configured) && $configured > 0) {
            return $configured;
        }

        return is_numeric($configured) && (int) $configured > 0
            ? (int) $configured
            : self::DEFAULT_MAX_SEARCH_LENGTH;
    }
}
