<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;

/**
 * Optional companion interface for option providers supplying a bounded candidate set for AI classification.
 */
interface AiClassifiableOptionsContract
{
    public function aiCandidates(OptionContext $context): OptionCollection;
}
