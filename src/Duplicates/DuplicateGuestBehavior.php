<?php

declare(strict_types=1);

namespace Eidos\Forms\Duplicates;

enum DuplicateGuestBehavior: string
{
    case Silent = 'silent';
    case VerifiedOnly = 'verified_only';
}
