<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Capacity\CapacityContext;

interface CapacityProviderContract
{
    /**
     * @return array<string|int, int|null> Option value => capacity (null = unlimited)
     */
    public function capacities(CapacityContext $context): array;
}
