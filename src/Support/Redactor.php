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
}
