<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

enum Actor: string
{
    case Reviewer = 'reviewer';
    case Approver = 'approver';
    case Submitter = 'submitter';
    case System = 'system';
}
