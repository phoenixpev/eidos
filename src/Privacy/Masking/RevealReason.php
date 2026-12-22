<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Masking;

enum RevealReason: string
{
    case None = 'none';
    case Optional = 'optional';
    case Required = 'required';
}
