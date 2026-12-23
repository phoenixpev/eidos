<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

enum AttemptScope: string
{
    case User = 'user';
    case Email = 'email';
    case Session = 'session';
}
