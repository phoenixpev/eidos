<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\Fields\Traits\HasModeration;

class KeyValue extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    use HasModeration;

    /** @var list<string> */
    private const array FORBIDDEN_KEYS = ['__proto__', 'constructor', 'prototype'];

    protected string $keyLabel = 'Key';

    protected string $valueLabel = 'Value';

    protected string $addButtonLabel = 'Add row';

    protected bool $reorderable = false;

    protected ?int $maxRows = null;

    protected bool $uniqueKeys = true;

    protected bool $storeAsMap = false;

    public function getComponent(): string
    {
        return 'key-value';
    }

    public function keyLabel(string $label): static
    {
        $this->keyLabel = $label;

        return $this;
    }

    public function getKeyLabel(): string
    {
        return $this->keyLabel;
    }

    public function valueLabel(string $label): static
    {
        $this->valueLabel = $label;

        return $this;
    }

    public function getValueLabel(): string
    {
        return $this->valueLabel;
    }

    public function addButtonLabel(string $label): static
    {
        $this->addButtonLabel = $label;

        return $this;
    }

    public function getAddButtonLabel(): string
    {
        return $this->addButtonLabel;
    }

    public function reorderable(bool $reorderable = true): static
    {
        $this->reorderable = $reorderable;

        return $this;
    }

    public function isReorderable(): bool
    {
        return $this->reorderable;
    }

    public function maxRows(?int $maxRows): static
    {
        $this->maxRows = $maxRows !== null ? max(0, $maxRows) : null;

        return $this;
    }

    public function getMaxRows(): ?int
    {
        return $this->maxRows;
    }

    public function uniqueKeys(bool $unique = true): static
    {
        $this->uniqueKeys = $unique;

        return $this;
    }

    public function hasUniqueKeys(): bool
    {
        return $this->uniqueKeys;
    }

    public function storeAsMap(bool $asMap = true): static
    {
        $this->storeAsMap = $asMap;

        return $this;
    }

    public function storesAsMap(): bool
    {
        return $this->storeAsMap;
    }

    public function getHydrateCallback(): ?Closure
    {
        if ($this->hydrateCallback !== null) {
            return $this->hydrateCallback;
        }

        if (! $this->storeAsMap) {
            return null;
        }

        return static fn (mixed $value): array => self::hydrateMapToRows($value);
    }

    public function getDehydrateCallback(): ?Closure
    {
        if ($this->dehydrateCallback !== null) {
            return $this->dehydrateCallback;
        }

        if (! $this->storeAsMap) {
            return null;
        }

        return static fn (mixed $value): ?array => self::dehydrateRowsToMap($value);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if (! in_array('array', $rules, true)) {
            $rules[] = 'array';
        }

        if ($this->maxRows !== null) {
            $rules[] = "max:{$this->maxRows}";
        }

        $uniqueKeys = $this->uniqueKeys;

        $rules[] = static function (string $attribute, mixed $value, Closure $fail) use ($uniqueKeys): void {
            if (! is_array($value)) {
                return;
            }

            if (! array_is_list($value)) {
                $fail("The {$attribute} field must be a list of key-value entries.");

                return;
            }

            /** @var array<string, true> $seenKeys */
            $seenKeys = [];

            foreach ($value as $index => $row) {
                if (
                    ! is_array($row)
                    || count($row) !== 2
                    || ! array_key_exists('key', $row)
                    || ! array_key_exists('value', $row)
                ) {
                    $fail("Entry {$index} in {$attribute} must contain only key and value fields.");

                    return;
                }

                if (! is_string($row['key']) || ! is_string($row['value'])) {
                    $fail("Entry {$index} in {$attribute} must have string key and value fields.");

                    return;
                }

                $trimmedKey = trim($row['key']);
                if (in_array($trimmedKey, self::FORBIDDEN_KEYS, true)) {
                    $fail("Entry {$index} in {$attribute} uses a forbidden key \"{$trimmedKey}\".");

                    return;
                }

                if (! $uniqueKeys) {
                    continue;
                }

                if ($trimmedKey === '') {
                    $fail("Entry {$index} in {$attribute} must have a non-empty key.");

                    return;
                }

                if (isset($seenKeys[$trimmedKey])) {
                    $fail("Duplicate key \"{$trimmedKey}\" in {$attribute}. Keys must be unique.");

                    return;
                }

                $seenKeys[$trimmedKey] = true;
            }
        };

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        $keySchema = ['type' => 'string'];
        if ($this->uniqueKeys) {
            $keySchema['minLength'] = 1;
        }

        $schema = [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'required' => ['key', 'value'],
                'additionalProperties' => false,
                'properties' => [
                    'key' => $keySchema,
                    'value' => ['type' => 'string'],
                ],
            ],
        ];

        if ($this->maxRows !== null) {
            $schema['maxItems'] = $this->maxRows;
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        if ($this->maxRows === 0) {
            return [];
        }

        return [
            ['key' => 'sample_key', 'value' => 'sample_value'],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{
     *     rule: string,
     *     severity: 'error'|'warning',
     *     path: string|null,
     *     message: string,
     *     meta: array<string, mixed>,
     * }>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        if ($this->storeAsMap && ! $this->uniqueKeys) {
            return [
                [
                    'rule' => 'key_value_map_non_unique_keys',
                    'severity' => 'warning',
                    'path' => $path,
                    'message' => "KeyValue field [{$path}] enables storeAsMap without uniqueKeys; duplicate keys will overwrite earlier values on save.",
                    'meta' => [
                        'storeAsMap' => true,
                        'uniqueKeys' => false,
                    ],
                ],
            ];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'keyLabel' => $this->keyLabel,
            'valueLabel' => $this->valueLabel,
            'addButtonLabel' => $this->addButtonLabel,
            'reorderable' => $this->reorderable,
            'maxRows' => $this->maxRows,
            'uniqueKeys' => $this->uniqueKeys,
            'storeAsMap' => $this->storeAsMap,
        ];
    }

    /**
     * @return list<array{key: string, value: string}>
     */
    private static function hydrateMapToRows(mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            return [];
        }

        $normalizedRows = self::extractRowList($value);
        if ($normalizedRows !== null) {
            return $normalizedRows;
        }

        $rows = [];
        foreach ($value as $key => $entryValue) {
            $rows[] = [
                'key' => (string) $key,
                'value' => self::stringifyValue($entryValue),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string>|null
     */
    private static function dehydrateRowsToMap(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value) || $value === []) {
            return [];
        }

        $map = [];
        $normalizedRows = self::extractRowList($value);

        if ($normalizedRows !== null) {
            foreach ($normalizedRows as $row) {
                $key = trim($row['key']);
                if ($key === '') {
                    continue;
                }

                $map[$key] = $row['value'];
            }

            return $map;
        }

        foreach ($value as $key => $entryValue) {
            $trimmedKey = trim((string) $key);
            if ($trimmedKey === '') {
                continue;
            }

            $map[$trimmedKey] = self::stringifyValue($entryValue);
        }

        return $map;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return list<array{key: string, value: string}>|null
     */
    private static function extractRowList(array $value): ?array
    {
        if (! array_is_list($value)) {
            return null;
        }

        $rows = [];
        foreach ($value as $item) {
            if (
                ! is_array($item)
                || count($item) !== 2
                || ! array_key_exists('key', $item)
                || ! array_key_exists('value', $item)
            ) {
                return null;
            }

            $rows[] = [
                'key' => self::stringifyValue($item['key']),
                'value' => self::stringifyValue($item['value']),
            ];
        }

        return $rows;
    }

    private static function stringifyValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $encoded = json_encode($value);

        return $encoded !== false ? $encoded : '';
    }
}
