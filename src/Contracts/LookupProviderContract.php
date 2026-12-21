<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\DataProviders\LookupContext;
use Eidos\Forms\DataProviders\LookupResult;

interface LookupProviderContract
{
    public function lookup(mixed $value, LookupContext $context): LookupResult;
}
