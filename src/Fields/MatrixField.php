<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Fields\Traits\HasQuizScoring;
use Eidos\Forms\Reporting\LikertScale;
use Eidos\Forms\Reporting\ReportingMeta;
use Eidos\Forms\Support\Sanitizer;
use Illuminate\Container\Container as IlluminateContainer;
use stdClass;

class MatrixField extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    use HasQuizScoring;
    /** @var list<string> */
    private const array ALLOWED_COLUMN_TYPES = ['radio', 'checkbox', 'select', 'number', 'text'];

    /** @var list<string> */
    private const array ALLOWED_SUMMARIES = ['sum', 'avg', 'min', 'max', 'count'];

    /** @var list<string> */
    private const array FORBIDDEN_KEYS = ['__proto__', 'constructor', 'prototype'];

    /** @var list<string> */
    public const array ALLOWED_ROW_META_KEYS = ['key', '_rowKey', 'label'];

    private const string NUMERIC_STRING_PATTERN = '/^[+-]?(?:\d+\.?\d*|\.\d+)\z/';

    /** @var list<array<string, mixed>> */
    protected array $columns = [];

    /** @var list<array<string, mixed>> */
    protected array $rows = [];

    protected bool $allowAddRows = false;

    protected ?int $minRows = null;

    protected ?int $maxRows = null;

    protected bool $copyDefaultValueFromLastEntry = false;

    /** @var list<FieldContract> */
    protected array $expandableDetailSchema = [];

    protected bool $isLikert = false;

    protected bool $shuffleRows = false;

    /** @var list<string> */
    protected array $pinnedRowKeys = [];

    protected ?string $scaleStackOn = null;

    protected ?ReportingMeta $reportingMeta = null;

    protected ?string $constructName = null;

    public static function likert(string $name, LikertScale|ReportingMeta $scale = LikertScale::Agreement5): self
    {
        $meta = $scale instanceof LikertScale
            ? ReportingMeta::likert($scale)
            : $scale;

        $points = $meta->points ?? ($scale instanceof LikertScale ? $scale->defaultLabels() : []);
        $options = [];
        foreach ($points as $value => $label) {
            $options[] = [
                'value' => $value,
                'label' => $label,
            ];
        }

        $field = static::make($name);
        $field->isLikert = true;
        $field->reportingMeta = $meta;
        $field->columns([
            [
                'key' => 'score',
                'label' => 'Rating',
                'type' => 'radio',
                'options' => $options,
            ],
        ]);

        return $field;
    }

    public function isLikert(): bool
    {
        return $this->isLikert;
    }

    /**
     * @param  list<string>  $pin
     */
    public function shuffleRows(bool $shuffle = true, array $pin = []): static
    {
        $this->shuffleRows = $shuffle;
        $this->pinnedRowKeys = array_values($pin);

        return $this;
    }

    public function shouldShuffleRows(): bool
    {
        return $this->shuffleRows;
    }

    /**
     * @return list<string>
     */
    public function getPinnedRowKeys(): array
    {
        return $this->pinnedRowKeys;
    }

    public function construct(string $construct): static
    {
        $this->constructName = $construct;
        if ($this->reportingMeta !== null) {
            $this->reportingMeta = $this->reportingMeta->withConstruct($construct);
        }

        return $this;
    }

    public function getConstruct(): ?string
    {
        return $this->constructName ?? $this->reportingMeta?->construct;
    }

    public function reverseScored(bool $reverse = true): static
    {
        if ($this->reportingMeta !== null) {
            $this->reportingMeta = $this->reportingMeta->withReverseScored($reverse);
        }

        return $this;
    }

    public function reporting(ReportingMeta $meta): static
    {
        $this->reportingMeta = $this->constructName !== null
            ? $meta->withConstruct($this->constructName)
            : $meta;

        return $this;
    }

    public function getReportingMeta(): ?ReportingMeta
    {
        return $this->reportingMeta;
    }

    public function scaleStackOn(?string $breakpoint): static
    {
        if ($breakpoint !== null && ! in_array($breakpoint, ['sm', 'md'], true)) {
            throw new \InvalidArgumentException("Invalid scaleStackOn breakpoint [{$breakpoint}]. Expected 'sm', 'md', or null.");
        }

        $this->scaleStackOn = $breakpoint;

        return $this;
    }

    public function getScaleStackOn(): ?string
    {
        return $this->scaleStackOn;
    }

    public function getComponent(): string
    {
        return 'matrix';
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     */
    public function columns(array $columns): static
    {
        $normalized = [];

        foreach ($columns as $column) {
            if (array_key_exists('options', $column) && is_array($column['options'])) {
                $column['options'] = $this->normalizeColumnOptions($column['options']);
            }

            $normalized[] = $column;
        }

        $this->columns = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getColumnKeys(): array
    {
        $keys = [];

        foreach ($this->columns as $column) {
            $key = $column['key'] ?? null;
            if (is_string($key) && $key !== '' && ! in_array($key, self::FORBIDDEN_KEYS, true) && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param  array<array-key, array<string, mixed>|string>  $rows
     */
    public function rows(array $rows): static
    {
        if ($rows !== [] && ! array_is_list($rows)) {
            $normalized = [];
            foreach ($rows as $key => $label) {
                if (is_string($label)) {
                    $normalized[] = [
                        'key' => (string) $key,
                        'label' => $label,
                    ];
                } elseif (is_array($label)) {
                    $normalized[] = $label;
                }
            }
            $this->rows = $normalized;

            return $this;
        }

        /** @var list<array<string, mixed>> $listRows */
        $listRows = array_values(array_filter($rows, static fn (mixed $row): bool => is_array($row)));
        $this->rows = $listRows;

        return $this;
    }

    public function allowAddRows(bool $allow = true): static
    {
        $this->allowAddRows = $allow;

        return $this;
    }

    public function minRows(?int $min): static
    {
        $this->minRows = $min !== null ? max(0, $min) : null;

        return $this;
    }

    public function maxRows(?int $max): static
    {
        $this->maxRows = $max !== null ? max(0, $max) : null;

        return $this;
    }

    public function copyDefaultValueFromLastEntry(bool $copy = true): static
    {
        $this->copyDefaultValueFromLastEntry = $copy;

        return $this;
    }

    /**
     * @param  array<FieldContract>  $fields
     */
    public function expandableDetailSchema(array $fields): static
    {
        $this->expandableDetailSchema = array_values($fields);

        return $this;
    }

    /**
     * @return list<FieldContract>
     */
    public function getExpandableDetailSchema(): array
    {
        return $this->expandableDetailSchema;
    }

    /**
     * @param  array<FieldContract>  $fields
     */
    public function withExpandableDetailSchema(array $fields): static
    {
        $clone = clone $this;
        $clone->expandableDetailSchema = array_values($fields);

        return $clone;
    }

    /**
     * @return list<string|callable>
     */
    public function getSanitizers(): array
    {
        $sanitizers = parent::getSanitizers();

        if ($this->expandableDetailSchema === []) {
            return $sanitizers;
        }

        $detailFields = $this->expandableDetailSchema;
        $sanitizers[] = static function (mixed $value) use ($detailFields): mixed {
            if (! is_array($value)) {
                return $value;
            }

            $sanitizer = new Sanitizer;

            foreach ($value as $rowIndex => $row) {
                if (! is_array($row)) {
                    continue;
                }

                foreach ($detailFields as $detailField) {
                    $detailName = $detailField->getName();
                    $detailSanitizers = $detailField->getSanitizers();

                    if ($detailSanitizers === [] || ! array_key_exists($detailName, $row)) {
                        continue;
                    }

                    $row[$detailName] = $sanitizer->sanitizeValue($row[$detailName], $detailSanitizers);
                }

                $value[$rowIndex] = $row;
            }

            return $value;
        };

        return $sanitizers;
    }

    public function getDehydrateCallback(): ?Closure
    {
        $custom = parent::getDehydrateCallback();

        if ($this->expandableDetailSchema === []) {
            return $custom;
        }

        $detailFields = $this->expandableDetailSchema;

        return static function (mixed $value, array $state = []) use ($detailFields, $custom): mixed {
            if (is_array($value)) {
                foreach ($value as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    foreach ($detailFields as $detailField) {
                        if (! $detailField instanceof AbstractField) {
                            continue;
                        }

                        $detailDehydrate = $detailField->getDehydrateCallback();
                        $detailName = $detailField->getName();

                        if ($detailDehydrate === null || ! array_key_exists($detailName, $row)) {
                            continue;
                        }

                        $row[$detailName] = $detailDehydrate($row[$detailName], $row);
                    }

                    $value[$rowIndex] = $row;
                }
            }

            return $custom !== null ? $custom($value, $state) : $value;
        };
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        return $this->getRulesForContext($state, []);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $authContext
     * @return list<mixed>
     */
    public function getRulesForContext(array $state, array $authContext = []): array
    {
        $rules = parent::getRules($state);

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if (! in_array('array', $rules, true)) {
            $rules[] = 'array';
        }

        if ($this->minRows !== null) {
            $rules[] = "min:{$this->minRows}";
        }

        if ($this->maxRows !== null) {
            $rules[] = "max:{$this->maxRows}";
        }

        $rules[] = function (string $attribute, mixed $value, Closure $fail) use ($authContext): void {
            if (! is_array($value)) {
                return;
            }

            if (! array_is_list($value)) {
                $fail("The {$attribute} field must be a list of rows.");

                return;
            }

            $columnsByKey = [];
            foreach ($this->columns as $column) {
                $key = $column['key'] ?? null;
                if (is_string($key) && $key !== '') {
                    $columnsByKey[$key] = $column;
                }
            }

            $detailFieldsByName = [];
            foreach ($this->expandableDetailSchema as $detailField) {
                $detailFieldsByName[$detailField->getName()] = $detailField;
            }

            foreach ($value as $rowIndex => $row) {
                if (! is_array($row)) {
                    $fail("The {$attribute} row {$rowIndex} must be an object.");

                    continue;
                }

                $this->validateMatrixRow($rowIndex, $row, $columnsByKey, $detailFieldsByName, $fail, $authContext);
            }
        };

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        return $this->toJsonSchemaPropertyForContext([], false);
    }

    /**
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    public function toJsonSchemaPropertyForContext(array $authContext = [], bool $includeSensitive = false): array
    {
        $properties = [];
        $required = [];

        foreach ($this->columns as $column) {
            $key = $column['key'] ?? null;
            if (! is_string($key) || $key === '') {
                continue;
            }

            $isRequired = ($column['required'] ?? false) === true;
            if ($isRequired) {
                $required[] = $key;
            }

            $properties[$key] = $this->columnToJsonSchema($column, $isRequired);
        }

        /** @var array<string, true> $omittedDetailNames */
        $omittedDetailNames = [];

        foreach ($this->expandableDetailSchema as $detailField) {
            $detailName = $detailField->getName();

            if (method_exists($detailField, 'canBeSeen') && $detailField->canBeSeen($authContext) === false) {
                $omittedDetailNames[$detailName] = true;

                continue;
            }

            $isSensitive = $detailField->isSensitive() || $detailField->isRedacted() || $detailField->isEncrypted();
            if ($isSensitive && ! $includeSensitive) {
                $omittedDetailNames[$detailName] = true;

                continue;
            }

            $detailSchema = $detailField instanceof ProvidesJsonSchema
                ? $detailField->toJsonSchemaProperty()
                : new stdClass;

            if ($isSensitive) {
                if ($detailSchema instanceof stdClass) {
                    $detailSchema = ['writeOnly' => true];
                } else {
                    $detailSchema['writeOnly'] = true;
                    unset($detailSchema['default'], $detailSchema['examples']);
                }
            }

            $properties[$detailName] = $detailSchema;

            if ($detailField instanceof AbstractField && $detailField->isRequired([]) && ! in_array($detailName, $required, true)) {
                $required[] = $detailName;
            }
        }

        if ($this->columns !== []) {
            foreach (self::ALLOWED_ROW_META_KEYS as $metaKey) {
                if (! array_key_exists($metaKey, $properties) && ! isset($omittedDetailNames[$metaKey])) {
                    $properties[$metaKey] = ['type' => ['string', 'null']];
                }
            }
        }

        $itemSchema = [
            'type' => 'object',
            'properties' => $properties === [] ? new stdClass : $properties,
            'additionalProperties' => $this->columns === [],
        ];

        if ($required !== []) {
            $itemSchema['required'] = $required;
        }

        $schema = [
            'type' => 'array',
            'items' => $itemSchema,
        ];

        if ($this->minRows !== null) {
            $schema['minItems'] = $this->minRows;
        }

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

        $rowCount = max(1, $this->minRows ?? 1);
        $rows = [];

        for ($i = 0; $i < $rowCount; $i++) {
            $row = [];

            if (isset($this->rows[$i]['key']) && is_string($this->rows[$i]['key']) && $this->rows[$i]['key'] !== '') {
                $row['key'] = $this->rows[$i]['key'];
            }

            foreach ($this->columns as $column) {
                $key = $column['key'] ?? null;
                if (! is_string($key) || $key === '') {
                    continue;
                }

                $row[$key] = $this->fakeColumnValue($column, $seed + $i);
            }

            foreach ($this->expandableDetailSchema as $detailField) {
                if ($detailField instanceof ProvidesFakeData) {
                    $row[$detailField->getName()] = $detailField->generateFakeValue($seed + $i, $context);
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{
     *     rule: string,
     *     severity: 'error'|'warning',
     *     path: string|null,
     *     message: string,
     *     meta: array<string, mixed>|stdClass,
     * }>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        $issues = [];

        if ($this->minRows !== null && $this->maxRows !== null && $this->minRows > $this->maxRows) {
            $issues[] = [
                'rule' => 'matrix_invalid_row_bounds',
                'severity' => 'error',
                'path' => $path,
                'message' => "Matrix field [{$path}] has minRows ({$this->minRows}) greater than maxRows ({$this->maxRows}).",
                'meta' => [
                    'minRows' => $this->minRows,
                    'maxRows' => $this->maxRows,
                ],
            ];
        }

        /** @var array<string, true> $seenKeys */
        $seenKeys = [];

        foreach ($this->columns as $index => $column) {
            $key = $column['key'] ?? null;
            if (! is_string($key) || trim($key) === '') {
                $issues[] = [
                    'rule' => 'matrix_invalid_column_key',
                    'severity' => 'error',
                    'path' => "{$path}.{$index}",
                    'message' => "Matrix field [{$path}] column at index {$index} must define a non-empty string key.",
                    'meta' => ['index' => $index],
                ];

                continue;
            }

            if (isset($seenKeys[$key])) {
                $issues[] = [
                    'rule' => 'matrix_duplicate_column_key',
                    'severity' => 'error',
                    'path' => "{$path}.{$key}",
                    'message' => "Matrix field [{$path}] has duplicate column key [{$key}].",
                    'meta' => ['columnKey' => $key],
                ];
            } else {
                $seenKeys[$key] = true;
            }

            if (array_key_exists('type', $column) && $column['type'] !== null) {
                $type = $column['type'];
                if (! is_string($type) || ! in_array($type, self::ALLOWED_COLUMN_TYPES, true)) {
                    $typeLabel = is_scalar($type) ? (string) $type : get_debug_type($type);
                    $issues[] = [
                        'rule' => 'matrix_invalid_column_type',
                        'severity' => 'warning',
                        'path' => "{$path}.{$key}",
                        'message' => "Matrix field [{$path}] column [{$key}] uses unrecognized type [{$typeLabel}].",
                        'meta' => [
                            'columnKey' => $key,
                            'type' => $type,
                        ],
                    ];
                }
            }

            if (array_key_exists('summary', $column) && $column['summary'] !== null && $column['summary'] !== '') {
                $summary = $column['summary'];
                if (! is_string($summary) || ! in_array($summary, self::ALLOWED_SUMMARIES, true)) {
                    $summaryLabel = is_scalar($summary) ? (string) $summary : get_debug_type($summary);
                    $issues[] = [
                        'rule' => 'matrix_invalid_summary',
                        'severity' => 'error',
                        'path' => "{$path}.{$key}",
                        'message' => "Matrix field [{$path}] column [{$key}] uses invalid summary [{$summaryLabel}]. Allowed: sum, avg, min, max, count.",
                        'meta' => [
                            'columnKey' => $key,
                            'summary' => $summary,
                        ],
                    ];
                }
            }
        }

        foreach ($this->expandableDetailSchema as $detailField) {
            if ($detailField instanceof ProvidesLintChecks) {
                foreach ($detailField->lintIssues("{$path}.*.{$detailField->getName()}", $context) as $detailIssue) {
                    $issues[] = $detailIssue;
                }
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $detailContext = $context;
        unset($detailContext['path']);

        $serializedDetails = [];
        foreach ($this->expandableDetailSchema as $field) {
            if (method_exists($field, 'canBeSeen') && $field->canBeSeen($detailContext) === false) {
                continue;
            }

            $serializedDetails[] = $field->toArray($detailContext);
        }

        $props = [
            'columns' => $this->columns,
            'rows' => $this->rows,
            'allowAddRows' => $this->allowAddRows,
            'minRows' => $this->minRows,
            'maxRows' => $this->maxRows,
            'copyDefaultValueFromLastEntry' => $this->copyDefaultValueFromLastEntry,
            'expandableDetailSchema' => $serializedDetails,
        ];

        if ($this->isLikert) {
            $props['likert'] = true;
        }

        if ($this->scaleStackOn !== null) {
            $props['scaleStackOn'] = $this->scaleStackOn;
        }

        if ($this->reportingMeta !== null) {
            $props['reporting'] = $this->reportingMeta->toArray();
        }

        return $props;
    }

    /**
     * @param  array<array-key, mixed>  $rawOptions
     * @return list<array<string, mixed>>
     */
    private function normalizeColumnOptions(array $rawOptions): array
    {
        $normalized = [];
        $isList = array_is_list($rawOptions);

        foreach ($rawOptions as $key => $entry) {
            if ($entry instanceof OptionItem) {
                $normalized[] = $entry->toArray();

                continue;
            }

            if (is_array($entry) && array_key_exists('value', $entry)) {
                $item = [];
                foreach ($entry as $entryKey => $entryValue) {
                    if (is_string($entryKey)) {
                        $item[$entryKey] = $entryValue;
                    }
                }

                if (! array_key_exists('label', $item) && (is_string($item['value'] ?? null) || is_int($item['value'] ?? null))) {
                    $item['label'] = (string) $item['value'];
                }

                $normalized[] = $item;

                continue;
            }

            if ($isList && (is_string($entry) || is_int($entry))) {
                $normalized[] = [
                    'value' => $entry,
                    'label' => (string) $entry,
                ];

                continue;
            }

            if (is_string($entry) || is_int($entry)) {
                $normalized[] = [
                    'value' => $key,
                    'label' => (string) $entry,
                ];
            }
        }

        return $normalized;
    }

    /**
     * @param  array<mixed>  $row
     * @param  array<string, array<string, mixed>>  $columnsByKey
     * @param  array<string, FieldContract>  $detailFieldsByName
     * @param  array<string, mixed>  $authContext
     */
    private function validateMatrixRow(
        int $rowIndex,
        array $row,
        array $columnsByKey,
        array $detailFieldsByName,
        Closure $fail,
        array $authContext = [],
    ): void {
        foreach (array_keys($row) as $cellKey) {
            if (! is_string($cellKey)) {
                $fail("Row {$rowIndex} must use string column keys.");

                continue;
            }

            if (in_array($cellKey, self::FORBIDDEN_KEYS, true)) {
                $fail("Row {$rowIndex} contains forbidden key [{$cellKey}].");

                continue;
            }

            if (
                $columnsByKey !== []
                && ! array_key_exists($cellKey, $columnsByKey)
                && ! array_key_exists($cellKey, $detailFieldsByName)
                && ! in_array($cellKey, self::ALLOWED_ROW_META_KEYS, true)
            ) {
                $fail("Row {$rowIndex} contains unknown column [{$cellKey}].");
            }
        }

        foreach ($columnsByKey as $columnKey => $column) {
            $cellValue = array_key_exists($columnKey, $row) ? $row[$columnKey] : null;
            $this->validateMatrixCell($rowIndex, $columnKey, $column, $cellValue, $fail);
        }

        if ($detailFieldsByName !== []) {
            $this->validateExpandableDetails($rowIndex, $row, $detailFieldsByName, $fail, $authContext);
        }
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private function validateMatrixCell(
        int $rowIndex,
        string $columnKey,
        array $column,
        mixed $cellValue,
        Closure $fail,
    ): void {
        $isRequired = ($column['required'] ?? false) === true;
        $type = is_string($column['type'] ?? null) ? $column['type'] : 'text';
        $options = $this->extractColumnOptionValues($column);

        if ($isRequired && $this->isMatrixCellEmpty($cellValue)) {
            $fail("Row {$rowIndex} column [{$columnKey}] is required.");

            return;
        }

        if ($cellValue === null || ($type !== 'checkbox' && $cellValue === '')) {
            return;
        }

        if ($type === 'number') {
            $numeric = $this->toFiniteFloat($cellValue);
            if ($numeric === null) {
                $fail("Row {$rowIndex} column [{$columnKey}] must be a number.");

                return;
            }

            $min = $this->toOptionalFloat($column['min'] ?? null);
            if ($min !== null && $numeric < $min) {
                $fail("Row {$rowIndex} column [{$columnKey}] must be at least {$min}.");
            }

            $max = $this->toOptionalFloat($column['max'] ?? null);
            if ($max !== null && $numeric > $max) {
                $fail("Row {$rowIndex} column [{$columnKey}] must be at most {$max}.");
            }

            return;
        }

        if ($type === 'text') {
            if (! is_string($cellValue)) {
                $fail("Row {$rowIndex} column [{$columnKey}] must be a string.");

                return;
            }

            $length = mb_strlen($cellValue);
            $min = $this->toOptionalFloat($column['min'] ?? null);
            if ($min !== null && $length < $min) {
                $fail("Row {$rowIndex} column [{$columnKey}] must be at least {$min} characters.");
            }

            $max = $this->toOptionalFloat($column['max'] ?? null);
            if ($max !== null && $length > $max) {
                $fail("Row {$rowIndex} column [{$columnKey}] must be at most {$max} characters.");
            }

            return;
        }

        if ($type === 'radio' || $type === 'select') {
            if (! is_string($cellValue) && ! is_int($cellValue)) {
                $fail("Row {$rowIndex} column [{$columnKey}] must be a valid option.");

                return;
            }

            if ($options !== null && ! in_array($cellValue, $options, true)) {
                $fail("Row {$rowIndex} column [{$columnKey}] contains an invalid option.");
            }

            return;
        }

        if ($type === 'checkbox') {
            if ($options !== null) {
                if (! is_array($cellValue) || ! array_is_list($cellValue)) {
                    $fail("Row {$rowIndex} column [{$columnKey}] must be a list of selected options.");

                    return;
                }

                foreach ($cellValue as $item) {
                    if ((! is_string($item) && ! is_int($item)) || ! in_array($item, $options, true)) {
                        $fail("Row {$rowIndex} column [{$columnKey}] contains an invalid option.");

                        return;
                    }
                }

                return;
            }

            if (! is_bool($cellValue)) {
                $fail("Row {$rowIndex} column [{$columnKey}] must be a boolean.");
            }
        }
    }

    /**
     * @param  array<mixed>  $row
     * @param  array<string, FieldContract>  $detailFieldsByName
     * @param  array<string, mixed>  $authContext
     */
    private function validateExpandableDetails(
        int $rowIndex,
        array $row,
        array $detailFieldsByName,
        Closure $fail,
        array $authContext = [],
    ): void {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('validator')) {
            return;
        }

        $factory = $container->make('validator');

        /** @var array<string, mixed> $rowState */
        $rowState = [];
        foreach ($row as $key => $val) {
            if (is_string($key)) {
                $rowState[$key] = $val;
            }
        }

        $rules = [];
        $messages = [];
        $attributes = [];

        foreach ($detailFieldsByName as $detailName => $detailField) {
            if (method_exists($detailField, 'canBeSeen') && $detailField->canBeSeen($authContext) === false) {
                continue;
            }

            $fieldRules = $detailField->getRules($rowState);
            if ($detailField instanceof AbstractField && $detailField->isRequired($rowState) && ! in_array('required', $fieldRules, true)) {
                array_unshift($fieldRules, 'required');
            }

            if ($fieldRules !== []) {
                $rules[$detailName] = $fieldRules;
            }

            foreach ($detailField->getValidationMessages() as $ruleKey => $message) {
                $scopedKey = str_starts_with($ruleKey, "{$detailName}.") ? $ruleKey : "{$detailName}.{$ruleKey}";
                $messages[$scopedKey] = $message;
            }

            $attr = $detailField->getValidationAttribute();
            if ($attr !== null && $attr !== '') {
                $attributes[$detailName] = $attr;
            }
        }

        if ($rules === []) {
            return;
        }

        $validator = $factory->make($rowState, $rules, $messages, $attributes);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $fail("Row {$rowIndex}: {$error}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $column
     * @return non-empty-list<int|string>|null
     */
    private function extractColumnOptionValues(array $column): ?array
    {
        if (! isset($column['options']) || ! is_array($column['options']) || $column['options'] === []) {
            return null;
        }

        $values = [];

        foreach ($column['options'] as $option) {
            if ($option instanceof OptionItem) {
                $values[] = $option->value;

                continue;
            }

            if (is_array($option) && array_key_exists('value', $option)) {
                $optionValue = $option['value'];
                if (is_string($optionValue) || is_int($optionValue)) {
                    $values[] = $optionValue;
                }
            }
        }

        return $values === [] ? null : $values;
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     */
    private function columnToJsonSchema(array $column, bool $isRequired): array
    {
        $type = is_string($column['type'] ?? null) ? $column['type'] : 'text';
        $options = $this->extractColumnOptionValues($column);

        if ($type === 'number') {
            $schema = ['type' => $isRequired ? 'number' : ['number', 'null']];
            $min = $this->toOptionalFloat($column['min'] ?? null);
            $max = $this->toOptionalFloat($column['max'] ?? null);
            if ($min !== null) {
                $schema['minimum'] = $min;
            }
            if ($max !== null) {
                $schema['maximum'] = $max;
            }

            return $schema;
        }

        if ($type === 'checkbox') {
            if ($options !== null) {
                return [
                    'type' => 'array',
                    'items' => ['enum' => $options],
                ];
            }

            return ['type' => 'boolean'];
        }

        if ($type === 'radio' || $type === 'select') {
            if ($options !== null) {
                return ['enum' => $isRequired ? $options : [...$options, null]];
            }

            return ['type' => $isRequired ? ['string', 'integer'] : ['string', 'integer', 'null']];
        }

        $schema = ['type' => $isRequired ? 'string' : ['string', 'null']];
        $min = $this->toOptionalFloat($column['min'] ?? null);
        $max = $this->toOptionalFloat($column['max'] ?? null);
        if ($min !== null) {
            $schema['minLength'] = max(0, (int) $min);
        }
        if ($max !== null) {
            $schema['maxLength'] = max(0, (int) $max);
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private function fakeColumnValue(array $column, int $seed): mixed
    {
        $key = is_string($column['key'] ?? null) ? $column['key'] : 'value';
        $type = is_string($column['type'] ?? null) ? $column['type'] : 'text';
        $options = $this->extractColumnOptionValues($column);

        if ($type === 'number') {
            $min = $this->toOptionalFloat($column['min'] ?? null);
            $max = $this->toOptionalFloat($column['max'] ?? null);

            if ($min !== null && $max !== null) {
                $value = ($min + $max) / 2;

                return floor($value) === $value ? (int) $value : round($value, 2);
            }

            if ($min !== null) {
                return floor($min) === $min ? (int) $min : $min;
            }

            if ($max !== null) {
                $candidate = min(1.0, $max);

                return floor($candidate) === $candidate ? (int) $candidate : $candidate;
            }

            return 1 + (abs($seed) % 10);
        }

        if ($type === 'radio' || $type === 'select') {
            return $options !== null ? $options[0] : 'sample';
        }

        if ($type === 'checkbox') {
            return $options !== null ? [$options[0]] : true;
        }

        $sample = "Sample {$key}";
        $min = $this->toOptionalFloat($column['min'] ?? null);
        $max = $this->toOptionalFloat($column['max'] ?? null);

        if ($min !== null && mb_strlen($sample) < (int) $min) {
            $sample = str_pad($sample, (int) $min, 'x');
        }

        if ($max !== null && mb_strlen($sample) > (int) $max) {
            $sample = mb_substr($sample, 0, max(0, (int) $max));
        }

        return $sample;
    }

    private function isMatrixCellEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private function toFiniteFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            return is_finite($float) ? $float : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || preg_match(self::NUMERIC_STRING_PATTERN, $trimmed) !== 1) {
                return null;
            }

            $float = (float) $trimmed;

            return is_finite($float) ? $float : null;
        }

        return null;
    }

    private function toOptionalFloat(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        $float = (float) $value;

        return is_finite($float) ? $float : null;
    }
}
