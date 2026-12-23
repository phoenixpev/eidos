<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

final readonly class ScannerUnhealthy
{
    public function __construct(
        public string $driver,
        public string $reason,
        public int $consecutiveFailures = 0,
        public ?string $engineVersion = null,
        public int|string|null $tenantId = null,
    ) {}

    /**
     * Return a redacted event payload with zero filenames, file bytes, raw tokens, or paths.
     *
     * @return array{
     *     driver: string,
     *     reason: string,
     *     consecutive_failures: int,
     *     engine_version: ?string,
     *     tenant_id: int|string|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'driver' => $this->driver,
            'reason' => $this->reason,
            'consecutive_failures' => $this->consecutiveFailures,
            'engine_version' => $this->engineVersion,
            'tenant_id' => $this->tenantId,
        ];
    }
}
