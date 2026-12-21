<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Submissions\ReferenceContext;

interface ReferenceGeneratorContract
{
    /**
     * Generate a globally unique, URL-safe reference string of at most 32 characters.
     * Called inside the submission insert retry loop.
     */
    public function generate(ReferenceContext $context): string;
}
