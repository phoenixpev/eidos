<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;

final class FieldPreset
{
    /** @var array<string, Closure> */
    private static array $presets = [];

    /**
     * @param  Closure(string): AbstractField  $factory
     */
    public static function register(string $name, Closure $factory): void
    {
        self::$presets[$name] = $factory;
    }

    public static function make(string $preset, string $name): AbstractField
    {
        if (! isset(self::$presets[$preset])) {
            throw new \InvalidArgumentException("Field preset [{$preset}] is not registered.");
        }

        $field = (self::$presets[$preset])($name);
        if (! $field instanceof AbstractField) {
            throw new \UnexpectedValueException("Field preset [{$preset}] must return an AbstractField instance.");
        }

        return $field;
    }

    public static function has(string $name): bool
    {
        return isset(self::$presets[$name]);
    }

    public static function forget(string $name): void
    {
        unset(self::$presets[$name]);
    }

    public static function flush(): void
    {
        self::$presets = [];
    }
}
