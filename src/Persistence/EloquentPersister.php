<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Closure;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

final class EloquentPersister
{
    /**
     * Persist validated form data onto an Eloquent model and its bound relationships.
     *
     * @param  array<string, mixed>  $data
     * @param  list<NodeContract>  $schema
     * @param  array<string, mixed>  $state
     */
    public function persist(Model $record, array $data, array $schema, array $state = []): Model
    {
        $effectiveState = $state !== [] ? $state : $data;
        $attributes = [];
        /** @var list<Closure(Model): void> $relationCallbacks */
        $relationCallbacks = [];

        $this->collectPersistencePlan($schema, $data, $effectiveState, $attributes, $relationCallbacks);

        $record->fill($attributes);
        $record->save();

        foreach ($relationCallbacks as $callback) {
            $callback($record);
        }

        return $record;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $attributes
     * @param  list<Closure(Model): void>  $relationCallbacks
     */
    private function collectPersistencePlan(
        array $nodes,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $this->planRepeater($node, $data, $state, $attributes, $relationCallbacks);

                continue;
            }

            if ($node instanceof Group) {
                $this->planGroup($node, $data, $state, $attributes, $relationCallbacks);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->collectPersistencePlan($node->getChildren(), $data, $state, $attributes, $relationCallbacks);

                continue;
            }

            if (! $node instanceof FieldContract || ! $node->shouldSave($state)) {
                continue;
            }

            if ($node instanceof AbstractOptionField && $node->getRelationship() !== null) {
                $this->planOptionRelationship($node, $data, $relationCallbacks);

                continue;
            }

            if ($node instanceof DateRangePicker && $node->getMappedKeys() !== null) {
                $this->collectMappedDateRange($node, $data, $attributes);

                continue;
            }

            $name = $node->getName();
            if ($name !== '' && array_key_exists($name, $data)) {
                $attributes[$name] = $data[$name];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $attributes
     * @param  list<Closure(Model): void>  $relationCallbacks
     */
    private function planGroup(
        Group $group,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
    ): void {
        $relationship = $group->getRelationship();
        $prefix = $group->getPrefix();

        if ($relationship !== null) {
            if ($prefix !== null && $prefix !== '') {
                if (! array_key_exists($prefix, $data) || ! is_array($data[$prefix])) {
                    return;
                }

                /** @var array<string, mixed> $groupData */
                $groupData = $data[$prefix];
            } else {
                $groupData = $data;
            }

            $children = $group->getChildren();
            $relationCallbacks[] = function (Model $parent) use ($relationship, $children, $groupData, $state): void {
                $this->persistSingularRelation($parent, $relationship, $children, $groupData, $state);
            };

            return;
        }

        if ($prefix !== null && $prefix !== '') {
            if (! array_key_exists($prefix, $data) || ! is_array($data[$prefix])) {
                return;
            }

            /** @var array<string, mixed> $nestedData */
            $nestedData = $data[$prefix];
            $nestedAttributes = [];
            $this->collectPersistencePlan($group->getChildren(), $nestedData, $state, $nestedAttributes, $relationCallbacks);

            if ($nestedAttributes !== []) {
                $attributes[$prefix] = $nestedAttributes;
            }

            return;
        }

        $this->collectPersistencePlan($group->getChildren(), $data, $state, $attributes, $relationCallbacks);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $attributes
     * @param  list<Closure(Model): void>  $relationCallbacks
     */
    private function planRepeater(
        Repeater $repeater,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
    ): void {
        $name = $repeater->getName();
        if ($name === '' || ! array_key_exists($name, $data) || ! is_array($data[$name])) {
            return;
        }

        /** @var array<int|string, mixed> $rows */
        $rows = $data[$name];
        $relationship = $repeater->getRelationship();

        if ($relationship === null) {
            $attributes[$name] = array_values($rows);

            return;
        }

        $relationCallbacks[] = function (Model $parent) use ($relationship, $repeater, $rows, $state): void {
            $this->persistRepeaterRelation($parent, $relationship, $repeater, $rows, $state);
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<Closure(Model): void>  $relationCallbacks
     */
    private function planOptionRelationship(
        AbstractOptionField $field,
        array $data,
        array &$relationCallbacks,
    ): void {
        $relationship = $field->getRelationship();
        $name = $field->getName();

        if ($relationship === null || $name === '' || ! array_key_exists($name, $data)) {
            return;
        }

        $rawValue = $data[$name];
        $keys = $this->normalizeRelationKeys($rawValue);

        $relationCallbacks[] = static function (Model $parent) use ($relationship, $keys): void {
            $relation = $parent->{$relationship}();
            if ($relation instanceof BelongsToMany) {
                $relation->sync($keys);
            }
        };
    }

    /**
     * @param  list<NodeContract>  $children
     * @param  array<string, mixed>  $groupData
     * @param  array<string, mixed>  $state
     */
    private function persistSingularRelation(
        Model $parent,
        string $relationship,
        array $children,
        array $groupData,
        array $state,
    ): void {
        $relation = $parent->{$relationship}();
        if (! $relation instanceof HasOne && ! $relation instanceof MorphOne) {
            return;
        }

        $childAttributes = [];
        /** @var list<Closure(Model): void> $nestedCallbacks */
        $nestedCallbacks = [];

        $this->collectPersistencePlan($children, $groupData, $state, $childAttributes, $nestedCallbacks);

        $related = $relation->first();
        if ($related instanceof Model) {
            $related->fill($childAttributes);
            $related->save();
        } else {
            $related = $relation->make($childAttributes);
            $relation->save($related);
        }

        foreach ($nestedCallbacks as $callback) {
            $callback($related);
        }
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @param  array<string, mixed>  $state
     */
    private function persistRepeaterRelation(
        Model $parent,
        string $relationship,
        Repeater $repeater,
        array $rows,
        array $state,
    ): void {
        $relation = $parent->{$relationship}();

        if ($relation instanceof HasMany || $relation instanceof MorphMany) {
            $this->syncHasManyRelation($relation, $repeater, $rows, $state);

            return;
        }

        if ($relation instanceof BelongsToMany) {
            $this->syncBelongsToManyRepeater($relation, $repeater, $rows, $state);
        }
    }

    /**
     * @param  HasMany<Model, Model>|MorphMany<Model, Model>  $relation
     * @param  array<int|string, mixed>  $rows
     * @param  array<string, mixed>  $state
     */
    private function syncHasManyRelation(
        HasMany|MorphMany $relation,
        Repeater $repeater,
        array $rows,
        array $state,
    ): void {
        $relatedKeyName = $relation->getRelated()->getKeyName();
        $orderColumn = $repeater->getOrderColumn();
        $children = $repeater->getChildren();

        /** @var array<string, Model> $existingByKey */
        $existingByKey = [];
        foreach ($relation->get() as $existingModel) {
            $existingKey = $existingModel->getKey();
            if (is_int($existingKey) || is_string($existingKey)) {
                $existingByKey[(string) $existingKey] = $existingModel;
            }
        }

        /** @var array<string, true> $retainedKeys */
        $retainedKeys = [];
        $position = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            /** @var array<string, mixed> $row */
            $rowAttributes = [];
            /** @var list<Closure(Model): void> $nestedCallbacks */
            $nestedCallbacks = [];

            $this->collectPersistencePlan($children, $row, $state, $rowAttributes, $nestedCallbacks);

            // Never allow mass-assignment to mutate the primary key.
            unset($rowAttributes[$relatedKeyName]);

            if ($orderColumn !== null) {
                $rowAttributes[$orderColumn] = $position;
            }

            $incomingKey = $row[$relatedKeyName] ?? ($relatedKeyName === 'id' ? ($row['id'] ?? null) : null);
            $incomingKeyString = is_int($incomingKey) || is_string($incomingKey) ? (string) $incomingKey : '';

            if ($incomingKeyString !== '' && isset($existingByKey[$incomingKeyString])) {
                $model = $existingByKey[$incomingKeyString];
                $model->fill($rowAttributes);
                $model->save();
                $retainedKeys[$incomingKeyString] = true;
            } else {
                $model = $relation->make($rowAttributes);
                $relation->save($model);
                $newKey = $model->getKey();
                if (is_int($newKey) || is_string($newKey)) {
                    $retainedKeys[(string) $newKey] = true;
                }
            }

            foreach ($nestedCallbacks as $callback) {
                $callback($model);
            }

            $position++;
        }

        foreach ($existingByKey as $key => $existingModel) {
            if (! isset($retainedKeys[$key])) {
                $existingModel->delete();
            }
        }
    }

    /**
     * @param  BelongsToMany<Model, Model>  $relation
     * @param  array<int|string, mixed>  $rows
     * @param  array<string, mixed>  $state
     */
    private function syncBelongsToManyRepeater(
        BelongsToMany $relation,
        Repeater $repeater,
        array $rows,
        array $state,
    ): void {
        $relatedKeyName = $relation->getRelated()->getKeyName();
        $pivotSchema = $repeater->getPivotSchema();
        $orderColumn = $repeater->getOrderColumn();

        /** @var array<int|string, array<string, mixed>> $syncPayload */
        $syncPayload = [];
        $position = 0;

        foreach ($rows as $row) {
            if (is_int($row) || is_string($row)) {
                $pivotAttributes = $orderColumn !== null ? [$orderColumn => $position] : [];
                $syncPayload[$row] = $pivotAttributes;
                $position++;

                continue;
            }

            if (! is_array($row)) {
                continue;
            }

            /** @var array<string, mixed> $row */
            $relatedId = $row[$relatedKeyName] ?? ($relatedKeyName === 'id' ? ($row['id'] ?? null) : null);
            if ((! is_int($relatedId) && ! is_string($relatedId)) || $relatedId === '') {
                continue;
            }

            $pivotSource = isset($row['pivot']) && is_array($row['pivot'])
                ? [...$row['pivot'], ...$row]
                : $row;
            /** @var array<string, mixed> $pivotSource */
            $pivotAttributes = [];
            /** @var list<Closure(Model): void> $unusedCallbacks */
            $unusedCallbacks = [];

            if ($pivotSchema !== []) {
                $this->collectPersistencePlan($pivotSchema, $pivotSource, $state, $pivotAttributes, $unusedCallbacks);
            }

            if ($orderColumn !== null) {
                $pivotAttributes[$orderColumn] = $position;
            }

            $syncPayload[$relatedId] = $pivotAttributes;
            $position++;
        }

        $relation->sync($syncPayload);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $attributes
     */
    private function collectMappedDateRange(DateRangePicker $field, array $data, array &$attributes): void
    {
        $mapped = $field->getMappedKeys();
        if ($mapped === null) {
            return;
        }

        $startKey = $mapped['start'];
        $endKey = $mapped['end'];

        if (array_key_exists($startKey, $data) || array_key_exists($endKey, $data)) {
            if (array_key_exists($startKey, $data)) {
                $attributes[$startKey] = $data[$startKey];
            }

            if (array_key_exists($endKey, $data)) {
                $attributes[$endKey] = $data[$endKey];
            }

            return;
        }

        $name = $field->getName();
        if ($name !== '' && PathResolver::exists($data, $name)) {
            $range = PathResolver::get($data, $name);
            $attributes[$startKey] = is_array($range) ? ($range['start'] ?? null) : null;
            $attributes[$endKey] = is_array($range) ? ($range['end'] ?? null) : null;
        }
    }

    /**
     * @return list<int|string>
     */
    private function normalizeRelationKeys(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_int($raw) || is_string($raw)) {
            return [$raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $keys = [];
        foreach ($raw as $entry) {
            if ((is_int($entry) || is_string($entry)) && $entry !== '' && ! in_array($entry, $keys, true)) {
                $keys[] = $entry;
            }
        }

        return $keys;
    }
}
