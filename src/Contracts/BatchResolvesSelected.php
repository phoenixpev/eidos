<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;

/**
 * Optional companion interface for option providers that resolve multiple fields'
 * selected values in a single batched query.
 */
interface BatchResolvesSelected
{
    /**
     * @param  array<string, array{values: list<int|string>, dependencies: array<string, mixed>}>  $requests
     * @return array<string, list<OptionItem>>
     */
    public function resolveSelectedBatch(array $requests, OptionContext $context): array;
}
