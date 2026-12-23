<?php

declare(strict_types=1);

namespace Eidos\Forms\TaskList;

enum TaskStatus: string
{
    case NotStarted = 'not_started';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case CannotStartYet = 'cannot_start_yet';
    case NotApplicable = 'not_applicable';
}
