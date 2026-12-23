<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

enum AiCapability: string
{
    case Classify = 'classify';
    case Extract = 'extract';
    case Scaffold = 'scaffold';
}
