<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\DataProviders\OptionItem;
use stdClass;

class RankingField extends AbstractOptionField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    protected bool $allowTies = false;

    public function getComponent(): string
    {
        return 'ranking';
    }

    /**
     * Store the tie preference flag.
     *
     * Note: server-side validation and JSON Schema currently enforce a strict
     * duplicate-free ordered list; tie-group payloads are not yet supported,
     * so serialized component props always emit `allowTies: false`.
     */
    public function allowTies(bool $allow = true): static
    {
        $this->allowTies = $allow;

        return $this;
    }

    public function allowsTies(): bool
    {
        return $this->allowTies;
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

        $allowedValues = $this->optionProvider === null
            ? array_map(
                static fn (OptionItem $item): string|int => $item->value,
                $this->options,
            )
            : [];

        $rules[] = static function (string $attribute, mixed $value, Closure $fail) use ($allowedValues): void {
            if (! is_array($value)) {
                return;
            }

            if (! array_is_list($value)) {
                $fail("The {$attribute} field must be an ordered list.");

                return;
            }

            /** @var array<string, true> $seen */
            $seen = [];

            foreach ($value as $index => $item) {
                if (! is_string($item) && ! is_int($item)) {
                    $fail("Item {$index} in {$attribute} must be a valid option value.");

                    return;
                }

                if ($allowedValues !== [] && ! in_array($item, $allowedValues, true)) {
                    $fail("Item {$index} in {$attribute} is not a valid option.");

                    return;
                }

                $key = (is_int($item) ? 'i:' : 's:').$item;
                if (isset($seen[$key])) {
                    $fail("The {$attribute} field must not contain duplicate items.");

                    return;
                }

                $seen[$key] = true;
            }
        };

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        $values = [];
        $types = [];
        foreach ($this->options as $item) {
            if (! in_array($item->value, $values, true)) {
                $values[] = $item->value;
            }

            $type = is_int($item->value) ? 'integer' : 'string';
            if (! in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        $itemSchema = [];
        if ($values !== []) {
            $itemSchema['type'] = count($types) === 1 ? $types[0] : $types;
            if ($this->optionProvider === null) {
                $itemSchema['enum'] = $values;
            }
        } else {
            $itemSchema['type'] = ['string', 'integer'];
        }

        return [
            'type' => 'array',
            'uniqueItems' => true,
            'items' => $itemSchema,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        $ordered = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($this->options as $item) {
            $key = (is_int($item->value) ? 'i:' : 's:').$item->value;
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $ordered[] = $item->value;
        }

        return $ordered;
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
        if ($this->options === [] && $this->optionProvider === null) {
            return [
                [
                    'rule' => 'ranking_empty_options',
                    'severity' => 'warning',
                    'path' => $path,
                    'message' => "Ranking field [{$path}] has no options configured.",
                    'meta' => new stdClass,
                ],
            ];
        }

        return [];
    }

    protected function validatesAgainstStaticOptions(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'allowTies' => false,
        ];
    }
}
