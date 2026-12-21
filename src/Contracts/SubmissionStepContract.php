<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Closure;
use Eidos\Forms\Pipelines\SubmissionContext;

interface SubmissionStepContract
{
    /**
     * @param  Closure(SubmissionContext): mixed  $next
     */
    public function handle(SubmissionContext $context, Closure $next): mixed;
}
