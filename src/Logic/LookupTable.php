<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Exceptions\FormulaException;

/**
 * Immutable lookup table definition for formula `lookup()` and `lookup_range()` (E10 §5.5).
 */
final readonly class LookupTable
{
    /**
     * @param  'map'|'ranges'  $type
     * @param  array<string, string|int|float|bool|null>  $mapEntries
     * @param  list<array{0: float, 1: string|int|float|bool|null}>  $rangeEntries
     */
    private function __construct(
        private string $type,
        private array $mapEntries,
        private array $rangeEntries,
        private string|int|float|bool|null $default = null,
        private bool $serverOnly = false,
        private string $name = '',
    ) {}

    /**
     * @param  array<int|string, string|int|float|bool|null>  $entries
     */
    public static function map(
        array $entries,
        string|int|float|bool|null $default = null,
        bool $serverOnly = false,
        int $maxEntries = Engine::MAX_LOOKUP_ENTRIES,
        string $name = 'map',
    ): self {
        if (count($entries) > $maxEntries) {
            throw FormulaException::invalidAst("Lookup table [{$name}] exceeds maximum of {$maxEntries} entries.");
        }

        $normalized = [];
        foreach ($entries as $key => $value) {
            $canonicalKey = Values::canonicalString($key);
            $normalized[$canonicalKey] = self::validateScalar($name, $value);
        }

        return new self(
            type: 'map',
            mapEntries: $normalized,
            rangeEntries: [],
            default: self::validateScalar($name, $default),
            serverOnly: $serverOnly,
            name: $name,
        );
    }

    /**
     * @param  list<array{0: int|float, 1: string|int|float|bool|null}>  $entries
     */
    public static function ranges(
        array $entries,
        string|int|float|bool|null $default = null,
        bool $serverOnly = false,
        int $maxEntries = Engine::MAX_LOOKUP_ENTRIES,
        string $name = 'ranges',
    ): self {
        if (count($entries) > $maxEntries) {
            throw FormulaException::invalidAst("Lookup table [{$name}] exceeds maximum of {$maxEntries} entries.");
        }

        $normalized = [];
        $previousBound = null;

        foreach ($entries as $entry) {
            if (! is_array($entry) || ! array_key_exists(0, $entry) || ! array_key_exists(1, $entry)) {
                throw FormulaException::tableOrder($name);
            }

            $rawBound = $entry[0];
            if (! is_int($rawBound) && ! is_float($rawBound)) {
                throw FormulaException::tableOrder($name);
            }

            $bound = (float) $rawBound;
            if (! is_finite($bound)) {
                throw FormulaException::tableOrder($name);
            }

            if ($previousBound !== null && $bound <= $previousBound) {
                throw FormulaException::tableOrder($name);
            }

            $previousBound = $bound;
            $normalized[] = [$bound == 0.0 ? 0.0 : $bound, self::validateScalar($name, $entry[1])];
        }

        return new self(
            type: 'ranges',
            mapEntries: [],
            rangeEntries: $normalized,
            default: self::validateScalar($name, $default),
            serverOnly: $serverOnly,
            name: $name,
        );
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public static function fromArray(string $name, array $spec, int $maxEntries = Engine::MAX_LOOKUP_ENTRIES): self
    {
        $type = $spec['type'] ?? null;
        $entries = $spec['entries'] ?? null;
        $default = $spec['default'] ?? null;
        $serverOnly = (bool) ($spec['serverOnly'] ?? false);

        if (
            $default !== null
            && ! is_bool($default)
            && ! is_string($default)
            && ! is_int($default)
            && ! is_float($default)
        ) {
            throw FormulaException::invalidAst("Lookup table [{$name}] default must be a JSON scalar or null.");
        }

        if ($type === 'map' && is_array($entries)) {
            /** @var array<int|string, string|int|float|bool|null> $entries */
            return self::map($entries, $default, $serverOnly, $maxEntries, $name);
        }

        if ($type === 'ranges' && is_array($entries) && array_is_list($entries)) {
            /** @var list<array{0: int|float, 1: string|int|float|bool|null}> $entries */
            return self::ranges($entries, $default, $serverOnly, $maxEntries, $name);
        }

        throw FormulaException::invalidAst("Lookup table [{$name}] must have type [map] or [ranges].");
    }

    /**
     * @return 'map'|'ranges'
     */
    public function getType(): string
    {
        return $this->type;
    }

    public function isServerOnly(): bool
    {
        return $this->serverOnly;
    }

    public function getDefault(): string|int|float|bool|null
    {
        return $this->default;
    }

    public function lookup(mixed $key, mixed $overrideDefault = null, bool $hasOverride = false): mixed
    {
        $fallback = $hasOverride ? $overrideDefault : $this->default;

        if ($this->type !== 'map' || $key === null) {
            return $fallback;
        }

        if (is_array($key)) {
            return $fallback;
        }

        $canonicalKey = Values::canonicalString($key);
        if (! array_key_exists($canonicalKey, $this->mapEntries)) {
            return $fallback;
        }

        return $this->mapEntries[$canonicalKey];
    }

    public function lookupRange(mixed $value, mixed $overrideDefault = null, bool $hasOverride = false): mixed
    {
        $fallback = $hasOverride ? $overrideDefault : $this->default;

        if ($this->type !== 'ranges') {
            return $fallback;
        }

        $num = Values::toNumber($value);
        if ($num === null || $this->rangeEntries === []) {
            return $fallback;
        }

        $matched = $fallback;
        foreach ($this->rangeEntries as [$bound, $entryValue]) {
            if ($bound <= $num) {
                $matched = $entryValue;
            } else {
                break;
            }
        }

        return $matched;
    }

    /**
     * @return array{type: 'map', entries: array<string, string|int|float|bool|null>, default: string|int|float|bool|null}|array{type: 'ranges', entries: list<array{0: float, 1: string|int|float|bool|null}>, default: string|int|float|bool|null}
     */
    public function toSchemaArray(): array
    {
        if ($this->type === 'map') {
            return [
                'type' => 'map',
                'entries' => $this->mapEntries,
                'default' => $this->default,
            ];
        }

        return [
            'type' => 'ranges',
            'entries' => $this->rangeEntries,
            'default' => $this->default,
        ];
    }

    private static function validateScalar(string $name, mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_bool($value) || is_string($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value) && is_finite($value)) {
            return $value == 0.0 ? 0.0 : $value;
        }

        throw FormulaException::invalidAst("Lookup table [{$name}] values must be JSON scalars or null.");
    }
}
