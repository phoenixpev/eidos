<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use Closure;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Exceptions\InvalidOptionProviderException;
use Eidos\Forms\Exceptions\MissingFieldDependencyException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;

final readonly class ScoutOptionProvider implements OptionProviderContract
{
    private const COLUMN_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?\z/';

    /**
     * @param  class-string<Model>  $modelClass
     * @param  (Closure(object, OptionContext): mixed)|null  $queryCallback
     * @param  (Closure(Builder<Model>, OptionContext|null): mixed)|null  $eloquentScope
     * @param  (Closure(Model): string)|null  $labelResolver
     * @param  (Closure(Model): ?string)|null  $descriptionResolver
     * @param  (Closure(Model): ?string)|null  $iconResolver
     * @param  (Closure(Model): array<string, mixed>)|null  $metaResolver
     * @param  (Closure(Model): ?string)|null  $groupResolver
     * @param  list<string>  $relations
     * @param  list<array{column: string, direction: 'asc'|'desc'}>  $orders
     * @param  (Closure(Model, ?Authenticatable): bool)|null  $authorizeEach
     */
    private function __construct(
        private string $modelClass,
        private string $labelColumn,
        private ?string $valueColumn = null,
        private ?string $descriptionColumn = null,
        private ?Closure $queryCallback = null,
        private ?Closure $eloquentScope = null,
        private ?Closure $labelResolver = null,
        private ?Closure $descriptionResolver = null,
        private ?Closure $iconResolver = null,
        private ?Closure $metaResolver = null,
        private ?Closure $groupResolver = null,
        private array $relations = [],
        private array $orders = [],
        private ?Closure $authorizeEach = null,
        private ?int $maxPerPageLimit = null,
    ) {}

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
        );
    }

    /**
     * @param  Closure(object, OptionContext): mixed  $callback
     */
    public function query(Closure $callback): self
    {
        return $this->copyWith(queryCallback: $callback);
    }

    /**
     * @param  Closure(Builder<Model>, OptionContext|null): mixed  $scope
     */
    public function eloquentScope(Closure $scope): self
    {
        return $this->copyWith(eloquentScope: $scope);
    }

    /**
     * @param  string|(Closure(Model): string)  $label
     */
    public function labelUsing(string|Closure $label): self
    {
        if (is_string($label)) {
            $this->assertSafeColumn($label, 'label');

            return $this->copyWith(labelColumn: $label, clearLabelResolver: true);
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

            return $this->copyWith(descriptionColumn: $description, clearDescriptionResolver: true);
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
                if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $segment) !== 1) {
                    throw new InvalidOptionProviderException("Invalid relation path [{$relation}] for [{$this->modelClass}].");
                }
            }

            if (! in_array($relation, $normalized, true)) {
                $normalized[] = $relation;
            }
        }

        return $this->copyWith(relations: $normalized);
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->assertSafeColumn($column, 'orderBy');
        $normalizedDirection = strtolower(trim($direction));
        if ($normalizedDirection !== 'asc' && $normalizedDirection !== 'desc') {
            throw new InvalidArgumentException("Invalid order direction [{$direction}]. Expected 'asc' or 'desc'.");
        }

        $orders = $this->orders;
        $orders[] = ['column' => $column, 'direction' => $normalizedDirection];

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

    public function hasQueryFilter(): bool
    {
        return $this->queryCallback !== null;
    }

    public function hasEloquentScope(): bool
    {
        return $this->eloquentScope !== null;
    }

    public function hasQueryWithoutEloquentScope(): bool
    {
        return $this->queryCallback !== null && $this->eloquentScope === null;
    }

    public function hasScoutSearch(): bool
    {
        return method_exists($this->modelClass, 'search');
    }

    public function search(OptionQuery $query): OptionCollection
    {
        $search = trim($query->search);
        // Empty search terms fall back to Eloquent because several Scout engines reject blank queries.
        if ($search === '') {
            return $this->buildEloquentDelegate()->search($query);
        }

        if (! method_exists($this->modelClass, 'search')) {
            throw MissingFieldDependencyException::forPackage(
                $this->modelClass,
                'laravel/scout',
                'ScoutOptionProvider requires the model to use Laravel\\Scout\\Searchable.',
            );
        }

        $maxSearchLength = $this->configInt('form-builder.option_providers.max_search_length', 100);
        if ($maxSearchLength > 0 && Str::length($search) > $maxSearchLength) {
            $search = Str::substr($search, 0, $maxSearchLength);
        }

        $page = max(1, $query->page);
        $maxPerPage = $this->maxPerPageLimit ?? $this->configInt('form-builder.option_providers.max_per_page', 50);
        $perPage = max(1, min($query->perPage, max(1, $maxPerPage)));

        $context = $query->context ?? new OptionContext(
            dependencies: $query->dependencies,
            locale: $query->locale,
        );

        if (! method_exists($this->modelClass, 'search')) {
            throw MissingFieldDependencyException::forPackage(
                $this->modelClass,
                'laravel/scout',
                'ScoutOptionProvider requires a callable static search() method.',
            );
        }

        $searchMethod = new \ReflectionMethod($this->modelClass, 'search');
        if (! $searchMethod->isPublic() || ! $searchMethod->isStatic()) {
            throw MissingFieldDependencyException::forPackage(
                $this->modelClass,
                'laravel/scout',
                'ScoutOptionProvider requires a callable static search() method.',
            );
        }

        $scoutBuilder = $searchMethod->invoke(null, $search);
        if (! is_object($scoutBuilder)) {
            throw new InvalidOptionProviderException("Model [{$this->modelClass}::search()] must return a Scout builder object.");
        }

        if ($this->queryCallback !== null) {
            $modified = ($this->queryCallback)($scoutBuilder, $context);
            if (is_object($modified)) {
                $scoutBuilder = $modified;
            }
        }

        if (! method_exists($scoutBuilder, 'paginate')) {
            throw new InvalidOptionProviderException("Scout builder for [{$this->modelClass}] must expose a paginate() method.");
        }

        $paginator = $scoutBuilder->paginate($perPage, 'page', $page);
        $models = $this->extractModels($paginator);

        if ($this->relations !== [] && $models !== []) {
            $collection = (new $this->modelClass)->newCollection($models);
            $collection->loadMissing($this->relations);
        }

        $items = [];
        foreach ($models as $row) {
            if ($this->authorizeEach !== null && ! ($this->authorizeEach)($row, $context->user)) {
                continue;
            }

            $items[] = $this->toOptionItem($row);
        }

        if ($paginator instanceof LengthAwarePaginator) {
            return new OptionCollection(
                items: $items,
                currentPage: $paginator->currentPage(),
                perPage: $paginator->perPage(),
                hasMore: $paginator->hasMorePages(),
                total: $paginator->total(),
            );
        }

        return new OptionCollection(
            items: $items,
            currentPage: $page,
            perPage: $perPage,
            hasMore: count($models) >= $perPage,
            total: null,
        );
    }

    /**
     * Always resolve selected values through Eloquent + eloquentScope() (never the eventually consistent index).
     *
     * @param  array<int, int|string>  $values
     * @return list<OptionItem>
     */
    public function resolveSelected(array $values, OptionContext $context): array
    {
        return $this->buildEloquentDelegate()->resolveSelected($values, $context);
    }

    /**
     * Always validate submitted values through Eloquent + eloquentScope() (never the eventually consistent index).
     *
     * @param  array<int, int|string>  $values
     */
    public function validateValues(array $values, OptionContext $context): bool
    {
        return $this->buildEloquentDelegate()->validateValues($values, $context);
    }

    private function buildEloquentDelegate(): EloquentOptionProvider
    {
        return new EloquentOptionProvider(
            modelClass: $this->modelClass,
            labelColumn: $this->labelColumn,
            valueColumn: $this->valueColumn,
            searchColumns: [$this->labelColumn],
            descriptionColumn: $this->descriptionColumn,
            scope: $this->eloquentScope,
            labelResolver: $this->labelResolver,
            descriptionResolver: $this->descriptionResolver,
            iconResolver: $this->iconResolver,
            metaResolver: $this->metaResolver,
            groupResolver: $this->groupResolver,
            relations: $this->relations,
            orders: $this->orders,
            authorizeEach: $this->authorizeEach,
            maxPerPageLimit: $this->maxPerPageLimit,
            fluent: true,
        );
    }

    /**
     * @return list<Model>
     */
    private function extractModels(mixed $result): array
    {
        $rawItems = [];
        if ($result instanceof LengthAwarePaginator) {
            $rawItems = $result->items();
        } elseif ($result instanceof Collection) {
            $rawItems = $result->all();
        } elseif (is_object($result) && method_exists($result, 'items')) {
            $items = $result->items();
            $rawItems = is_array($items) ? $items : [];
        } elseif (is_array($result)) {
            $rawItems = $result;
        }

        $models = [];
        foreach ($rawItems as $item) {
            if ($item instanceof Model) {
                $models[] = $item;
            }
        }

        return $models;
    }

    private function toOptionItem(Model $model): OptionItem
    {
        $valueColumn = $this->valueColumn ?? $model->getKeyName();
        $valueAttr = $this->attributeName($valueColumn);
        $rawValue = $model->getAttribute($valueAttr);

        if (is_int($rawValue) || is_string($rawValue)) {
            $value = $rawValue;
        } elseif (is_scalar($rawValue)) {
            $value = (string) $rawValue;
        } else {
            throw new InvalidOptionProviderException("Model [{$this->modelClass}] value column [{$valueColumn}] must resolve to a string or integer.");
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
     * @param  list<array{column: string, direction: 'asc'|'desc'}>|null  $orders
     */
    private function copyWith(
        ?string $labelColumn = null,
        ?string $valueColumn = null,
        ?string $descriptionColumn = null,
        ?Closure $queryCallback = null,
        ?Closure $eloquentScope = null,
        ?Closure $labelResolver = null,
        bool $clearLabelResolver = false,
        ?Closure $descriptionResolver = null,
        bool $clearDescriptionResolver = false,
        ?Closure $iconResolver = null,
        ?Closure $metaResolver = null,
        ?Closure $groupResolver = null,
        ?array $relations = null,
        ?array $orders = null,
        ?Closure $authorizeEach = null,
        ?int $maxPerPageLimit = null,
    ): self {
        return new self(
            modelClass: $this->modelClass,
            labelColumn: $labelColumn ?? $this->labelColumn,
            valueColumn: $valueColumn ?? $this->valueColumn,
            descriptionColumn: $descriptionColumn ?? $this->descriptionColumn,
            queryCallback: $queryCallback ?? $this->queryCallback,
            eloquentScope: $eloquentScope ?? $this->eloquentScope,
            labelResolver: $clearLabelResolver ? null : ($labelResolver ?? $this->labelResolver),
            descriptionResolver: $clearDescriptionResolver ? null : ($descriptionResolver ?? $this->descriptionResolver),
            iconResolver: $iconResolver ?? $this->iconResolver,
            metaResolver: $metaResolver ?? $this->metaResolver,
            groupResolver: $groupResolver ?? $this->groupResolver,
            relations: $relations ?? $this->relations,
            orders: $orders ?? $this->orders,
            authorizeEach: $authorizeEach ?? $this->authorizeEach,
            maxPerPageLimit: $maxPerPageLimit ?? $this->maxPerPageLimit,
        );
    }
}
