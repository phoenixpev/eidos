<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

enum IdempotencyStrategy: string
{
    case Header = 'header';
    case NaturalKey = 'natural_key';
    case LookupBeforeWrite = 'lookup_before_write';
    case None = 'none';
}
