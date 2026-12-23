<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Duplicates\DuplicateCandidate;
use Eidos\Forms\Duplicates\DuplicateQuery;

interface DuplicateLookupContract
{
    /**
     * Return pre-narrowed duplicate candidates.
     *
     * Implementations must respect $query->limit and apply tenant and authorization scoping.
     *
     * @return iterable<DuplicateCandidate>
     */
    public function candidates(DuplicateQuery $query): iterable;
}
