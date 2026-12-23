<?php

declare(strict_types=1);

namespace Eidos\Forms\Embed;

enum EmbedAuth: string
{
    case Guest = 'guest';
    case Token = 'token';
}
