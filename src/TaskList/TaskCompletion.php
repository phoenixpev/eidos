<?php

declare(strict_types=1);

namespace Eidos\Forms\TaskList;

enum TaskCompletion: string
{
    case Explicit = 'explicit';
    case Auto = 'auto';
}
