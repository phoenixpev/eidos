<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

final readonly class ScannerHealth
{
    public function __construct(
        public bool $healthy,
        public string $driver,
        public ?string $engineVersion = null,
        public ?string $reason = null,
        public ?int $latencyMs = null,
    ) {}

    public static function healthy(string $driver, ?string $engineVersion = null, ?int $latencyMs = null): self
    {
        return new self(
            healthy: true,
            driver: $driver,
            engineVersion: $engineVersion,
            latencyMs: $latencyMs,
        );
    }

    public static function unhealthy(
        string $driver,
        string $reason,
        ?string $engineVersion = null,
        ?int $latencyMs = null,
    ): self {
        return new self(
            healthy: false,
            driver: $driver,
            engineVersion: $engineVersion,
            reason: $reason,
            latencyMs: $latencyMs,
        );
    }

    /**
     * @return array{healthy: bool, driver: string, engine_version: ?string, reason: ?string, latency_ms: ?int}
     */
    public function toArray(): array
    {
        return [
            'healthy' => $this->healthy,
            'driver' => $this->driver,
            'engine_version' => $this->engineVersion,
            'reason' => $this->reason,
            'latency_ms' => $this->latencyMs,
        ];
    }
}
