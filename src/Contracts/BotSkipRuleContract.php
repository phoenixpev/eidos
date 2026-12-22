<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\BotDetection\BotDetectionContext;

interface BotSkipRuleContract
{
    public function shouldSkip(BotDetectionContext $context): bool;
}
