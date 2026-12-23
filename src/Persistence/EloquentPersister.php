<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Closure;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\MorphToSelect;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Crypt;

final class EloquentPersister
{
    public const JSON_ENCRYPTION_PREFIX = '__fb_json:';

    /**
     * Persist validated form data onto an Eloquent model and its bound relationships.
     *
     * @param  array<string, mixed>  $data
     * @param  list<NodeContract>  $schema
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function persist(Model $record, array $data, array $schema, array $state = [], array $context = []): Model
    {
        $execute = function () use ($record, $data, $schema, $state, $context): Model {
            $effectiveState = $state !== [] ? $state : $data;
            $attributes = [];
            /** @var list<string> $encryptedAttributes */
            $encryptedAttributes = [];
            /** @var list<Closure(Model): bool> $relationCallbacks */
            $relationCallbacks = [];
            /** @var list<Closure(Model): void> $beforeSaveCallbacks */
            $beforeSaveCallbacks = [];

            $this->collectPersistencePlan($schema, $data, $effectiveState, $attributes, $relationCallbacks, $context, $encryptedAttributes, $beforeSaveCallbacks);
            $this->applyModelEncryption($record, $attributes, $encryptedAttributes);

            $record->fill($attributes);
            foreach ($beforeSaveCallbacks as $callback) {
                $callback($record);
            }
            $parentChanged = ! $record->exists || $record->isDirty();
            $record->save();

            $relationsChanged = false;
            foreach ($relationCallbacks as $callback) {
                if ($callback($record)) {
                    $relationsChanged = true;
                }
            }

            if ($relationsChanged && ! $parentChanged && $record->usesTimestamps()) {
                $record->touch();
            }

            return $record;
        };

        $connection = $record->getConnection();
        if ($connection->transactionLevel() === 0) {
            /** @var Model $persisted */
            $persisted = $connection->transaction($execute);

            return $persisted;
        }

        return $execute();
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $attributes
     * @param  list<Closure(Model): bool>  $relationCallbacks
     * @param  array<string, mixed>  $context
     * @param  list<string>  $encryptedAttributes
     * @param  list<Closure(Model): void>  $beforeSaveCallbacks
     */
    private function collectPersistencePlan(
        array $nodes,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
        array $context,
        array &$encryptedAttributes = [],
        array &$beforeSaveCallbacks = [],
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $context) || ! $this->nodeCanBeEdited($node, $context)) {
                continue;
            }

            if ($node instanceof Repeater) {
                $this->planRepeater($node, $data, $state, $attributes, $relationCallbacks, $context, $encryptedAttributes);

                continue;
            }

            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                if ($name !== '' && array_key_exists($name, $data) && is_array($data[$name])) {
                    $normalizedRows = array_values($data[$name]);
                    $attributes[$name] = $normalizedRows;
                    $this->collectEncryptedPathsFromBlocks($node, $normalizedRows, $state, $context, $name, $encryptedAttributes);
                }

                continue;
            }

            if ($node instanceof Group) {
                $this->planGroup($node, $data, $state, $attributes, $relationCallbacks, $context, $encryptedAttributes, $beforeSaveCallbacks);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->collectPersistencePlan($node->getChildren(), $data, $state, $attributes, $relationCallbacks, $context, $encryptedAttributes, $beforeSaveCallbacks);

                continue;
            }

            if (! $node instanceof FieldContract || ! $node->shouldSave($state)) {
                continue;
            }

            if ($node instanceof AbstractOptionField && $node->getRelationship() !== null) {
                $this->planOptionRelationship($node, $data, $relationCallbacks);

                continue;
            }

            if ($node instanceof MorphToSelect && $node->getRelationship() !== null) {
                $this->planMorphToRelationship($node, $data, $context, $beforeSaveCallbacks);

                continue;
            }

            if ($node instanceof DateRangePicker && $node->getMappedKeys() !== null) {
                $this->collectMappedDateRange($node, $data, $attributes);

                continue;
            }

            $name = $node->getName();
            if ($name !== '' && array_key_exists($name, $data)) {
                $attributes[$name] = $data[$name];
                if ($this->shouldEncryptFieldOnModel($node) && ! in_array($name, $encryptedAttributes, true)) {
                    $encryptedAttributes[] = $name;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $attributes
     * @param  list<Closure(Model): bool>  $relationCallbacks
     * @param  array<string, mixed>  $context
     * @param  list<string>  $encryptedAttributes
     * @param  list<Closure(Model): void>  $beforeSaveCallbacks
     */
    private function planGroup(
        Group $group,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
        array $context,
        array &$encryptedAttributes = [],
        array &$beforeSaveCallbacks = [],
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
            $relationCallbacks[] = function (Model $parent) use ($relationship, $children, $groupData, $state, $context): bool {
                return $this->persistSingularRelation($parent, $relationship, $children, $groupData, $state, $context);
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
            /** @var list<string> $nestedEncrypted */
            $nestedEncrypted = [];
            $this->collectPersistencePlan($group->getChildren(), $nestedData, $state, $nestedAttributes, $relationCallbacks, $context, $nestedEncrypted, $beforeSaveCallbacks);

            if ($nestedAttributes !== []) {
                $attributes[$prefix] = $nestedAttributes;
                foreach ($nestedEncrypted as $nestedPath) {
                    $encryptedAttributes[] = "{$prefix}.{$nestedPath}";
                }
            }

            return;
        }

        $this->collectPersistencePlan($group->getChildren(), $data, $state, $attributes, $relationCallbacks, $context, $encryptedAttributes, $beforeSaveCallbacks);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $attributes
     * @param  list<Closure(Model): bool>  $relationCallbacks
     * @param  array<string, mixed>  $context
     * @param  list<string>  $encryptedAttributes
     */
    private function planRepeater(
        Repeater $repeater,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
        array $context,
        array &$encryptedAttributes = [],
    ): void {
        $name = $repeater->getName();
        if ($name === '' || ! array_key_exists($name, $data) || ! is_array($data[$name])) {
            return;
        }

        /** @var array<int|string, mixed> $rows */
        $rows = $data[$name];
        $relationship = $repeater->getRelationship();

        if ($relationship === null) {
            $normalizedRows = array_values($rows);
            $attributes[$name] = $normalizedRows;
            $this->collectEncryptedPathsFromRows($repeater->getChildren(), $normalizedRows, $state, $context, $name, $encryptedAttributes);

            return;
        }

        $relationCallbacks[] = function (Model $parent) use ($relationship, $repeater, $rows, $state, $context): bool {
            return $this->persistRepeaterRelation($parent, $relationship, $repeater, $rows, $state, $context);
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<Closure(Model): bool>  $relationCallbacks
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

        $relationCallbacks[] = static function (Model $parent) use ($relationship, $keys): bool {
            $relation = $parent->{$relationship}();
            if ($relation instanceof BelongsToMany) {
                $changes = $relation->sync($keys);

                return $changes['attached'] !== [] || $changes['detached'] !== [] || $changes['updated'] !== [];
            }

            return false;
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $context
     * @param  list<Closure(Model): void>  $beforeSaveCallbacks
     */
    private function planMorphToRelationship(
        MorphToSelect $field,
        array $data,
        array $context,
        array &$beforeSaveCallbacks,
    ): void {
        $relationship = $field->getRelationship();
        $name = $field->getName();

        if ($relationship === null || $name === '' || ! array_key_exists($name, $data)) {
            return;
        }

        $rawValue = $data[$name];
        if ($rawValue === null || $rawValue === '') {
            $beforeSaveCallbacks[] = static function (Model $parent) use ($relationship): void {
                $relation = $parent->{$relationship}();
                if ($relation instanceof MorphTo) {
                    $relation->dissociate();
                }
            };

            return;
        }

        $reference = $field->toMorphReference($rawValue, $context);
        if ($reference === null) {
            return;
        }

        $beforeSaveCallbacks[] = static function (Model $parent) use ($relationship, $reference): void {
            $relation = $parent->{$relationship}();
            if (! $relation instanceof MorphTo) {
                return;
            }

            $target = $reference->model();
            if ($target instanceof Model) {
                $relation->associate($target);
            }
        };
    }

    /**
     * @param  list<NodeContract>  $children
     * @param  array<string, mixed>  $groupData
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    private function persistSingularRelation(
        Model $parent,
        string $relationship,
        array $children,
        array $groupData,
        array $state,
        array $context,
    ): bool {
        $relation = $parent->{$relationship}();
        if (! $relation instanceof HasOne && ! $relation instanceof MorphOne) {
            return false;
        }

        $childAttributes = [];
        /** @var list<string> $childEncrypted */
        $childEncrypted = [];
        /** @var list<Closure(Model): bool> $nestedCallbacks */
        $nestedCallbacks = [];
        /** @var list<Closure(Model): void> $childBeforeSave */
        $childBeforeSave = [];

        $this->collectPersistencePlan($children, $groupData, $state, $childAttributes, $nestedCallbacks, $context, $childEncrypted, $childBeforeSave);

        $related = $relation->first();
        if ($related instanceof Model) {
            $this->applyModelEncryption($related, $childAttributes, $childEncrypted);
            $related->fill($childAttributes);
            foreach ($childBeforeSave as $callback) {
                $callback($related);
            }
            $changed = $related->isDirty();
            $related->save();
        } else {
            $related = $relation->make([]);
            $this->applyModelEncryption($related, $childAttributes, $childEncrypted);
            $related->fill($childAttributes);
            foreach ($childBeforeSave as $callback) {
                $callback($related);
            }
            $relation->save($related);
            $changed = true;
        }

        foreach ($nestedCallbacks as $callback) {
            if ($callback($related)) {
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    private function persistRepeaterRelation(
        Model $parent,
        string $relationship,
        Repeater $repeater,
        array $rows,
        array $state,
        array $context,
    ): bool {
        $relation = $parent->{$relationship}();

        if ($relation instanceof HasMany || $relation instanceof MorphMany) {
            return $this->syncHasManyRelation($relation, $repeater, $rows, $state, $context);
        }

        if ($relation instanceof BelongsToMany) {
            return $this->syncBelongsToManyRepeater($relation, $repeater, $rows, $state, $context);
        }

        return false;
    }

    /**
     * @param  HasMany<Model, Model>|MorphMany<Model, Model>  $relation
     * @param  array<int|string, mixed>  $rows
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    private function syncHasManyRelation(
        HasMany|MorphMany $relation,
        Repeater $repeater,
        array $rows,
        array $state,
        array $context,
    ): bool {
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
        $changed = false;
        $position = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            /** @var array<string, mixed> $row */
            $rowAttributes = [];
            /** @var list<string> $rowEncrypted */
            $rowEncrypted = [];
            /** @var list<Closure(Model): bool> $nestedCallbacks */
            $nestedCallbacks = [];
            /** @var list<Closure(Model): void> $rowBeforeSave */
            $rowBeforeSave = [];

            $this->collectPersistencePlan($children, $row, $state, $rowAttributes, $nestedCallbacks, $context, $rowEncrypted, $rowBeforeSave);

            // Never allow mass-assignment to mutate the primary key.
            unset($rowAttributes[$relatedKeyName]);

            if ($orderColumn !== null) {
                $rowAttributes[$orderColumn] = $position;
            }

            $incomingKey = $row[$relatedKeyName] ?? ($relatedKeyName === 'id' ? ($row['id'] ?? null) : null);
            $incomingKeyString = is_int($incomingKey) || is_string($incomingKey) ? (string) $incomingKey : '';

            if ($incomingKeyString !== '' && isset($existingByKey[$incomingKeyString])) {
                $model = $existingByKey[$incomingKeyString];
                $this->applyModelEncryption($model, $rowAttributes, $rowEncrypted);
                $model->fill($rowAttributes);
                foreach ($rowBeforeSave as $callback) {
                    $callback($model);
                }
                if ($model->isDirty()) {
                    $changed = true;
                }
                $model->save();
                $retainedKeys[$incomingKeyString] = true;
            } else {
                $model = $relation->make([]);
                $this->applyModelEncryption($model, $rowAttributes, $rowEncrypted);
                $model->fill($rowAttributes);
                foreach ($rowBeforeSave as $callback) {
                    $callback($model);
                }
                $relation->save($model);
                $changed = true;
                $newKey = $model->getKey();
                if (is_int($newKey) || is_string($newKey)) {
                    $retainedKeys[(string) $newKey] = true;
                }
            }

            foreach ($nestedCallbacks as $callback) {
                if ($callback($model)) {
                    $changed = true;
                }
            }

            $position++;
        }

        foreach ($existingByKey as $key => $existingModel) {
            if (! isset($retainedKeys[$key])) {
                $existingModel->delete();
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * @param  BelongsToMany<Model, Model>  $relation
     * @param  array<int|string, mixed>  $rows
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    private function syncBelongsToManyRepeater(
        BelongsToMany $relation,
        Repeater $repeater,
        array $rows,
        array $state,
        array $context,
    ): bool {
        $relatedKeyName = $relation->getRelated()->getKeyName();
        $pivotSchema = $repeater->getPivotSchema();
        $orderColumn = $repeater->getOrderColumn();
        $pivotAccessor = $relation->getPivotAccessor();
        /** @var array<string, Model>|null $existingPivots */
        $existingPivots = null;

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
            /** @var list<string> $pivotEncrypted */
            $pivotEncrypted = [];
            /** @var list<Closure(Model): bool> $unusedCallbacks */
            $unusedCallbacks = [];

            if ($pivotSchema !== []) {
                $this->collectPersistencePlan($pivotSchema, $pivotSource, $state, $pivotAttributes, $unusedCallbacks, $context, $pivotEncrypted);

                if ($pivotEncrypted !== []) {
                    if ($existingPivots === null) {
                        $existingPivots = [];
                        foreach ($relation->get() as $existingRelated) {
                            $existingKey = $existingRelated->getKey();
                            $existingPivot = $existingRelated->getAttribute($pivotAccessor);
                            if ((is_int($existingKey) || is_string($existingKey)) && $existingPivot instanceof Model) {
                                $existingPivots[(string) $existingKey] = $existingPivot;
                            }
                        }
                    }

                    $pivotModel = $existingPivots[(string) $relatedId] ?? $relation->newPivot();
                    $this->applyModelEncryption($pivotModel, $pivotAttributes, $pivotEncrypted);
                }
            }

            if ($orderColumn !== null) {
                $pivotAttributes[$orderColumn] = $position;
            }

            $syncPayload[$relatedId] = $pivotAttributes;
            $position++;
        }

        $changes = $relation->sync($syncPayload);

        return $changes['attached'] !== [] || $changes['detached'] !== [] || $changes['updated'] !== [];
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

        /** @var array<string, true> $seen */
        $seen = [];
        $keys = [];
        foreach ($raw as $entry) {
            if ((! is_int($entry) && ! is_string($entry)) || $entry === '') {
                continue;
            }

            $lookup = (is_int($entry) ? 'i:' : 's:').$entry;
            if (isset($seen[$lookup])) {
                continue;
            }

            $seen[$lookup] = true;
            $keys[] = $entry;
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeSeen')) {
            return $node->canBeSeen($context) !== false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeEdited(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeEdited')) {
            return $node->canBeEdited($context) !== false;
        }

        return true;
    }

    private function shouldEncryptFieldOnModel(FieldContract $node): bool
    {
        if (! $node->isEncrypted()) {
            return false;
        }

        if (method_exists($node, 'shouldEncryptOnModel') && $node->shouldEncryptOnModel()) {
            return true;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return false;
        }

        return $container->make('config')->get('form-builder.security.encrypt_eloquent_attributes', false) === true;
    }

    /**
     * Collect encrypted leaf dot-paths inside JSON repeater rows.
     *
     * @param  list<NodeContract>  $children
     * @param  list<mixed>  $rows
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  list<string>  $encryptedPaths
     */
    private function collectEncryptedPathsFromRows(
        array $children,
        array $rows,
        array $state,
        array $context,
        string $prefix,
        array &$encryptedPaths,
    ): void {
        if ($children === [] || $rows === []) {
            return;
        }

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $this->collectNestedEncryptedPaths($children, $row, $state, $context, "{$prefix}.{$index}", $encryptedPaths);
        }
    }

    /**
     * Collect encrypted leaf dot-paths inside BlockBuilder rows.
     *
     * @param  list<mixed>  $rows
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  list<string>  $encryptedPaths
     */
    private function collectEncryptedPathsFromBlocks(
        BlockBuilder $builder,
        array $rows,
        array $state,
        array $context,
        string $prefix,
        array &$encryptedPaths,
    ): void {
        if ($rows === []) {
            return;
        }

        $typeKey = $builder->getTypeKey();
        $dataKey = $builder->getDataKey();

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = $row[$typeKey] ?? null;
            if (! is_string($type) || $type === '') {
                continue;
            }

            $block = $builder->getBlock($type);
            if ($block === null || ! $block->canBeSeen($context)) {
                continue;
            }

            $blockData = $row[$dataKey] ?? null;
            if (! is_array($blockData)) {
                continue;
            }

            $this->collectNestedEncryptedPaths(
                $block->getSchema(),
                $blockData,
                $state,
                $context,
                "{$prefix}.{$index}.{$dataKey}",
                $encryptedPaths,
            );
        }
    }

    /**
     * Recursively gather dot-paths for nested encrypted leaves within JSON structures.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  list<string>  $encryptedPaths
     */
    private function collectNestedEncryptedPaths(
        array $nodes,
        array $data,
        array $state,
        array $context,
        string $prefix,
        array &$encryptedPaths,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $context) || ! $this->nodeCanBeEdited($node, $context)) {
                continue;
            }

            if ($node instanceof Repeater) {
                $name = $node->getName();
                if ($node->getRelationship() === null && $name !== '' && array_key_exists($name, $data) && is_array($data[$name])) {
                    $this->collectEncryptedPathsFromRows(
                        $node->getChildren(),
                        array_values($data[$name]),
                        $state,
                        $context,
                        "{$prefix}.{$name}",
                        $encryptedPaths,
                    );
                }

                continue;
            }

            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                if ($name !== '' && array_key_exists($name, $data) && is_array($data[$name])) {
                    $this->collectEncryptedPathsFromBlocks(
                        $node,
                        array_values($data[$name]),
                        $state,
                        $context,
                        "{$prefix}.{$name}",
                        $encryptedPaths,
                    );
                }

                continue;
            }

            if ($node instanceof Group) {
                if ($node->getRelationship() !== null) {
                    continue;
                }

                $groupPrefix = $node->getPrefix();
                if ($groupPrefix !== null && $groupPrefix !== '') {
                    if (! array_key_exists($groupPrefix, $data) || ! is_array($data[$groupPrefix])) {
                        continue;
                    }

                    $this->collectNestedEncryptedPaths(
                        $node->getChildren(),
                        $data[$groupPrefix],
                        $state,
                        $context,
                        "{$prefix}.{$groupPrefix}",
                        $encryptedPaths,
                    );

                    continue;
                }

                $this->collectNestedEncryptedPaths($node->getChildren(), $data, $state, $context, $prefix, $encryptedPaths);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->collectNestedEncryptedPaths($node->getChildren(), $data, $state, $context, $prefix, $encryptedPaths);

                continue;
            }

            if (! $node instanceof FieldContract || ! $node->shouldSave($state)) {
                continue;
            }

            $name = $node->getName();
            if ($name !== '' && array_key_exists($name, $data) && $this->shouldEncryptFieldOnModel($node)) {
                $encryptedPaths[] = "{$prefix}.{$name}";
            }
        }
    }

    /**
     * Encrypt opt-in encrypted attributes unless the model already defines a native Laravel encrypted cast.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $encryptedAttributes
     */
    private function applyModelEncryption(Model $model, array &$attributes, array $encryptedAttributes): void
    {
        if ($encryptedAttributes === []) {
            return;
        }

        foreach (array_values(array_unique($encryptedAttributes)) as $attribute) {
            if (! str_contains($attribute, '.')) {
                if (! array_key_exists($attribute, $attributes)) {
                    continue;
                }

                $value = $attributes[$attribute];
                if ($value === null || FieldEncryption::isEncrypted($value)) {
                    continue;
                }

                if ($model->exists && $value === $model->getRawOriginal($attribute)) {
                    continue;
                }

                if (FieldEncryption::hasNativeEncryptedCast($model, $attribute)) {
                    continue;
                }

                $attributes[$attribute] = $this->encryptAttributeValue($value);

                continue;
            }

            $segments = explode('.', $attribute);
            $rootColumn = array_shift($segments);
            if ($rootColumn === '' || ! array_key_exists($rootColumn, $attributes) || ! is_array($attributes[$rootColumn])) {
                continue;
            }

            if (FieldEncryption::hasNativeEncryptedCast($model, $rootColumn)) {
                continue;
            }

            $this->encryptNestedAttributeLeaf($model, $rootColumn, $attributes[$rootColumn], $segments);
        }
    }

    /**
     * @param  array<array-key, mixed>  $rootArray
     * @param  list<string>  $segments
     */
    private function encryptNestedAttributeLeaf(Model $model, string $rootColumn, array &$rootArray, array $segments): void
    {
        if ($segments === []) {
            return;
        }

        $originalSegments = $segments;
        $lastKey = array_pop($segments);
        $cursor = &$rootArray;

        foreach ($segments as $segment) {
            $resolvedKey = $this->resolveArrayKey($cursor, $segment);
            if ($resolvedKey === null || ! is_array($cursor[$resolvedKey])) {
                return;
            }

            $cursor = &$cursor[$resolvedKey];
        }

        $resolvedLastKey = $this->resolveArrayKey($cursor, $lastKey);
        if ($resolvedLastKey === null) {
            return;
        }

        $value = $cursor[$resolvedLastKey];
        if ($value === null || FieldEncryption::isEncrypted($value)) {
            return;
        }

        if ($model->exists) {
            $rawLeaf = $this->rawOriginalNestedValue($model, $rootColumn, $originalSegments);
            if ($rawLeaf['found'] && $value === $rawLeaf['value']) {
                return;
            }
        }

        $cursor[$resolvedLastKey] = $this->encryptAttributeValue($value);
    }

    private function encryptAttributeValue(mixed $value): string
    {
        $plaintext = is_string($value)
            ? $value
            : self::JSON_ENCRYPTION_PREFIX.json_encode($value, JSON_THROW_ON_ERROR);

        return Crypt::encryptString($plaintext);
    }

    /**
     * @param  list<string>  $segments
     * @return array{found: bool, value: mixed}
     */
    private function rawOriginalNestedValue(Model $model, string $rootColumn, array $segments): array
    {
        $raw = $model->getRawOriginal($rootColumn);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            }
        }

        if (! is_array($raw)) {
            return ['found' => false, 'value' => null];
        }

        $cursor = $raw;
        foreach ($segments as $segment) {
            $key = $this->resolveArrayKey($cursor, $segment);
            if ($key === null) {
                return ['found' => false, 'value' => null];
            }

            $cursor = $cursor[$key];
        }

        return ['found' => true, 'value' => $cursor];
    }

    /**
     * @param  array<array-key, mixed>  $array
     */
    private function resolveArrayKey(array $array, string $segment): int|string|null
    {
        if (array_key_exists($segment, $array)) {
            return $segment;
        }

        if (ctype_digit($segment)) {
            $intKey = (int) $segment;
            if (array_key_exists($intKey, $array)) {
                return $intKey;
            }
        }

        return null;
    }
}
