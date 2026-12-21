<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use Closure;
use Eidos\Forms\Contracts\OptionProviderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionClass;

final readonly class EloquentOptionProvider implements OptionProviderContract
{
    private const COLUMN_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?\z/';

    /** @var list<string> */
    private array $searchColumns;

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $searchColumns
     * @param  (Closure(Builder<Model>, OptionContext|null): void)|null  $scope
     */
    public function __construct(
        private string $modelClass,
        private string $labelColumn,
        private ?string $valueColumn = null,
        array $searchColumns = [],
        private ?string $descriptionColumn = null,
        private ?Closure $scope = null,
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

    public function search(OptionQuery $query): OptionCollection
    {
        $page = max(1, $query->page);
        $perPage = max(1, $query->perPage);
        $offset = $query->offset();

        $model = new $this->modelClass;
        $valueColumn = $this->resolveValueColumn($model);
        $builder = $this->newScopedQuery($model, $query->context);

        $search = trim($query->search);
        if ($search !== '') {
            $isPgsql = $model->getConnection()->getDriverName() === 'pgsql';
            $operator = $isPgsql ? 'ILIKE' : 'LIKE';
            // Use native backslash escaping on pgsql so pg_trgm GIN indexes stay eligible; use '!' on other engines.
            $pattern = $isPgsql
                ? '%'.strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']).'%'
                : '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $escapeClause = $isPgsql ? '' : " ESCAPE '!'";
            $grammar = $builder->getQuery()->getGrammar();
            $searchColumns = $this->searchColumns;

            // Wrap OR predicates so search filtering can never bypass caller/tenant scopes.
            $builder->where(static function (Builder $nested) use ($searchColumns, $grammar, $operator, $pattern, $escapeClause): void {
                foreach ($searchColumns as $index => $column) {
                    $predicate = $grammar->wrap($column)." {$operator} ?{$escapeClause}";
                    if ($index === 0) {
                        $nested->whereRaw($predicate, [$pattern]);
                    } else {
                        $nested->orWhereRaw($predicate, [$pattern]);
                    }
                }
            });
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

        if ($builder->getQuery()->columns === null) {
            $builder->select($this->selectColumns($valueColumn));
        }

        if ($builder->getQuery()->orders === null) {
            $builder->orderBy($this->labelColumn);
        }

        $rows = $builder
            ->offset($offset)
            ->limit($perPage)
            ->get();

        $items = [];
        foreach ($rows as $row) {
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

        $model = new $this->modelClass;
        $valueColumn = $this->resolveValueColumn($model);
        $isIntPrimaryKey = $this->isIntPrimaryKey($model, $valueColumn);
        $queryValues = $this->prepareQueryValues($values, $isIntPrimaryKey, skipInvalid: true);
        if ($queryValues === null || $queryValues === []) {
            return [];
        }

        $builder = $this->newScopedQuery($model, $context);
        $builder->whereIn($valueColumn, $queryValues);

        if ($builder->getQuery()->columns === null) {
            $builder->select($this->selectColumns($valueColumn));
        }

        $rows = $builder->get();

        /** @var array<string, OptionItem> $byValue */
        $byValue = [];
        foreach ($rows as $row) {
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

        $rows = $builder
            ->whereIn($valueColumn, $queryValues)
            ->select([$valueColumn])
            ->distinct()
            ->get();

        /** @var array<string, true> $matched */
        $matched = [];
        foreach ($rows as $row) {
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
            ($this->scope)($builder, $context);
        }

        return $builder;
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

        $rawLabel = $model->getAttribute($this->attributeName($this->labelColumn));
        $label = is_string($rawLabel)
            ? $rawLabel
            : (is_scalar($rawLabel) ? (string) $rawLabel : '');

        $description = null;
        if ($this->descriptionColumn !== null) {
            $rawDescription = $model->getAttribute($this->attributeName($this->descriptionColumn));
            $description = is_string($rawDescription)
                ? $rawDescription
                : (is_scalar($rawDescription) ? (string) $rawDescription : null);
        }

        return new OptionItem(
            value: $value,
            label: $label,
            description: $description,
        );
    }

    /**
     * Deduplicate and (for integer primary keys) validate/normalize canonical int inputs before whereIn().
     *
     * @param  array<int, int|string>  $values
     * @return list<int|string>|null  Null when $skipInvalid is false and any value is not a canonical integer.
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
}
