<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum SoftValidationMode: string
{
    case Informational = 'informational';
    case RequireAcknowledgement = 'require_acknowledgement';
}
