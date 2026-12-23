<?php

declare(strict_types=1);

namespace Eidos\Forms\Observability;

use Eidos\Forms\Enums\SpanKind;

/**
 * Request-scoped trace stack recording span metadata in memory without static state.
 * Safe for long-lived Octane/FrankenPHP/Swoole workers when bound with $app->scoped().
 */
final class TraceContext
{
    private const MAX_RECORDED_SPANS = 250;

    /** @var list<array{name: string, kind: string, attributes: array<string, scalar>, error: bool}> */
    private array $recorded = [];

    /** @var list<string> */
    private array $stack = [];

    /** @var array<string, int> */
    private array $gauges = [];

    /**
     * @param  array<string, scalar>  $attributes
     */
    public function enter(string $name, SpanKind $kind, array $attributes = []): void
    {
        $this->stack[] = $name;

        if (count($this->recorded) < self::MAX_RECORDED_SPANS) {
            $this->recorded[] = [
                'name' => $name,
                'kind' => $kind->value,
                'attributes' => $attributes,
                'error' => false,
            ];
        }
    }

    public function markLastError(): void
    {
        $lastIndex = count($this->recorded) - 1;
        if ($lastIndex >= 0) {
            $this->recorded[$lastIndex]['error'] = true;
        }
    }

    public function leave(): void
    {
        array_pop($this->stack);
    }

    public function currentSpan(): ?string
    {
        $count = count($this->stack);

        return $count > 0 ? $this->stack[$count - 1] : null;
    }

    /**
     * @return list<array{name: string, kind: string, attributes: array<string, scalar>, error: bool}>
     */
    public function recordedSpans(): array
    {
        return $this->recorded;
    }

    public function hasRecorded(string $name): bool
    {
        foreach ($this->recorded as $span) {
            if ($span['name'] === $name) {
                return true;
            }
        }

        return false;
    }

    public function recordGauge(string $name, int $value): void
    {
        $this->gauges[$name] = $value;
    }

    /**
     * @return array<string, int>
     */
    public function gauges(): array
    {
        return $this->gauges;
    }

    public function flush(): void
    {
        $this->recorded = [];
        $this->stack = [];
        $this->gauges = [];
    }
}
