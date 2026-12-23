<?php

declare(strict_types=1);

namespace Eidos\Forms\Observability;

use Eidos\Forms\Contracts\TracerContract;
use Eidos\Forms\Enums\SpanKind;

final class NullTracer implements TracerContract
{
    public function span(
        string $name,
        callable $callback,
        array $attributes = [],
        SpanKind $kind = SpanKind::Internal,
    ): mixed {
        return $callback();
    }
}
