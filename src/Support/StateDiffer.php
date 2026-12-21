<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

final class StateDiffer
{
    /**
     * Compare raw before/after state arrays and return changed fields with redacted paths masked.
     *
     * Unchanged fields (including unchanged redacted fields) are omitted.
     * Changed redacted paths preserve null transitions and mask non-null values to Redactor::MASK.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<string>  $redactedPaths
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function diff(array $old, array $new, array $redactedPaths = []): array
    {
        $patternSegmentLists = self::compilePatterns($redactedPaths);
        /** @var array<string, array{old: mixed, new: mixed}> $changes */
        $changes = [];

        self::diffAssociative($old, $new, [], $patternSegmentLists, $changes);

        return $changes;
    }

    /**
     * @param  array<int|string, mixed>  $old
     * @param  array<int|string, mixed>  $new
     * @param  list<string>  $prefixSegments
     * @param  list<list<string>>  $patternSegmentLists
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    private static function diffAssociative(
        array $old,
        array $new,
        array $prefixSegments,
        array $patternSegmentLists,
        array &$changes,
    ): void {
        /** @var list<int|string> $keys */
        $keys = array_keys($old);
        foreach (array_keys($new) as $newKey) {
            if (! array_key_exists($newKey, $old)) {
                $keys[] = $newKey;
            }
        }

        foreach ($keys as $key) {
            $oldExists = array_key_exists($key, $old);
            $newExists = array_key_exists($key, $new);
            $oldValue = $oldExists ? $old[$key] : null;
            $newValue = $newExists ? $new[$key] : null;

            if (self::valuesEqual($oldValue, $newValue)) {
                continue;
            }

            $currentSegments = [...$prefixSegments, (string) $key];
            $path = implode('.', $currentSegments);

            if (self::matchesAnyPattern($currentSegments, $patternSegmentLists)) {
                $changes[$path] = [
                    'old' => $oldValue === null ? null : Redactor::MASK,
                    'new' => $newValue === null ? null : Redactor::MASK,
                ];

                continue;
            }

            if (
                is_array($oldValue)
                && is_array($newValue)
                && self::shouldRecurseAsGroup($oldValue, $newValue)
            ) {
                self::diffAssociative($oldValue, $newValue, $currentSegments, $patternSegmentLists, $changes);

                continue;
            }

            $changes[$path] = [
                'old' => self::maskValuePreservingNull($oldValue, $currentSegments, $patternSegmentLists),
                'new' => self::maskValuePreservingNull($newValue, $currentSegments, $patternSegmentLists),
            ];
        }
    }

    /**
     * @param  array<int|string, mixed>  $oldValue
     * @param  array<int|string, mixed>  $newValue
     */
    private static function shouldRecurseAsGroup(array $oldValue, array $newValue): bool
    {
        if ($oldValue === [] && $newValue === []) {
            return false;
        }

        $oldAssociativeOrEmpty = $oldValue === [] || ! array_is_list($oldValue);
        $newAssociativeOrEmpty = $newValue === [] || ! array_is_list($newValue);

        return $oldAssociativeOrEmpty && $newAssociativeOrEmpty;
    }

    /**
     * @param  list<string>  $currentSegments
     * @param  list<list<string>>  $patternSegmentLists
     */
    private static function maskValuePreservingNull(
        mixed $value,
        array $currentSegments,
        array $patternSegmentLists,
    ): mixed {
        if ($value === null) {
            return null;
        }

        if (self::matchesAnyPattern($currentSegments, $patternSegmentLists)) {
            return Redactor::MASK;
        }

        if (! is_array($value) || ! self::hasNestedPatternPrefix($currentSegments, $patternSegmentLists)) {
            return $value;
        }

        $masked = [];
        foreach ($value as $key => $item) {
            $masked[$key] = self::maskValuePreservingNull(
                $item,
                [...$currentSegments, (string) $key],
                $patternSegmentLists,
            );
        }

        return $masked;
    }

    private static function valuesEqual(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            if (array_is_list($a) !== array_is_list($b) || count($a) !== count($b)) {
                return false;
            }

            if (array_is_list($a)) {
                foreach ($a as $index => $item) {
                    if (! self::valuesEqual($item, $b[$index])) {
                        return false;
                    }
                }

                return true;
            }

            foreach ($a as $key => $item) {
                if (! array_key_exists($key, $b) || ! self::valuesEqual($item, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    /**
     * @param  list<string>  $redactedPaths
     * @return list<list<string>>
     */
    private static function compilePatterns(array $redactedPaths): array
    {
        $compiled = [];
        foreach ($redactedPaths as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '') {
                $compiled[] = explode('.', $trimmed);
            }
        }

        return $compiled;
    }

    /**
     * @param  list<string>  $segments
     * @param  list<list<string>>  $patternSegmentLists
     */
    private static function matchesAnyPattern(array $segments, array $patternSegmentLists): bool
    {
        $segmentCount = count($segments);

        foreach ($patternSegmentLists as $patternSegments) {
            if (count($patternSegments) !== $segmentCount) {
                continue;
            }

            $matched = true;
            foreach ($patternSegments as $index => $patternSegment) {
                if ($patternSegment !== '*' && $patternSegment !== $segments[$index]) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $segments
     * @param  list<list<string>>  $patternSegmentLists
     */
    private static function hasNestedPatternPrefix(array $segments, array $patternSegmentLists): bool
    {
        $segmentCount = count($segments);

        foreach ($patternSegmentLists as $patternSegments) {
            if (count($patternSegments) <= $segmentCount) {
                continue;
            }

            $matched = true;
            foreach ($segments as $index => $segment) {
                if ($patternSegments[$index] !== '*' && $patternSegments[$index] !== $segment) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }
}
