<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Closure;

/**
 * Defines a server context variable exposed under `$context.*` (E10 §3).
 */
final class ContextVariable
{
    private bool $perRequest = false;

    /**
     * @param  Closure|string|int|float|bool|array<int|string, mixed>|null  $resolver
     */
    private function __construct(
        private readonly Closure|string|int|float|bool|array|null $resolver,
    ) {}

    /**
     * @param  Closure|string|int|float|bool|array<int|string, mixed>|null  $resolver
     */
    public static function make(Closure|string|int|float|bool|array|null $resolver): self
    {
        return new self($resolver);
    }

    public function perRequest(): self
    {
        $clone = clone $this;
        $clone->perRequest = true;

        return $clone;
    }

    public function frozen(): self
    {
        $clone = clone $this;
        $clone->perRequest = false;

        return $clone;
    }

    public function isPerRequest(): bool
    {
        return $this->perRequest;
    }

    /**
     * @return Closure|string|int|float|bool|array<int|string, mixed>|null
     */
    public function getResolver(): Closure|string|int|float|bool|array|null
    {
        return $this->resolver;
    }
}
