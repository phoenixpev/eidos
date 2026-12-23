<?php

declare(strict_types=1);

namespace Eidos\Forms\Units;

use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Illuminate\Container\Container;

final class UnitRegistry
{
    /** @var array<string, array<string, UnitDefinition>> */
    private array $dimensions = [];

    /** @var array<string, array<string, UnitDefinition>> */
    private static array $customUnits = [];

    private static ?self $defaultInstance = null;

    /**
     * @param  array<string, array<string, UnitDefinition>>|null  $initialDimensions
     */
    public function __construct(?array $initialDimensions = null)
    {
        if ($initialDimensions !== null) {
            $this->dimensions = $initialDimensions;

            return;
        }

        $this->loadDefaults();
        $this->mergeCustomUnits(self::$customUnits);
    }

    public static function default(): self
    {
        if (self::$defaultInstance === null) {
            self::$defaultInstance = new self;
        }

        return self::$defaultInstance;
    }

    /**
     * Reset cached default registry and custom registrations (useful for tests and Octane isolation).
     */
    public static function flush(): void
    {
        self::$customUnits = [];
        self::$defaultInstance = null;
    }

    public static function register(
        string $dimension,
        string $key,
        float $factor,
        string $symbol,
        float $offset = 0.0,
        ?string $labelKey = null,
        ?string $label = null,
    ): UnitDefinition {
        if ($factor === 0.0 || ! is_finite($factor) || ! is_finite($offset)) {
            throw new InvalidFieldConfigurationException("Unit [{$key}] must define a finite non-zero factor and finite offset.");
        }

        $definition = new UnitDefinition(
            key: $key,
            dimension: $dimension,
            factor: $factor,
            offset: $offset,
            symbol: $symbol,
            labelKey: $labelKey ?? "form-builder::form-builder.units.{$dimension}.{$key}",
            label: $label,
        );

        self::$customUnits[$dimension][$key] = $definition;
        self::default()->dimensions[$dimension][$key] = $definition;

        return $definition;
    }

    public function add(UnitDefinition $definition): self
    {
        if ($definition->factor === 0.0 || ! is_finite($definition->factor) || ! is_finite($definition->offset)) {
            throw new InvalidFieldConfigurationException("Unit [{$definition->key}] must define a finite non-zero factor and finite offset.");
        }

        $this->dimensions[$definition->dimension][$definition->key] = $definition;

        return $this;
    }

    public function hasDimension(string $dimension): bool
    {
        return isset($this->dimensions[$dimension]) && $this->dimensions[$dimension] !== [];
    }

    /**
     * @return list<string>
     */
    public function dimensions(): array
    {
        return array_keys($this->dimensions);
    }

    /**
     * @return array<string, UnitDefinition>
     */
    public function unitsForDimension(string $dimension): array
    {
        return $this->dimensions[$dimension] ?? [];
    }

    public function get(string $dimension, string $key): ?UnitDefinition
    {
        return $this->dimensions[$dimension][$key] ?? null;
    }

    public function find(string $key, ?string $dimension = null): ?UnitDefinition
    {
        if ($dimension !== null) {
            return $this->get($dimension, $key);
        }

        foreach ($this->dimensions as $units) {
            if (isset($units[$key])) {
                return $units[$key];
            }
        }

        return null;
    }

    public function requireUnit(string $dimension, string $key): UnitDefinition
    {
        $definition = $this->get($dimension, $key);
        if ($definition === null) {
            throw new InvalidFieldConfigurationException("Unit [{$key}] is not registered in dimension [{$dimension}].");
        }

        return $definition;
    }

    public function baseUnitKey(string $dimension): ?string
    {
        $units = $this->dimensions[$dimension] ?? [];
        foreach ($units as $definition) {
            if (abs($definition->factor - 1.0) < 1e-12 && abs($definition->offset) < 1e-12) {
                return $definition->key;
            }
        }

        $keys = array_keys($units);

        return $keys[0] ?? null;
    }

    private function loadDefaults(): void
    {
        $packageJsonPath = dirname(__DIR__, 2).'/resources/units/units.json';
        if (is_file($packageJsonPath)) {
            $loaded = $this->loadFromJsonFile($packageJsonPath);
            if ($loaded !== []) {
                $this->mergeCustomUnits($loaded);
            }
        }

        // Fill any missing entries with the canonical inline 8-dimension fallback table.
        foreach (self::builtinDefinitions() as $dimension => $units) {
            foreach ($units as $key => $definition) {
                if (! isset($this->dimensions[$dimension][$key])) {
                    $this->dimensions[$dimension][$key] = $definition;
                }
            }
        }

        $overridePath = $this->configuredRegistryPath();
        if ($overridePath !== null && is_file($overridePath)) {
            $override = $this->loadFromJsonFile($overridePath);
            if ($override !== []) {
                $this->mergeCustomUnits($override);
            }
        }
    }

    private function configuredRegistryPath(): ?string
    {
        try {
            $container = Container::getInstance();
            if (! $container->bound('config')) {
                return null;
            }

            $value = $container->make('config')->get('form-builder.units.registry_path');

            return is_string($value) && trim($value) !== '' ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, array<string, UnitDefinition>>  $map
     */
    private function mergeCustomUnits(array $map): void
    {
        foreach ($map as $dimension => $units) {
            foreach ($units as $key => $definition) {
                $this->dimensions[$dimension][$key] = $definition;
            }
        }
    }

    /**
     * Parse units.json supporting a flat list, { "units": [...] }, or dimension-keyed maps.
     *
     * @return array<string, array<string, UnitDefinition>>
     */
    private function loadFromJsonFile(string $path): array
    {
        $raw = @file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        $result = [];
        $entries = isset($decoded['units']) && is_array($decoded['units'])
            ? $decoded['units']
            : $decoded;

        if (array_is_list($entries)) {
            foreach ($entries as $entry) {
                $definition = $this->parseDefinitionEntry($entry, null, null);
                if ($definition !== null) {
                    $result[$definition->dimension][$definition->key] = $definition;
                }
            }

            return $result;
        }

        foreach ($entries as $dimensionKey => $bucket) {
            if (! is_string($dimensionKey) || ! is_array($bucket)) {
                continue;
            }

            foreach ($bucket as $unitKey => $entry) {
                $fallbackKey = is_string($unitKey) ? $unitKey : null;
                $definition = $this->parseDefinitionEntry($entry, $dimensionKey, $fallbackKey);
                if ($definition !== null) {
                    $result[$definition->dimension][$definition->key] = $definition;
                }
            }
        }

        return $result;
    }

    private function parseDefinitionEntry(mixed $entry, ?string $fallbackDimension, ?string $fallbackKey): ?UnitDefinition
    {
        if (! is_array($entry)) {
            return null;
        }

        $key = isset($entry['key']) && is_string($entry['key']) && $entry['key'] !== ''
            ? $entry['key']
            : $fallbackKey;
        $dimension = isset($entry['dimension']) && is_string($entry['dimension']) && $entry['dimension'] !== ''
            ? $entry['dimension']
            : $fallbackDimension;

        if ($key === null || $dimension === null) {
            return null;
        }

        $rawFactor = $entry['factor'] ?? null;
        if (! is_int($rawFactor) && ! is_float($rawFactor)) {
            return null;
        }

        $factor = (float) $rawFactor;
        if ($factor === 0.0 || ! is_finite($factor)) {
            return null;
        }

        $rawOffset = $entry['offset'] ?? 0.0;
        $offset = (is_int($rawOffset) || is_float($rawOffset)) ? (float) $rawOffset : 0.0;
        if (! is_finite($offset)) {
            return null;
        }

        $symbol = isset($entry['symbol']) && is_string($entry['symbol']) && $entry['symbol'] !== ''
            ? $entry['symbol']
            : $key;
        $labelKey = isset($entry['labelKey']) && is_string($entry['labelKey']) && $entry['labelKey'] !== ''
            ? $entry['labelKey']
            : "form-builder::form-builder.units.{$dimension}.{$key}";
        $label = isset($entry['label']) && is_string($entry['label']) && $entry['label'] !== ''
            ? $entry['label']
            : null;

        return new UnitDefinition(
            key: $key,
            dimension: $dimension,
            factor: $factor,
            offset: $offset,
            symbol: $symbol,
            labelKey: $labelKey,
            label: $label,
        );
    }

    /**
     * Canonical inline default 8-dimension conversion table mirroring resources/units/units.json.
     *
     * @return array<string, array<string, UnitDefinition>>
     */
    public static function builtinDefinitions(): array
    {
        $defs = [
            // Length (base: m)
            ['mm', 'length', 0.001, 0.0, 'mm', 'millimetres'],
            ['cm', 'length', 0.01, 0.0, 'cm', 'centimetres'],
            ['m', 'length', 1.0, 0.0, 'm', 'metres'],
            ['km', 'length', 1000.0, 0.0, 'km', 'kilometres'],
            ['in', 'length', 0.0254, 0.0, 'in', 'inches'],
            ['ft', 'length', 0.3048, 0.0, 'ft', 'feet'],
            ['yd', 'length', 0.9144, 0.0, 'yd', 'yards'],
            ['mi', 'length', 1609.344, 0.0, 'mi', 'miles'],

            // Mass (base: kg)
            ['mg', 'mass', 0.000001, 0.0, 'mg', 'milligrams'],
            ['g', 'mass', 0.001, 0.0, 'g', 'grams'],
            ['kg', 'mass', 1.0, 0.0, 'kg', 'kilograms'],
            ['t', 'mass', 1000.0, 0.0, 't', 'tonnes'],
            ['oz', 'mass', 0.028349523125, 0.0, 'oz', 'ounces'],
            ['lb', 'mass', 0.45359237, 0.0, 'lb', 'pounds'],
            ['st', 'mass', 6.35029318, 0.0, 'st', 'stones'],

            // Volume (base: l)
            ['ml', 'volume', 0.001, 0.0, 'mL', 'millilitres'],
            ['cl', 'volume', 0.01, 0.0, 'cL', 'centilitres'],
            ['l', 'volume', 1.0, 0.0, 'L', 'litres'],
            ['m3', 'volume', 1000.0, 0.0, 'm³', 'cubic metres'],
            ['tsp', 'volume', 0.00492892159375, 0.0, 'tsp', 'US teaspoons'],
            ['tbsp', 'volume', 0.01478676478125, 0.0, 'tbsp', 'US tablespoons'],
            ['fl_oz', 'volume', 0.0295735295625, 0.0, 'fl oz', 'US fluid ounces'],
            ['cup', 'volume', 0.2365882365, 0.0, 'cup', 'US cups'],
            ['pt', 'volume', 0.473176473, 0.0, 'pt', 'US pints'],
            ['qt', 'volume', 0.946352946, 0.0, 'qt', 'US quarts'],
            ['gal', 'volume', 3.785411784, 0.0, 'gal', 'US gallons'],
            ['imp_pt', 'volume', 0.56826125, 0.0, 'imp pt', 'imperial pints'],
            ['imp_gal', 'volume', 4.54609, 0.0, 'imp gal', 'imperial gallons'],

            // Temperature (base: K)
            ['K', 'temperature', 1.0, 0.0, 'K', 'kelvin'],
            ['C', 'temperature', 1.0, 273.15, '°C', 'degrees Celsius'],
            ['F', 'temperature', 0.5555555555555556, 255.37222222222223, '°F', 'degrees Fahrenheit'],

            // Area (base: m2)
            ['mm2', 'area', 0.000001, 0.0, 'mm²', 'square millimetres'],
            ['cm2', 'area', 0.0001, 0.0, 'cm²', 'square centimetres'],
            ['m2', 'area', 1.0, 0.0, 'm²', 'square metres'],
            ['ha', 'area', 10000.0, 0.0, 'ha', 'hectares'],
            ['km2', 'area', 1000000.0, 0.0, 'km²', 'square kilometres'],
            ['in2', 'area', 0.00064516, 0.0, 'in²', 'square inches'],
            ['ft2', 'area', 0.09290304, 0.0, 'ft²', 'square feet'],
            ['yd2', 'area', 0.83612736, 0.0, 'yd²', 'square yards'],
            ['ac', 'area', 4046.8564224, 0.0, 'ac', 'acres'],
            ['mi2', 'area', 2589988.110336, 0.0, 'mi²', 'square miles'],

            // Speed (base: m/s)
            ['m/s', 'speed', 1.0, 0.0, 'm/s', 'metres per second'],
            ['km/h', 'speed', 0.2777777777777778, 0.0, 'km/h', 'kilometres per hour'],
            ['mph', 'speed', 0.44704, 0.0, 'mph', 'miles per hour'],
            ['ft/s', 'speed', 0.3048, 0.0, 'ft/s', 'feet per second'],
            ['kn', 'speed', 0.5144444444444445, 0.0, 'kn', 'knots'],

            // Data (base: B)
            ['b', 'data', 0.125, 0.0, 'b', 'bits'],
            ['B', 'data', 1.0, 0.0, 'B', 'bytes'],
            ['KB', 'data', 1000.0, 0.0, 'KB', 'kilobytes'],
            ['MB', 'data', 1000000.0, 0.0, 'MB', 'megabytes'],
            ['GB', 'data', 1000000000.0, 0.0, 'GB', 'gigabytes'],
            ['TB', 'data', 1000000000000.0, 0.0, 'TB', 'terabytes'],
            ['KiB', 'data', 1024.0, 0.0, 'KiB', 'kibibytes'],
            ['MiB', 'data', 1048576.0, 0.0, 'MiB', 'mebibytes'],
            ['GiB', 'data', 1073741824.0, 0.0, 'GiB', 'gibibytes'],
            ['TiB', 'data', 1099511627776.0, 0.0, 'TiB', 'tebibytes'],

            // Time (base: s)
            ['ms', 'time', 0.001, 0.0, 'ms', 'milliseconds'],
            ['s', 'time', 1.0, 0.0, 's', 'seconds'],
            ['min', 'time', 60.0, 0.0, 'min', 'minutes'],
            ['h', 'time', 3600.0, 0.0, 'h', 'hours'],
            ['d', 'time', 86400.0, 0.0, 'd', 'days'],
            ['wk', 'time', 604800.0, 0.0, 'wk', 'weeks'],
        ];

        $map = [];
        foreach ($defs as [$key, $dimension, $factor, $offset, $symbol, $label]) {
            $labelSlug = str_replace('/', '_', $key);
            $map[$dimension][$key] = new UnitDefinition(
                key: $key,
                dimension: $dimension,
                factor: $factor,
                offset: $offset,
                symbol: $symbol,
                labelKey: "form-builder::units.{$labelSlug}",
                label: $label,
            );
        }

        return $map;
    }
}
