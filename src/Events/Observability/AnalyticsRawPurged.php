<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Observability;

final readonly class AnalyticsRawPurged
{
    public function __construct(
        public int $deletedCount,
        public string $cutoffDate,
    ) {}
}
