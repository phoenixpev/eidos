<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

use stdClass;

/**
 * Normative Engine v2 value model (E10 §0.3–§0.7):
 * explicit T-set whitespace trimming, normalisation, blank/truthy/numeric/bool predicates,
 * canonical equality, and strict parity equality.
 */
final class Values
{
    /**
     * Exact E10 §0.4 N2 character set T (never uses native trim()).
     */
    private const TRIM_CHAR_CLASS = '[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{200B}\x{200E}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    private const NUMERIC_PATTERN = '/^-?\d+(\.\d+)?([eE][+-]?\d+)?\z/';

    /** @var list<string> */
    private const TRUE_STRINGS = ['1', 'true', 'on', 'yes'];

    /** @var list<string> */
    private const FALSE_STRINGS = ['0', 'false', 'off', 'no'];

    /**
     * Trim characters in set T from both ends of a string. May return "".
     */
    public static function trimString(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $trimmed = preg_replace('/^'.self::TRIM_CHAR_CLASS.'+|'.self::TRIM_CHAR_CLASS.'+\z/u', '', $value);

        return is_string($trimmed) ? $trimmed : $value;
    }

    /**
     * Apply normative rule N (N2–N4) recursively to a value read from state, variables, or computed results.
     */
    public static function normalize(mixed $value): mixed
    {
        if ($value === null || is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            $float = (float) $value;
            if (! is_finite($float)) {
                return null;
            }

            return $float == 0.0 ? 0.0 : $float;
        }

        if (is_string($value)) {
            $trimmed = self::trimString($value);

            return $trimmed === '' ? null : $trimmed;
        }

        if ($value instanceof stdClass) {
            $props = get_object_vars($value);
            if ($props === []) {
                return [];
            }

            $map = new stdClass;
            foreach ($props as $k => $v) {
                $key = (string) $k;
                $map->{$key} = self::normalize($v);
            }

            return $map;
        }

        if (is_array($value)) {
            if ($value === []) {
                return [];
            }

            if (array_is_list($value)) {
                $result = [];
                foreach ($value as $item) {
                    $result[] = self::normalize($item);
                }

                return $result;
            }

            $map = [];
            foreach ($value as $k => $v) {
                $map[(string) $k] = self::normalize($v);
            }

            return $map;
        }

        return null;
    }

    public static function isList(mixed $value): bool
    {
        return (is_array($value) && array_is_list($value))
            || ($value instanceof stdClass && get_object_vars($value) === []);
    }

    public static function isMap(mixed $value): bool
    {
        return (is_array($value) && $value !== [] && ! array_is_list($value))
            || ($value instanceof stdClass && get_object_vars($value) !== []);
    }

    /**
     * E10 §0.5: null or empty list/map. false and 0 are NOT blank.
     */
    public static function isBlank(mixed $value): bool
    {
        return $value === null
            || (is_array($value) && $value === [])
            || ($value instanceof stdClass && get_object_vars($value) === []);
    }

    /**
     * E10 §0.5: false for null, false, 0, and empty list/map. true for everything else (incl. "0").
     */
    public static function isTruthy(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }

        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            return is_finite($float) && $float != 0.0;
        }

        if (is_array($value)) {
            return $value !== [];
        }

        if ($value instanceof stdClass) {
            return get_object_vars($value) !== [];
        }

        return true;
    }

    /**
     * E10 §0.5: strictly matches ^-?\d+(\.\d+)?([eE][+-]?\d+)?$ for strings.
     */
    public static function toNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            return is_finite($float) ? Numbers::normalizeZero($float) : null;
        }

        if (is_string($value) && preg_match(self::NUMERIC_PATTERN, $value) === 1) {
            $float = (float) $value;

            return is_finite($float) ? Numbers::normalizeZero($float) : null;
        }

        return null;
    }

    /**
     * E10 §0.5: case-sensitive Laravel accepted/declined sets.
     */
    public static function toBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            $float = (float) $value;
            if (! is_finite($float)) {
                return null;
            }
            if ($float === 1.0) {
                return true;
            }
            if ($float === 0.0) {
                return false;
            }

            return null;
        }

        if (is_string($value)) {
            if (in_array($value, self::TRUE_STRINGS, true)) {
                return true;
            }
            if (in_array($value, self::FALSE_STRINGS, true)) {
                return false;
            }
        }

        return null;
    }

    /**
     * E10 §0.6 canonical equality, evaluated top to bottom.
     */
    public static function eq(mixed $a, mixed $b, bool $ci = false): bool
    {
        // 1. Either side null
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }

        // 2. Both lists (includes [] and {}) -> set equality
        if (self::isList($a) && self::isList($b)) {
            /** @var list<mixed> $listA */
            $listA = $a instanceof stdClass ? [] : $a;
            /** @var list<mixed> $listB */
            $listB = $b instanceof stdClass ? [] : $b;
            foreach ($listA as $itemA) {
                $found = false;
                foreach ($listB as $itemB) {
                    if (self::eq($itemA, $itemB, $ci)) {
                        $found = true;
                        break;
                    }
                }
                if (! $found) {
                    return false;
                }
            }

            foreach ($listB as $itemB) {
                $found = false;
                foreach ($listA as $itemA) {
                    if (self::eq($itemA, $itemB, $ci)) {
                        $found = true;
                        break;
                    }
                }
                if (! $found) {
                    return false;
                }
            }

            return true;
        }

        // 3. Both maps -> same key set and eq on every value
        if (self::isMap($a) && self::isMap($b)) {
            /** @var array<int|string, mixed> $rawA */
            $rawA = $a instanceof stdClass ? get_object_vars($a) : $a;
            /** @var array<int|string, mixed> $rawB */
            $rawB = $b instanceof stdClass ? get_object_vars($b) : $b;
            if (count($rawA) !== count($rawB)) {
                return false;
            }

            $mapB = [];
            foreach ($rawB as $kb => $vb) {
                $mapB[(string) $kb] = $vb;
            }

            foreach ($rawA as $ka => $va) {
                $key = (string) $ka;
                if (! array_key_exists($key, $mapB)) {
                    return false;
                }
                if (! self::eq($va, $mapB[$key], $ci)) {
                    return false;
                }
            }

            return true;
        }

        // 4. One side list/map, other scalar (or list vs map) -> false
        if (is_array($a) || $a instanceof stdClass || is_array($b) || $b instanceof stdClass) {
            return false;
        }

        // 5. Either side boolean -> toBool(other) === thatBoolean
        if (is_bool($a)) {
            return self::toBool($b) === $a;
        }
        if (is_bool($b)) {
            return self::toBool($a) === $b;
        }

        // 6. Either side number -> toNumber(other) numerically ===
        if (is_int($a) || is_float($a)) {
            $numA = self::toNumber($a);
            $numB = self::toNumber($b);

            return $numA !== null && $numB !== null && $numA === $numB;
        }
        if (is_int($b) || is_float($b)) {
            $numA = self::toNumber($a);
            $numB = self::toNumber($b);

            return $numA !== null && $numB !== null && $numA === $numB;
        }

        // 7. Both strings -> code-point equality (optional ci via mb_strtolower UTF-8)
        if (is_string($a) && is_string($b)) {
            return $ci
                ? mb_strtolower($a, 'UTF-8') === mb_strtolower($b, 'UTF-8')
                : $a === $b;
        }

        return false;
    }

    /**
     * Length used by condition length_* operators (E10 §2):
     * string -> code points, list/map -> count, null -> 0, number/bool -> null.
     */
    public static function length(mixed $value): ?int
    {
        if ($value === null) {
            return 0;
        }

        if (is_string($value)) {
            return mb_strlen($value, 'UTF-8');
        }

        if (is_array($value)) {
            return count($value);
        }

        if ($value instanceof stdClass) {
            return count(get_object_vars($value));
        }

        return null;
    }

    /**
     * Canonical string conversion used by concat, lookup keys, and string functions.
     */
    public static function canonicalString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return Numbers::toCanonicalString($value);
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_array($value) && array_is_list($value)) {
            $parts = [];
            foreach ($value as $item) {
                $parts[] = self::canonicalString($item);
            }

            return implode(', ', $parts);
        }

        return '';
    }

    /**
     * Strict deep equality for parity corpus expectations (E10 §8):
     * types must match, 1 === 1.0, list order matters, map key order does not.
     */
    public static function strictEqual(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || $expected === null) {
            return $actual === null && $expected === null;
        }

        if (is_bool($actual) || is_bool($expected)) {
            return is_bool($actual) && is_bool($expected) && $actual === $expected;
        }

        if ((is_int($actual) || is_float($actual)) && (is_int($expected) || is_float($expected))) {
            $a = (float) $actual;
            $b = (float) $expected;

            return is_finite($a) && is_finite($b) && $a === $b;
        }

        if (is_string($actual) || is_string($expected)) {
            return is_string($actual) && is_string($expected) && $actual === $expected;
        }

        if ($actual instanceof stdClass && $expected instanceof stdClass) {
            return self::strictEqualMaps(get_object_vars($actual), get_object_vars($expected));
        }

        if ($actual instanceof stdClass && is_array($expected)) {
            $obj = get_object_vars($actual);
            if ($obj === [] || $expected === [] || array_is_list($expected)) {
                return false;
            }

            return self::strictEqualMaps($obj, $expected);
        }

        if (is_array($actual) && $expected instanceof stdClass) {
            $obj = get_object_vars($expected);
            if ($obj === [] || $actual === [] || array_is_list($actual)) {
                return false;
            }

            return self::strictEqualMaps($actual, $obj);
        }

        if (is_array($actual) && is_array($expected)) {
            if (count($actual) !== count($expected)) {
                return false;
            }

            if ($actual === []) {
                return true;
            }

            $actualList = array_is_list($actual);
            $expectedList = array_is_list($expected);
            if ($actualList !== $expectedList) {
                return false;
            }

            if ($actualList) {
                $count = count($actual);
                for ($i = 0; $i < $count; $i++) {
                    if (! self::strictEqual($actual[$i], $expected[$i])) {
                        return false;
                    }
                }

                return true;
            }

            return self::strictEqualMaps($actual, $expected);
        }

        return false;
    }

    /**
     * @param  array<int|string, mixed>  $actual
     * @param  array<int|string, mixed>  $expected
     */
    private static function strictEqualMaps(array $actual, array $expected): bool
    {
        if (count($actual) !== count($expected)) {
            return false;
        }

        $expectedMap = [];
        foreach ($expected as $ek => $ev) {
            $expectedMap[(string) $ek] = $ev;
        }

        foreach ($actual as $ak => $av) {
            $key = (string) $ak;
            if (! array_key_exists($key, $expectedMap)) {
                return false;
            }
            if (! self::strictEqual($av, $expectedMap[$key])) {
                return false;
            }
        }

        return true;
    }
}
