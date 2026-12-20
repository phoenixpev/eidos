<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

/**
 * Resolves root dot paths (`foo.bar`, `items.0.qty`), current repeater row paths
 * (`$.qty`), and parent frame paths (`../currency`, `../../field`).
 *
 * `$frames` holds nested row arrays ordered outermost-to-innermost (excluding `$root`).
 * Stepping above root returns `null`.
 */
final class PathResolver
{
    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $frames
     */
    public static function resolve(array $root, string $path, array $frames = []): mixed
    {
        if ($path === '') {
            return null;
        }

        /** @var list<array<string, mixed>> $stack */
        $stack = [$root, ...$frames];
        $currentIndex = count($stack) - 1;

        if (str_starts_with($path, '$.')) {
            return self::get($stack[$currentIndex], substr($path, 2));
        }

        if ($path === '$') {
            return $stack[$currentIndex];
        }

        if (str_starts_with($path, '../')) {
            $remainder = $path;
            $upCount = 0;

            while (str_starts_with($remainder, '../')) {
                $upCount++;
                $remainder = substr($remainder, 3);
            }

            $targetIndex = $currentIndex - $upCount;
            if ($targetIndex < 0) {
                return null;
            }

            return $remainder === ''
                ? $stack[$targetIndex]
                : self::get($stack[$targetIndex], $remainder);
        }

        return self::get($root, $path);
    }

    /**
     * Resolve a relative path (`$.qty`, `../currency`) to a concrete dot path using frame prefixes.
     *
     * @param  list<string>  $framePrefixes  Outermost-to-innermost row prefixes (e.g. `['items.0']`).
     */
    public static function resolveAbsolutePath(string $path, array $framePrefixes = []): ?string
    {
        if ($path === '') {
            return null;
        }

        /** @var list<string> $stack */
        $stack = ['', ...$framePrefixes];
        $currentIndex = count($stack) - 1;

        if (str_starts_with($path, '$.')) {
            $prefix = $stack[$currentIndex];
            $remainder = substr($path, 2);

            return $prefix === '' ? $remainder : "{$prefix}.{$remainder}";
        }

        if (str_starts_with($path, '../')) {
            $remainder = $path;
            $upCount = 0;

            while (str_starts_with($remainder, '../')) {
                $upCount++;
                $remainder = substr($remainder, 3);
            }

            $targetIndex = $currentIndex - $upCount;
            if ($targetIndex < 0) {
                return null;
            }

            $prefix = $stack[$targetIndex];
            if ($prefix === '') {
                return $remainder !== '' ? $remainder : null;
            }

            return $remainder !== '' ? "{$prefix}.{$remainder}" : $prefix;
        }

        return $path;
    }

    /**
     * @param  array<int|string, mixed>  $data
     */
    public static function get(array $data, string $path, mixed $default = null): mixed
    {
        if ($path === '') {
            return $default;
        }

        if (array_key_exists($path, $data)) {
            return $data[$path];
        }

        $cursor = $data;
        foreach (explode('.', $path) as $segment) {
            if (is_array($cursor) && array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
            } elseif (is_array($cursor) && ctype_digit($segment) && array_key_exists((int) $segment, $cursor)) {
                $cursor = $cursor[(int) $segment];
            } else {
                return $default;
            }
        }

        return $cursor;
    }

    /**
     * @param  array<int|string, mixed>  $data
     */
    public static function exists(array $data, string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (array_key_exists($path, $data)) {
            return true;
        }

        $cursor = $data;
        foreach (explode('.', $path) as $segment) {
            if (is_array($cursor) && array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
            } elseif (is_array($cursor) && ctype_digit($segment) && array_key_exists((int) $segment, $cursor)) {
                $cursor = $cursor[(int) $segment];
            } else {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @param-out array<string, mixed> $data
     */
    public static function set(array &$data, string $path, mixed $value): void
    {
        if ($path === '') {
            return;
        }

        $keys = explode('.', $path);
        $cursor = &$data;

        while (count($keys) > 1) {
            $key = array_shift($keys);
            if (! isset($cursor[$key]) || ! is_array($cursor[$key])) {
                $cursor[$key] = [];
            }

            $cursor = &$cursor[$key];
        }

        $cursor[array_shift($keys)] = $value;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @param-out array<string, mixed> $data
     */
    public static function forget(array &$data, string $path): void
    {
        if ($path === '') {
            return;
        }

        if (array_key_exists($path, $data)) {
            unset($data[$path]);

            return;
        }

        $parts = explode('.', $path);
        $cursor = &$data;

        while (count($parts) > 1) {
            $part = array_shift($parts);
            if (array_key_exists($part, $cursor) && is_array($cursor[$part])) {
                $cursor = &$cursor[$part];
            } else {
                return;
            }
        }

        unset($cursor[array_shift($parts)]);
    }

    /**
     * Remove values matching exact or wildcard (`*`) dot paths.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    public static function forgetAtPaths(array $data, array $paths): array
    {
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }

            /** @var array<string, mixed> $data */
            $data = self::forgetSegments($data, explode('.', $path));
        }

        return $data;
    }

    /**
     * Apply a transformer to every existing value matching exact or wildcard (`*`) dot paths.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $paths
     * @param  callable(mixed): mixed  $transformer
     * @return array<string, mixed>
     */
    public static function transformAtPaths(array $data, array $paths, callable $transformer): array
    {
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }

            /** @var array<string, mixed> $data */
            $data = self::transformSegments($data, explode('.', $path), $transformer);
        }

        return $data;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @param  list<string>  $segments
     * @param  callable(mixed): mixed  $transformer
     * @return array<int|string, mixed>
     */
    private static function transformSegments(array $data, array $segments, callable $transformer): array
    {
        $segment = array_shift($segments);
        if ($segment === null) {
            return $data;
        }

        if ($segment === '*') {
            foreach ($data as $key => $value) {
                if ($segments === []) {
                    $data[$key] = $transformer($value);
                } elseif (is_array($value)) {
                    $data[$key] = self::transformSegments($value, $segments, $transformer);
                }
            }

            return $data;
        }

        $matchedKey = null;
        if (array_key_exists($segment, $data)) {
            $matchedKey = $segment;
        } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $data)) {
            $matchedKey = (int) $segment;
        }

        if ($matchedKey === null) {
            return $data;
        }

        if ($segments === []) {
            $data[$matchedKey] = $transformer($data[$matchedKey]);
        } elseif (is_array($data[$matchedKey])) {
            $data[$matchedKey] = self::transformSegments($data[$matchedKey], $segments, $transformer);
        }

        return $data;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @param  list<string>  $segments
     * @return array<int|string, mixed>
     */
    private static function forgetSegments(array $data, array $segments): array
    {
        $segment = array_shift($segments);
        if ($segment === null) {
            return $data;
        }

        if ($segment === '*') {
            foreach ($data as $key => $value) {
                if ($segments === []) {
                    unset($data[$key]);
                } elseif (is_array($value)) {
                    $data[$key] = self::forgetSegments($value, $segments);
                }
            }

            return $data;
        }

        $matchedKey = null;
        if (array_key_exists($segment, $data)) {
            $matchedKey = $segment;
        } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $data)) {
            $matchedKey = (int) $segment;
        }

        if ($matchedKey === null) {
            return $data;
        }

        if ($segments === []) {
            unset($data[$matchedKey]);
        } elseif (is_array($data[$matchedKey])) {
            $data[$matchedKey] = self::forgetSegments($data[$matchedKey], $segments);
        }

        return $data;
    }
}
