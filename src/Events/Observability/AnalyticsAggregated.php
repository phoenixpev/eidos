<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Observability;

final readonly class AnalyticsAggregated
{
    public function __construct(
        public string $date,
        public int $fieldRows,
        public int $funnelRows,
    ) {}
}
