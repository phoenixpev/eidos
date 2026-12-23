<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

enum DeclinePolicy: string
{
    case Void = 'void';
    case NotifyOwner = 'notify_owner';
}
