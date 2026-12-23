<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

final class Redactor
{
    public const MASK = '[REDACTED]';

    /**
     * Mask values at exact or wildcard dot paths (e.g. "password", "items.*.secret").
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $redactedPaths
     * @return array<string, mixed>
     */
    public static function redact(array $data, array $redactedPaths): array
    {
        if ($redactedPaths === []) {
            return $data;
        }

        return PathResolver::transformAtPaths(
            $data,
            $redactedPaths,
            static fn (): string => self::MASK,
        );
    }

    /**
     * Replace known submitted string values of length >= 4 inside free-text messages
     * (e.g. upstream provider error responses) with {@see self::MASK}.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function scrub(string $message, array $values): string
    {
        if ($message === '' || $values === []) {
            return $message;
        }

        /** @var array<string, true> $candidates */
        $candidates = [];

        array_walk_recursive($values, static function (mixed $value) use (&$candidates): void {
            if (! is_string($value)) {
                return;
            }

            $trimmed = trim($value);
            if ($trimmed === '' || $trimmed === self::MASK || mb_strlen($trimmed, 'UTF-8') < 4) {
                return;
            }

            $candidates[$trimmed] = true;
        });

        if ($candidates === []) {
            return $message;
        }

        $needles = array_keys($candidates);
        usort(
            $needles,
            static fn (string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8') ?: strlen($b) <=> strlen($a),
        );

        return str_ireplace($needles, self::MASK, $message);
    }
}
