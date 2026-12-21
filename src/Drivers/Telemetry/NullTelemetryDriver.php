<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Telemetry;

use DateTimeInterface;
use Eidos\Forms\Contracts\TelemetryDriverContract;

final class NullTelemetryDriver implements TelemetryDriverContract
{
    public function record(TelemetryEvent $event): void {}

    /**
     * @return array{
     *     counts: array<string, int>,
     *     avgDurationMs: float|null,
     *     stepDropOffs: array<string, int>,
     *     topValidationFailures: list<array{fieldPath: string, ruleName: string, count: int}>
     * }
     */
    public function summarize(string $formKey, ?string $tenantId = null, ?DateTimeInterface $since = null): array
    {
        return [
            'counts' => [],
            'avgDurationMs' => null,
            'stepDropOffs' => [],
            'topValidationFailures' => [],
        ];
    }

    public function pruneOlderThan(int $days): int
    {
        return 0;
    }
}
