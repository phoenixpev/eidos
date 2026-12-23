<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

enum VerificationChannel: string
{
    case Email = 'email';
    case Sms = 'sms';
}
