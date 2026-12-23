<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Snapshot;

use BackedEnum;
use Closure;
use Stringable;
use UnitEnum;

final class SnapshotNormalizer
{
    public const REDACTED = '[redacted]';

    /** @var list<string> */
    private const EXCLUDED_KEYS = [
        'contextToken',
        'schemaToken',
        'initialValues',
        'originalValues',
        'reviewComments',
        'hydratedSelected',
        'pendingRestore',
        'availableDrafts',
    ];

    public function normalizeValue(mixed $value, bool $redact = false): mixed
    {
        if ($redact) {
            if ($value instanceof Closure) {
                return ['$dynamic' => 'closure'];
            }

            return $value === null ? null : self::REDACTED;
        }

        if ($value instanceof Closure) {
            return ['$dynamic' => 'closure'];
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if (is_object($value)) {
            if ($value instanceof Stringable) {
                return (string) $value;
            }

            return ['$object' => $value::class];
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(
                    fn (mixed $item): mixed => $this->normalizeValue($item, false),
                    $value,
                );
            }

            $normalized = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && in_array($key, self::EXCLUDED_KEYS, true)) {
                    continue;
                }

                $normalized[$key] = $this->normalizeValue($item, false);
            }

            ksort($normalized, SORT_STRING);

            return $normalized;
        }

        return $value;
    }

    public function normalizeRule(mixed $rule): mixed
    {
        if ($rule instanceof Closure) {
            return ['$dynamic' => 'closure'];
        }

        if (is_string($rule)) {
            return $rule;
        }

        if (is_object($rule)) {
            if ($rule instanceof Stringable) {
                return (string) $rule;
            }

            return ['$rule' => $rule::class];
        }

        return $this->normalizeValue($rule);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function sortKeysRecursive(array $data): array
    {
        if (array_is_list($data)) {
            return array_map(
                fn (mixed $item): mixed => is_array($item) ? $this->sortKeysRecursive($item) : $item,
                $data,
            );
        }

        $sorted = [];
        foreach ($data as $key => $value) {
            $sorted[$key] = is_array($value) ? $this->sortKeysRecursive($value) : $value;
        }

        ksort($sorted, SORT_STRING);

        return $sorted;
    }

    /**
     * Recursively remove ignored associative keys for flexible snapshot comparisons.
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $ignore
     * @return array<array-key, mixed>
     */
    public function stripIgnoredKeys(array $data, array $ignore): array
    {
        if ($ignore === []) {
            return $data;
        }

        $ignoreSet = array_fill_keys($ignore, true);

        return $this->stripKeysRecursive($data, $ignoreSet);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, true>  $ignoreSet
     * @return array<array-key, mixed>
     */
    private function stripKeysRecursive(array $data, array $ignoreSet): array
    {
        if (array_is_list($data)) {
            return array_map(
                fn (mixed $item): mixed => is_array($item) ? $this->stripKeysRecursive($item, $ignoreSet) : $item,
                $data,
            );
        }

        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && isset($ignoreSet[$key])) {
                continue;
            }

            $result[$key] = is_array($value) ? $this->stripKeysRecursive($value, $ignoreSet) : $value;
        }

        return $result;
    }
}
