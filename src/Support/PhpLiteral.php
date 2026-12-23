<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use InvalidArgumentException;

/**
 * Deterministic PHP literal serializer for safe code generation with zero raw interpolation.
 */
final class PhpLiteral
{
    /**
     * Format a string as a safe, deterministic PHP literal that round-trips byte-for-byte.
     */
    public static function string(string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) !== 1) {
            return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
        }

        $escaped = preg_replace_callback(
            '/[\x00-\x1F\x7F\\\\"$]/',
            static function (array $matches): string {
                $char = $matches[0];

                return match ($char) {
                    '\\' => '\\\\',
                    '"' => '\\"',
                    '$' => '\\$',
                    "\n" => '\\n',
                    "\r" => '\\r',
                    "\t" => '\\t',
                    default => sprintf('\\x%02X', ord($char)),
                };
            },
            $value,
        );

        return '"'.($escaped ?? '').'"';
    }

    public static function nullableString(?string $value): string
    {
        return $value === null ? 'null' : self::string($value);
    }

    /**
     * Format a scalar, null, or nested array value as a deterministic PHP literal.
     */
    public static function value(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('Non-finite float values cannot be serialized as PHP literals.');
            }

            return var_export($value, true);
        }

        if (is_string($value)) {
            return self::string($value);
        }

        if (is_array($value)) {
            $isList = array_is_list($value);
            $parts = [];

            foreach ($value as $key => $item) {
                $renderedItem = self::value($item);
                $parts[] = $isList
                    ? $renderedItem
                    : self::value($key).' => '.$renderedItem;
            }

            return '['.implode(', ', $parts).']';
        }

        throw new InvalidArgumentException(sprintf(
            'Unsupported PHP literal type [%s].',
            get_debug_type($value),
        ));
    }
}
