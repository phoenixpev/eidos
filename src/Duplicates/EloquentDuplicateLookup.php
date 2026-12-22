<?php

declare(strict_types=1);

namespace Eidos\Forms\Duplicates;

use Eidos\Forms\Contracts\DuplicateLookupContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class EloquentDuplicateLookup implements DuplicateLookupContract
{
    private const COLUMN_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.]*\z/';

    public function __construct(
        private readonly DuplicateCheck $check,
    ) {}

    /**
     * @return list<DuplicateCandidate>
     */
    public function candidates(DuplicateQuery $query): array
    {
        $modelClass = $this->check->getModelClass();
        if ($modelClass === null) {
            throw new InvalidArgumentException('EloquentDuplicateLookup requires a DuplicateCheck configured with eloquent().');
        }

        if ($query->values === []) {
            return [];
        }

        /** @var Model $model */
        $model = new $modelClass;
        /** @var Builder<Model> $builder */
        $builder = $model->newQuery();

        $scopeCallback = $this->check->getScopeCallback();
        if ($scopeCallback !== null) {
            $scopeCallback($builder, $query);
        } elseif ($query->tenantId !== null && is_callable([$model, 'scopeForTenant'])) {
            $scoped = call_user_func([$model, 'scopeForTenant'], $builder, $query->tenantId);
            if ($scoped instanceof Builder) {
                /** @var Builder<Model> $scoped */
                $builder = $scoped;
            }
        }

        if ($query->ignoreKey !== null) {
            $builder->where($model->getQualifiedKeyName(), '!=', $query->ignoreKey);
        }

        $columnMap = $this->check->getColumnMap();
        $normalizedColumn = $this->check->getNormalizedColumn();
        $defaultColumn = $this->check->getColumn();

        if ($this->check->isFuzzy()) {
            $blockingCallback = $this->check->getBlockingKeyCallback();
            if ($blockingCallback === null) {
                return [];
            }

            $blockingKeys = $blockingCallback($query->values);
            if (! is_array($blockingKeys) || $blockingKeys === []) {
                return [];
            }

            foreach ($blockingKeys as $blockingColumn => $blockingValue) {
                if (! is_string($blockingColumn) || ! $this->isSafeColumn($blockingColumn)) {
                    throw new InvalidArgumentException('DuplicateCheck blocking key column contains invalid characters.');
                }

                if ($blockingValue === null || (is_string($blockingValue) && trim($blockingValue) === '')) {
                    // Never scan the full table when a fuzzy blocking field is blank.
                    return [];
                }

                $builder->where($blockingColumn, $blockingValue);
            }
        } else {
            foreach ($query->values as $field => $value) {
                if ($value === null || $value === '') {
                    return [];
                }

                $dbColumn = $columnMap[$field] ?? $normalizedColumn ?? $defaultColumn ?? $field;
                if (! $this->isSafeColumn($dbColumn)) {
                    throw new InvalidArgumentException("DuplicateCheck column [{$dbColumn}] contains invalid characters.");
                }

                $builder->where($dbColumn, $value);
            }
        }

        $limit = max(1, $query->limit);
        $records = $builder->limit($limit)->get();
        $matcher = $this->check->getMatcher();

        $candidates = [];
        foreach ($records as $record) {
            $rawKey = $record->getKey();
            if (! is_int($rawKey) && ! is_string($rawKey)) {
                continue;
            }

            $candidateValues = [];
            foreach (array_keys($query->values) as $field) {
                $dbColumn = $columnMap[$field] ?? $normalizedColumn ?? $defaultColumn ?? $field;
                $attributeName = $this->attributeNameFromColumn($dbColumn);
                $candidateValues[$field] = $matcher->normalize($field, $record->getAttribute($attributeName));
            }

            $candidates[] = new DuplicateCandidate(
                key: $rawKey,
                values: $candidateValues,
                meta: ['model' => $record],
            );
        }

        return $candidates;
    }

    private function isSafeColumn(string $column): bool
    {
        return preg_match(self::COLUMN_PATTERN, $column) === 1 && ! str_contains($column, '..');
    }

    private function attributeNameFromColumn(string $column): string
    {
        $lastDot = strrpos($column, '.');

        return $lastDot === false ? $column : substr($column, $lastDot + 1);
    }
}
