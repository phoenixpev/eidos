<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Closure;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\DateRangePicker;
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
use Illuminate\Support\Facades\Crypt;

final class EloquentPersister
{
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

            $this->collectPersistencePlan($schema, $data, $effectiveState, $attributes, $relationCallbacks, $context, $encryptedAttributes);
            $this->applyModelEncryption($record, $attributes, $encryptedAttributes);

            $record->fill($attributes);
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
     */
    private function collectPersistencePlan(
        array $nodes,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
        array $context,
        array &$encryptedAttributes = [],
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $context) || ! $this->nodeCanBeEdited($node, $context)) {
                continue;
            }

            if ($node instanceof Repeater) {
                $this->planRepeater($node, $data, $state, $attributes, $relationCallbacks, $context);

                continue;
            }

            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                if ($name !== '' && array_key_exists($name, $data) && is_array($data[$name])) {
                    $attributes[$name] = array_values($data[$name]);
                }

                continue;
            }

            if ($node instanceof Group) {
                $this->planGroup($node, $data, $state, $attributes, $relationCallbacks, $context, $encryptedAttributes);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->collectPersistencePlan($node->getChildren(), $data, $state, $attributes, $relationCallbacks, $context, $encryptedAttributes);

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
     */
    private function planGroup(
        Group $group,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
        array $context,
        array &$encryptedAttributes = [],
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
            $this->collectPersistencePlan($group->getChildren(), $nestedData, $state, $nestedAttributes, $relationCallbacks, $context);

            if ($nestedAttributes !== []) {
                $attributes[$prefix] = $nestedAttributes;
            }

            return;
        }

        $this->collectPersistencePlan($group->getChildren(), $data, $state, $attributes, $relationCallbacks, $context, $encryptedAttributes);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $attributes
     * @param  list<Closure(Model): bool>  $relationCallbacks
     * @param  array<string, mixed>  $context
     */
    private function planRepeater(
        Repeater $repeater,
        array $data,
        array $state,
        array &$attributes,
        array &$relationCallbacks,
        array $context,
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

        $this->collectPersistencePlan($children, $groupData, $state, $childAttributes, $nestedCallbacks, $context, $childEncrypted);

        $related = $relation->first();
        if ($related instanceof Model) {
            $this->applyModelEncryption($related, $childAttributes, $childEncrypted);
            $related->fill($childAttributes);
            $changed = $related->isDirty();
            $related->save();
        } else {
            $related = $relation->make([]);
            $this->applyModelEncryption($related, $childAttributes, $childEncrypted);
            $related->fill($childAttributes);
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

            $this->collectPersistencePlan($children, $row, $state, $rowAttributes, $nestedCallbacks, $context, $rowEncrypted);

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
                if ($model->isDirty()) {
                    $changed = true;
                }
                $model->save();
                $retainedKeys[$incomingKeyString] = true;
            } else {
                $model = $relation->make([]);
                $this->applyModelEncryption($model, $rowAttributes, $rowEncrypted);
                $model->fill($rowAttributes);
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
            /** @var list<Closure(Model): bool> $unusedCallbacks */
            $unusedCallbacks = [];

            if ($pivotSchema !== []) {
                $this->collectPersistencePlan($pivotSchema, $pivotSource, $state, $pivotAttributes, $unusedCallbacks, $context);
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

        foreach ($encryptedAttributes as $attribute) {
            if (! array_key_exists($attribute, $attributes)) {
                continue;
            }

            $value = $attributes[$attribute];
            if ($value === null || FieldEncryption::isEncrypted($value)) {
                continue;
            }

            if ($this->hasNativeEncryptedCast($model, $attribute)) {
                continue;
            }

            $plaintext = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
            $attributes[$attribute] = Crypt::encryptString($plaintext);
        }
    }

    private function hasNativeEncryptedCast(Model $model, string $attribute): bool
    {
        $casts = $model->getCasts();
        $cast = $casts[$attribute] ?? null;

        if (! is_string($cast) || trim($cast) === '') {
            return false;
        }

        $base = explode(':', trim($cast), 2)[0];
        if (strtolower($base) === 'encrypted') {
            return true;
        }

        return str_starts_with(class_basename($base), 'AsEncrypted');
    }
}
