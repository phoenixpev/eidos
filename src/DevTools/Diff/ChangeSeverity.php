<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

enum ChangeSeverity: string
{
    case Breaking = 'breaking';
    case Warning = 'warning';
    case Info = 'info';
}
