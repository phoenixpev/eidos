<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

enum ErasureStrategy: string
{
    case Delete = 'delete';
    case Anonymise = 'anonymise';
}
