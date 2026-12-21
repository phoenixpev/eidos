<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use DateTimeInterface;
use Eidos\Forms\Drivers\Telemetry\TelemetryEvent;

interface TelemetryDriverContract
{
    public function record(TelemetryEvent $event): void;

    /**
     * @return array{
     *     counts: array<string, int>,
     *     avgDurationMs: float|null,
     *     stepDropOffs: array<string, int>,
     *     topValidationFailures: list<array{fieldPath: string, ruleName: string, count: int}>
     * }
     */
    public function summarize(string $formKey, ?string $tenantId = null, ?DateTimeInterface $since = null): array;

    public function pruneOlderThan(int $days): int;
}
