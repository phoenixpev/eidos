<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface NodeContract
{
    public function getName(): string;

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function isVisible(array $state, array $context = []): bool;

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array;
}
