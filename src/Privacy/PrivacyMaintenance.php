<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

use LogicException;

/**
 * Explicit maintenance gate required to update or delete append-only
 * `FormFieldAccessLog` rows (e.g. retention pruning or DSR reason clearing).
 *
 * Uses a stack-scoped re-entrant depth counter cleared strictly in `finally`,
 * never persisted across requests or Octane workers.
 *
 * Fiber caveat: because `$depth` is process-static, callbacks executed via
 * `run()` must not suspend/yield across PHP Fibers (an interleaved Fiber would
 * observe the elevated depth while suspended).
 */
final class PrivacyMaintenance
{
    private static int $depth = 0;

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function run(callable $callback): mixed
    {
        self::$depth++;

        try {
            return $callback();
        } finally {
            self::$depth = max(0, self::$depth - 1);
        }
    }

    public static function isAllowed(): bool
    {
        return self::$depth > 0;
    }

    public static function assertAllowed(string $operation = 'modify'): void
    {
        if (! self::isAllowed()) {
            throw new LogicException("FormFieldAccessLog is append-only; cannot {$operation} outside PrivacyMaintenance::run().");
        }
    }
}
