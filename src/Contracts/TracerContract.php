<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Enums\SpanKind;

interface TracerContract
{
    /**
     * Execute `$callback` inside a tracing span with the given scalar attributes.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @param  array<string, scalar>  $attributes
     * @return TReturn
     */
    public function span(
        string $name,
        callable $callback,
        array $attributes = [],
        SpanKind $kind = SpanKind::Internal,
    ): mixed;
}
