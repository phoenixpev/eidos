<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use Closure;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Enums\SearchMode;
use Eidos\Forms\Exceptions\InvalidOptionProviderException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;

final readonly class EloquentOptionProvider implements OptionProviderContract
{
    private const COLUMN_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?\z/';

    private const SEGMENT_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*\z/';

    /** @var list<string> */
    private array $searchColumns;

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $searchColumns
     * @param  (Closure(Builder<Model>, OptionContext|null): mixed)|null  $scope
     * @param  (Closure(Model): string)|null  $labelResolver
     * @param  (Closure(Model): ?string)|null  $descriptionResolver
     * @param  (Closure(Model): ?string)|null  $iconResolver
     * @param  (Closure(Model): array<string, mixed>)|null  $metaResolver
     * @param  (Closure(Model): ?string)|null  $groupResolver
     * @param  list<string>  $relations
     * @param  list<array{field: string, column: string, apply: (Closure(Builder<Model>, mixed, OptionContext|null): void)|null, required: bool}>  $dependencies
     * @param  list<array{column: string, direction: 'asc'|'desc'}>  $orders
     * @param  (Closure(Model, ?Authenticatable): bool)|null  $authorizeEach
     * @param  list<string>|null  $fluentSearchPaths
     */
    public function __construct(
        private string $modelClass,
        private string $labelColumn,
        private ?string $valueColumn = null,
        array $searchColumns = [],
        private ?string $descriptionColumn = null,
        private ?Closure $scope = null,
        private SearchMode $searchMode = SearchMode::Contains,
        private ?Closure $labelResolver = null,
        private ?Closure $descriptionResolver = null,
        private ?Closure $iconResolver = null,
        private ?Closure $metaResolver = null,
        private ?Closure $groupResolver = null,
        private array $relations = [],
        private array $dependencies = [],
        private array $orders = [],
        private ?Closure $authorizeEach = null,
        private ?int $maxPerPageLimit = null,
        private ?array $fluentSearchPaths = null,
        private bool $fluent = false,
    ) {
        if (! class_exists($this->modelClass) || ! is_subclass_of($this->modelClass, Model::class)) {
            throw new InvalidArgumentException("Model class [{$this->modelClass}] must be an Eloquent Model.");
        }

        if (! (new ReflectionClass($this->modelClass))->isInstantiable()) {
            throw new InvalidArgumentException("Model class [{$this->modelClass}] must be instantiable.");
        }

        $this->assertSafeColumn($this->labelColumn, 'label');

        if ($this->valueColumn !== null) {
            $this->assertSafeColumn($this->valueColumn, 'value');
        }

        if ($this->descriptionColumn !== null) {
            $this->assertSafeColumn($this->descriptionColumn, 'description');
        }

        $normalizedSearchColumns = [];
        foreach ($searchColumns as $column) {
            $this->assertSafeColumn($column, 'search');
            $normalizedSearchColumns[] = $column;
        }

        $this->searchColumns = $normalizedSearchColumns === []
            ? [$this->labelColumn]
            : array_values(array_unique($normalizedSearchColumns));
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public static function for(string $modelClass): self
    {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException("Model class [{$modelClass}] must be an Eloquent Model.");
        }

        if (! (new ReflectionClass($modelClass))->isInstantiable()) {
            throw new InvalidArgumentException("Model class [{$modelClass}] must be instantiable.");
        }

        $model = new $modelClass;
        $keyName = $model->getKeyName();
        if (preg_match(self::COLUMN_PATTERN, $keyName) !== 1) {
            throw new InvalidOptionProviderException("Model [{$modelClass}] key column [{$keyName}] is invalid.");
        }

        return new self(
            modelClass: $modelClass,
            labelColumn: $keyName,
            fluent: true,
        );
    }

    /**
     * @param  list<string>  $columns
     */
    public function searchIn(array $columns): self
    {
        $model = new $this->modelClass;
        $validated = [];
        foreach ($columns as $path) {
            $this->validateSearchPath($model, $path);
            if (! in_array($path, $validated, true)) {
                $validated[] = $path;
            }
        }

        return $this->copyWith(fluentSearchPaths: $validated);
    }

    public function searchMode(SearchMode $mode): self
    {
        return $this->copyWith(searchMode: $mode);
    }

    /**
     * @param  string|(Closure(Model): string)  $label
     */
    public function labelUsing(string|Closure $label): self
    {
        if (is_string($label)) {
            $this->assertSafeColumn($label, 'label');

            return $this->copyWith(labelColumn: $label, labelResolver: null, clearLabelResolver: true);
        }

        return $this->copyWith(labelResolver: $label);
    }

    /**
     * @param  string|(Closure(Model): ?string)  $description
     */
    public function descriptionUsing(string|Closure $description): self
    {
        if (is_string($description)) {
            $this->assertSafeColumn($description, 'description');

            return $this->copyWith(descriptionColumn: $description, descriptionResolver: null, clearDescriptionResolver: true);
        }

        return $this->copyWith(descriptionResolver: $description);
    }

    public function valueUsing(string $column): self
    {
        $this->assertSafeColumn($column, 'value');

        return $this->copyWith(valueColumn: $column);
    }

    /**
     * @param  Closure(Model): ?string  $icon
     */
    public function iconUsing(Closure $icon): self
    {
        return $this->copyWith(iconResolver: $icon);
    }

    /**
     * @param  Closure(Model): array<string, mixed>  $meta
     */
    public function metaUsing(Closure $meta): self
    {
        return $this->copyWith(metaResolver: $meta);
    }

    /**
     * @param  Closure(Model): ?string  $group
     */
    public function groupUsing(Closure $group): self
    {
        return $this->copyWith(groupResolver: $group);
    }

    /**
     * @param  list<string>  $relations
     */
    public function with(array $relations): self
    {
        $normalized = [];
        foreach ($relations as $relation) {
            foreach (explode('.', $relation) as $segment) {
                if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
                    throw new InvalidOptionProviderException("Invalid relation path [{$relation}] for [{$this->modelClass}].");
                }
            }

            if (! in_array($relation, $normalized, true)) {
                $normalized[] = $relation;
            }
        }

        return $this->copyWith(relations: $normalized);
    }

    /**
     * @param  Closure(Builder<Model>, OptionContext|null): mixed  $scope
     */
    public function scope(Closure $scope): self
    {
        return $this->copyWith(scope: $scope);
    }

    /**
     * @param  (Closure(Builder<Model>, mixed, OptionContext|null): void)|null  $apply
     */
    public function dependency(string $field, string $column, ?Closure $apply = null, bool $required = false): self
    {
        $this->assertSafeColumn($column, 'dependency');

        $dependencies = $this->dependencies;
        $dependencies[] = [
            'field' => $field,
            'column' => $column,
            'apply' => $apply,
            'required' => $required,
        ];

        return $this->copyWith(dependencies: $dependencies);
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->assertSafeColumn($column, 'orderBy');
        $normalizedDirection = strtolower(trim($direction));
        if ($normalizedDirection !== 'asc' && $normalizedDirection !== 'desc') {
            throw new InvalidArgumentException("Invalid order direction [{$direction}]. Expected 'asc' or 'desc'.");
        }

        $orders = $this->orders;
        $orders[] = [
            'column' => $column,
            'direction' => $normalizedDirection,
        ];

        return $this->copyWith(orders: $orders);
    }

    /**
     * @param  Closure(Model, ?Authenticatable): bool  $gate
     */
    public function authorizeEach(Closure $gate): self
    {
        return $this->copyWith(authorizeEach: $gate);
    }

    public function maxPerPage(int $max): self
    {
        return $this->copyWith(maxPerPageLimit: max(1, $max));
    }

    /**
     * @return class-string<Model>
     */
    public function getModelClass(): string
    {
        return $this->modelClass;
    }

    public function getSearchMode(): SearchMode
    {
        return $this->searchMode;
    }

    /**
     * @return list<string>
     */
    public function getSearchColumns(): array
    {
        return $this->fluentSearchPaths ?? $this->searchColumns;
    }

    public function hasExplicitScope(): bool
    {
        return $this->scope !== null;
    }

    public function search(OptionQuery $query): OptionCollection
    {
        $page = max(1, $query->page);
        $maxPerPage = $this->maxPerPageLimit ?? $this->configInt('form-builder.option_providers.max_per_page', 50);
        $perPage = max(1, min($query->perPage, max(1, $maxPerPage)));
        $offset = $page > 1 ? (($page - 1) > intdiv(PHP_INT_MAX, $perPage) ? PHP_INT_MAX : ($page - 1) * $perPage) : 0;

        $context = $query->context;
        if ($this->fluent && $context === null) {
            $context = new OptionContext(
                dependencies: $query->dependencies,
                locale: $query->locale,
            );
        }

        $dependencies = $query->dependencies !== []
            ? $query->dependencies
            : ($context->dependencies ?? []);

        $model = new $this->modelClass;
        $valueColumn = $this->resolveValueColumn($model);
        $builder = $this->newScopedQuery($model, $context);

        if (! $this->applyDependencies($builder, $dependencies, $context)) {
            return OptionCollection::empty($perPage);
        }

        $maxSearchLength = $this->configInt('form-builder.option_providers.max_search_length', 100);
        $search = trim($query->search);
        if ($maxSearchLength > 0 && Str::length($search) > $maxSearchLength) {
            $search = Str::substr($search, 0, $maxSearchLength);
        }

        if ($search !== '') {
            $this->applySearch($builder, $model, $search);
        }

        if ($this->relations !== []) {
            $builder->with($this->relations);
        }

        $total = (clone $builder)->getQuery()->getCountForPagination();
        if ($offset >= $total) {
            return new OptionCollection(
                items: [],
                currentPage: $page,
                perPage: $perPage,
                hasMore: false,
                total: $total,
            );
        }

        if ($this->shouldRestrictSelectColumns() && $builder->getQuery()->columns === null) {
            $builder->select($this->selectColumns($valueColumn));
        }

        $this->applyOrders($builder);

        $rows = $builder
            ->offset($offset)
            ->limit($perPage)
            ->get();

        $actor = $context?->user;
        $items = [];
        foreach ($rows as $row) {
            if ($this->authorizeEach !== null && ! ($this->authorizeEach)($row, $actor)) {
                continue;
            }

            $items[] = $this->toOptionItem($row, $valueColumn);
        }

        return new OptionCollection(
            items: $items,
            currentPage: $page,
            perPage: $perPage,
            hasMore: ($total - $offset) > $perPage,
            total: $total,
        );
    }

    /**
     * @param  array<int, int|string>  $values
     * @return list<OptionItem>
     */
    public function resolveSelected(array $values, OptionContext $context): array
    {
        if ($values === []) {
            return [];
        }

        $maxResolve = $this->configInt('form-builder.option_providers.max_resolve_values', 200);
        if ($maxResolve > 0 && count($values) > $maxResolve) {
            $values = array_slice($values, 0, $maxResolve);
        }

        $model = new $this->modelClass;
        $valueColumn = $this->resolveValueColumn($model);
        $isIntPrimaryKey = $this->isIntPrimaryKey($model, $valueColumn);
        $queryValues = $this->prepareQueryValues($values, $isIntPrimaryKey, skipInvalid: true);
        if ($queryValues === null || $queryValues === []) {
            return [];
        }

        $builder = $this->newScopedQuery($model, $context);
        if (! $this->applyDependencies($builder, $context->dependencies, $context)) {
            return [];
        }

        $builder->whereIn($valueColumn, $queryValues);

        if ($this->relations !== []) {
            $builder->with($this->relations);
        }

        if ($this->shouldRestrictSelectColumns() && $builder->getQuery()->columns === null) {
            $builder->select($this->selectColumns($valueColumn));
        }

        $rows = $builder->get();

        /** @var array<string, OptionItem> $byValue */
        $byValue = [];
        foreach ($rows as $row) {
            if ($this->authorizeEach !== null && ! ($this->authorizeEach)($row, $context->user)) {
                continue;
            }

            $item = $this->toOptionItem($row, $valueColumn);
            $key = $this->valueKey($item->value);
            if (! array_key_exists($key, $byValue)) {
                $byValue[$key] = $item;
            }
        }

        $resolved = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($values as $value) {
            $item = $this->lookupByTypedValue($byValue, $value);
            if ($item === null) {
                continue;
            }

            $itemKey = $this->valueKey($item->value);
            if (array_key_exists($itemKey, $seen)) {
                continue;
            }

            $seen[$itemKey] = true;
            $resolved[] = $item;
        }

        return $resolved;
    }

    /**
     * @param  array<int, int|string>  $values
     */
    public function validateValues(array $values, OptionContext $context): bool
    {
        if ($values === []) {
            return true;
        }

        $model = new $this->modelClass;
        $valueColumn = $this->resolveValueColumn($model);
        $isIntPrimaryKey = $this->isIntPrimaryKey($model, $valueColumn);
        $queryValues = $this->prepareQueryValues($values, $isIntPrimaryKey, skipInvalid: false);
        if ($queryValues === null) {
            return false;
        }

        $valueAttribute = $this->attributeName($valueColumn);
        $builder = $this->newScopedQuery($model, $context);
        if (! $this->applyDependencies($builder, $context->dependencies, $context)) {
            return false;
        }

        $builder->whereIn($valueColumn, $queryValues);

        if ($this->authorizeEach !== null) {
            if ($this->relations !== []) {
                $builder->with($this->relations);
            }
            $rows = $builder->get();
        } else {
            $rows = $builder
                ->select([$valueColumn])
                ->distinct()
                ->get();
        }

        /** @var array<string, true> $matched */
        $matched = [];
        foreach ($rows as $row) {
            if ($this->authorizeEach !== null && ! ($this->authorizeEach)($row, $context->user)) {
                return false;
            }

            $rawValue = $row->getAttribute($valueAttribute);
            if (is_int($rawValue) || is_string($rawValue)) {
                $matched[$this->valueKey($rawValue)] = true;
            } elseif (is_scalar($rawValue)) {
                $matched[$this->valueKey((string) $rawValue)] = true;
            }
        }

        // Compare type-tagged returned values so DB coercion (e.g. '1abc', '01', or int against string column) is rejected.
        foreach ($values as $value) {
            if ($this->lookupByTypedValue($matched, $value) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return Builder<Model>
     */
    private function newScopedQuery(Model $model, ?OptionContext $context): Builder
    {
        $builder = $model->newQuery();

        if ($this->scope !== null) {
            $result = ($this->scope)($builder, $context);
            if ($result instanceof Builder) {
                return $result;
            }
        }

        return $builder;
    }

    /**
     * @param  Builder<Model>  $builder
     * @param  array<string, mixed>  $dependencies
     */
    private function applyDependencies(Builder $builder, array $dependencies, ?OptionContext $context): bool
    {
        foreach ($this->dependencies as $dep) {
            $field = $dep['field'];
            $value = array_key_exists($field, $dependencies) ? $dependencies[$field] : null;
            if ($value === null || $value === '' || $value === []) {
                if ($dep['required']) {
                    return false;
                }

                continue;
            }

            if ($dep['apply'] !== null) {
                ($dep['apply'])($builder, $value, $context);
            } elseif (is_array($value)) {
                $builder->whereIn($dep['column'], array_values($value));
            } else {
                $builder->where($dep['column'], $value);
            }
        }

        return true;
    }

    /**
     * @param  Builder<Model>  $builder
     */
    private function applySearch(Builder $builder, Model $model, string $search): void
    {
        $isPgsql = $model->getConnection()->getDriverName() === 'pgsql';
        $operator = $isPgsql ? 'ILIKE' : 'LIKE';
        // Use native backslash escaping on pgsql so pg_trgm GIN indexes stay eligible; use '!' on other engines.
        $escaped = $isPgsql
            ? strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_'])
            : strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);

        $pattern = match ($this->searchMode) {
            SearchMode::Contains => "%{$escaped}%",
            SearchMode::StartsWith => "{$escaped}%",
            SearchMode::Exact => $escaped,
        };
        $escapeClause = $isPgsql ? '' : " ESCAPE '!'";

        $paths = $this->fluentSearchPaths ?? $this->searchColumns;
        if ($paths === []) {
            $paths = [$this->labelColumn];
        }

        $allowRelationPaths = $this->fluentSearchPaths !== null;
        $grammar = $builder->getQuery()->getGrammar();
        $table = $model->getTable();

        // Wrap OR predicates so search filtering can never bypass caller/tenant scopes.
        $builder->where(function (Builder $nested) use ($paths, $allowRelationPaths, $model, $table, $grammar, $operator, $pattern, $escapeClause): void {
            foreach ($paths as $index => $path) {
                $isFirst = $index === 0;
                $segments = explode('.', $path);

                if (! $allowRelationPaths || count($segments) === 1 || (count($segments) === 2 && $segments[0] === $table)) {
                    $predicate = $grammar->wrap($path)." {$operator} ?{$escapeClause}";
                    if ($isFirst) {
                        $nested->whereRaw($predicate, [$pattern]);
                    } else {
                        $nested->orWhereRaw($predicate, [$pattern]);
                    }

                    continue;
                }

                $leafColumn = array_pop($segments);
                if ($segments === []) {
                    continue;
                }
                $relationChain = implode('.', $segments);
                $relatedModel = $this->resolveRelatedModel($model, $segments);
                $qualifiedLeaf = $relatedModel->qualifyColumn($leafColumn);

                $relationCallback = static function (Builder $relationQuery) use ($qualifiedLeaf, $operator, $pattern, $escapeClause): void {
                    $relationGrammar = $relationQuery->getQuery()->getGrammar();
                    $relationQuery->whereRaw(
                        $relationGrammar->wrap($qualifiedLeaf)." {$operator} ?{$escapeClause}",
                        [$pattern],
                    );
                };

                if ($isFirst) {
                    $nested->whereHas($relationChain, $relationCallback);
                } else {
                    $nested->orWhereHas($relationChain, $relationCallback);
                }
            }
        });
    }

    /**
     * @param  Builder<Model>  $builder
     */
    private function applyOrders(Builder $builder): void
    {
        if ($this->orders !== []) {
            foreach ($this->orders as $order) {
                $builder->orderBy($order['column'], $order['direction']);
            }

            return;
        }

        if ($builder->getQuery()->orders === null) {
            $builder->orderBy($this->labelColumn);
        }
    }

    private function shouldRestrictSelectColumns(): bool
    {
        return $this->relations === []
            && $this->labelResolver === null
            && $this->descriptionResolver === null
            && $this->iconResolver === null
            && $this->metaResolver === null
            && $this->groupResolver === null
            && $this->authorizeEach === null;
    }

    private function resolveValueColumn(Model $model): string
    {
        if ($this->valueColumn !== null) {
            return $this->valueColumn;
        }

        $keyName = $model->getKeyName();
        $this->assertSafeColumn($keyName, 'value');

        return $model->qualifyColumn($keyName);
    }

    private function isIntPrimaryKey(Model $model, string $valueColumn): bool
    {
        if ($model->getKeyType() !== 'int') {
            return false;
        }

        $keyName = $model->getKeyName();

        return $valueColumn === $keyName || $valueColumn === $model->qualifyColumn($keyName);
    }

    /**
     * @return list<string>
     */
    private function selectColumns(string $valueColumn): array
    {
        $columns = [$valueColumn, $this->labelColumn];
        if ($this->descriptionColumn !== null) {
            $columns[] = $this->descriptionColumn;
        }

        return array_values(array_unique($columns));
    }

    private function toOptionItem(Model $model, string $valueColumn): OptionItem
    {
        $rawValue = $model->getAttribute($this->attributeName($valueColumn));
        if (is_int($rawValue) || is_string($rawValue)) {
            $value = $rawValue;
        } elseif (is_scalar($rawValue)) {
            $value = (string) $rawValue;
        } else {
            throw new InvalidArgumentException("Model [{$this->modelClass}] value column [{$valueColumn}] must resolve to a string or integer.");
        }

        if ($this->labelResolver !== null) {
            $label = ($this->labelResolver)($model);
        } else {
            $rawLabel = $model->getAttribute($this->attributeName($this->labelColumn));
            $label = is_string($rawLabel)
                ? $rawLabel
                : (is_scalar($rawLabel) ? (string) $rawLabel : '');
        }

        $description = null;
        if ($this->descriptionResolver !== null) {
            $resolvedDesc = ($this->descriptionResolver)($model);
            $description = is_string($resolvedDesc) ? $resolvedDesc : null;
        } elseif ($this->descriptionColumn !== null) {
            $rawDescription = $model->getAttribute($this->attributeName($this->descriptionColumn));
            $description = is_string($rawDescription)
                ? $rawDescription
                : (is_scalar($rawDescription) ? (string) $rawDescription : null);
        }

        $icon = null;
        if ($this->iconResolver !== null) {
            $resolvedIcon = ($this->iconResolver)($model);
            $icon = is_string($resolvedIcon) ? $resolvedIcon : null;
        }

        /** @var array<string, mixed> $meta */
        $meta = $this->metaResolver !== null ? ($this->metaResolver)($model) : [];

        $group = null;
        if ($this->groupResolver !== null) {
            $resolvedGroup = ($this->groupResolver)($model);
            $group = is_string($resolvedGroup) ? $resolvedGroup : null;
        }

        return new OptionItem(
            value: $value,
            label: $label,
            description: $description,
            group: $group,
            meta: $meta,
            icon: $icon,
        );
    }

    /**
     * Deduplicate and (for integer primary keys) validate/normalize canonical int inputs before whereIn().
     *
     * @param  array<int, int|string>  $values
     * @return list<int|string>|null Null when $skipInvalid is false and any value is not a canonical integer.
     */
    private function prepareQueryValues(array $values, bool $isIntPrimaryKey, bool $skipInvalid): ?array
    {
        $unique = [];
        foreach ($values as $value) {
            if ($isIntPrimaryKey) {
                $normalized = $this->normalizeCanonicalInt($value);
                if ($normalized === null) {
                    if ($skipInvalid) {
                        continue;
                    }

                    return null;
                }
                $value = $normalized;
            }

            $unique[$this->valueKey($value)] = $value;
        }

        return array_values($unique);
    }

    private function valueKey(int|string $value): string
    {
        return is_int($value) ? "i:{$value}" : "s:{$value}";
    }

    /**
     * Match exact type-tagged key, or canonical int-string -> int; never int -> string.
     *
     * @template T
     *
     * @param  array<string, T>  $map
     * @return T|null
     */
    private function lookupByTypedValue(array $map, int|string $value): mixed
    {
        $exactKey = $this->valueKey($value);
        if (array_key_exists($exactKey, $map)) {
            return $map[$exactKey];
        }

        if (is_string($value)) {
            $intValue = $this->normalizeCanonicalInt($value);
            if ($intValue !== null) {
                $intKey = "i:{$intValue}";
                if (array_key_exists($intKey, $map)) {
                    return $map[$intKey];
                }
            }
        }

        return null;
    }

    private function normalizeCanonicalInt(int|string $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (preg_match('/^-?\d+\z/', $value) !== 1) {
            return null;
        }

        $intValue = (int) $value;

        return (string) $intValue === $value ? $intValue : null;
    }

    private function attributeName(string $column): string
    {
        $dot = strrpos($column, '.');

        return $dot === false ? $column : substr($column, $dot + 1);
    }

    private function assertSafeColumn(string $column, string $role): void
    {
        if (preg_match(self::COLUMN_PATTERN, $column) !== 1) {
            throw new InvalidArgumentException("Invalid {$role} column identifier [{$column}].");
        }
    }

    private function validateSearchPath(Model $model, string $path): void
    {
        $segments = explode('.', $path);
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
                throw new InvalidOptionProviderException("Invalid search column path [{$path}] for [{$this->modelClass}].");
            }
        }

        if (count($segments) === 1 || (count($segments) === 2 && $segments[0] === $model->getTable())) {
            return;
        }

        array_pop($segments);
        $this->resolveRelatedModel($model, $segments);
    }

    /**
     * @param  list<string>  $relations
     */
    private function resolveRelatedModel(Model $root, array $relations): Model
    {
        $current = $root;

        foreach ($relations as $relationName) {
            if (! method_exists($current, $relationName)) {
                $currentClass = $current::class;

                throw new InvalidOptionProviderException(
                    "Model [{$currentClass}] does not define relation [{$relationName}]."
                );
            }

            $reflection = new ReflectionMethod($current, $relationName);
            if (
                ! $reflection->isPublic()
                || $reflection->isStatic()
                || $reflection->getNumberOfRequiredParameters() > 0
                || $reflection->getDeclaringClass()->getName() === Model::class
            ) {
                $currentClass = $current::class;

                throw new InvalidOptionProviderException(
                    "Method [{$currentClass}::{$relationName}] is not a valid Eloquent relation."
                );
            }

            $relation = $current->{$relationName}();
            if (! $relation instanceof Relation) {
                $currentClass = $current::class;

                throw new InvalidOptionProviderException(
                    "Method [{$currentClass}::{$relationName}] must return an Eloquent Relation."
                );
            }

            $current = $relation->getRelated();
        }

        return $current;
    }

    private function configInt(string $key, int $default): int
    {
        try {
            $container = Container::getInstance();
            if (! $container->bound('config')) {
                return $default;
            }

            $value = $container->make('config')->get($key, $default);

            return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    /**
     * @param  list<string>|null  $relations
     * @param  list<array{field: string, column: string, apply: (Closure(Builder<Model>, mixed, OptionContext|null): void)|null, required: bool}>|null  $dependencies
     * @param  list<array{column: string, direction: 'asc'|'desc'}>|null  $orders
     * @param  list<string>|null  $fluentSearchPaths
     */
    private function copyWith(
        ?string $labelColumn = null,
        ?string $valueColumn = null,
        ?string $descriptionColumn = null,
        ?Closure $scope = null,
        ?SearchMode $searchMode = null,
        ?Closure $labelResolver = null,
        bool $clearLabelResolver = false,
        ?Closure $descriptionResolver = null,
        bool $clearDescriptionResolver = false,
        ?Closure $iconResolver = null,
        ?Closure $metaResolver = null,
        ?Closure $groupResolver = null,
        ?array $relations = null,
        ?array $dependencies = null,
        ?array $orders = null,
        ?Closure $authorizeEach = null,
        ?int $maxPerPageLimit = null,
        ?array $fluentSearchPaths = null,
    ): self {
        return new self(
            modelClass: $this->modelClass,
            labelColumn: $labelColumn ?? $this->labelColumn,
            valueColumn: $valueColumn ?? $this->valueColumn,
            searchColumns: $this->searchColumns,
            descriptionColumn: $descriptionColumn ?? $this->descriptionColumn,
            scope: $scope ?? $this->scope,
            searchMode: $searchMode ?? $this->searchMode,
            labelResolver: $clearLabelResolver ? null : ($labelResolver ?? $this->labelResolver),
            descriptionResolver: $clearDescriptionResolver ? null : ($descriptionResolver ?? $this->descriptionResolver),
            iconResolver: $iconResolver ?? $this->iconResolver,
            metaResolver: $metaResolver ?? $this->metaResolver,
            groupResolver: $groupResolver ?? $this->groupResolver,
            relations: $relations ?? $this->relations,
            dependencies: $dependencies ?? $this->dependencies,
            orders: $orders ?? $this->orders,
            authorizeEach: $authorizeEach ?? $this->authorizeEach,
            maxPerPageLimit: $maxPerPageLimit ?? $this->maxPerPageLimit,
            fluentSearchPaths: $fluentSearchPaths ?? $this->fluentSearchPaths,
            fluent: true,
        );
    }
}
