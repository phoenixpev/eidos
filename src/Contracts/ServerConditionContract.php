<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Logic\ServerConditionContext;

interface ServerConditionContract
{
    public function evaluate(ServerConditionContext $context): bool;
}
