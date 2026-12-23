<?php

declare(strict_types=1);

namespace Eidos\Forms\Downstream;

enum DownstreamScope: string
{
    case LaterSteps = 'later_steps';
    case All = 'all';
}
