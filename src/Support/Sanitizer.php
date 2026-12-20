<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

final class Sanitizer
{
    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    /**
     * Execute sanitizers in declared order for a single field value.
     *
     * @param  list<string|callable>  $sanitizers
     */
    public function sanitizeValue(mixed $value, array $sanitizers): mixed
    {
        foreach ($sanitizers as $sanitizer) {
            $value = $this->applyOne($value, $sanitizer);
        }

        return $value;
    }

    /**
     * Apply per-field sanitizer lists across exact or wildcard dot paths.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, list<string|callable>>  $fieldSanitizers
     * @return array<string, mixed>
     */
    public function sanitizePayload(array $data, array $fieldSanitizers): array
    {
        foreach ($fieldSanitizers as $path => $sanitizers) {
            if ($sanitizers === []) {
                continue;
            }

            $data = PathResolver::transformAtPaths(
                $data,
                [$path],
                fn (mixed $value): mixed => $this->sanitizeValue($value, $sanitizers),
            );
        }

        return $data;
    }

    private function applyOne(mixed $value, string|callable $sanitizer): mixed
    {
        // Check built-in names before is_callable() so PHP functions like trim() do not receive non-strings.
        if (is_string($sanitizer)) {
            $builtIn = match ($sanitizer) {
                'trim' => is_string($value) ? trim($value) : $value,
                'lowercase' => is_string($value) ? mb_strtolower($value) : $value,
                'uppercase' => is_string($value) ? mb_strtoupper($value) : $value,
                'squish' => is_string($value) ? Str::squish($value) : $value,
                'strip_tags' => is_string($value) ? strip_tags($value) : $value,
                'digits_only' => is_string($value) ? (preg_replace('/\D+/', '', $value) ?? '') : $value,
                'null_if_empty' => ($value === '' || (is_string($value) && trim($value) === '')) ? null : $value,
                'boolean' => $this->toBoolean($value),
                default => null,
            };

            if (in_array($sanitizer, ['trim', 'lowercase', 'uppercase', 'squish', 'strip_tags', 'digits_only', 'null_if_empty', 'boolean'], true)) {
                return $builtIn;
            }

            if (class_exists($sanitizer)) {
                $instance = ($this->container ?? IlluminateContainer::getInstance())->make($sanitizer);

                if (! is_callable($instance)) {
                    throw new \InvalidArgumentException("Sanitizer class [{$sanitizer}] must be invokable.");
                }

                return $instance($value);
            }

            if (is_callable($sanitizer)) {
                return $sanitizer($value);
            }

            throw new \InvalidArgumentException("Unknown sanitizer [{$sanitizer}].");
        }

        return $sanitizer($value);
    }

    private function toBoolean(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        $filtered = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $filtered ?? (bool) $value;
    }
}
