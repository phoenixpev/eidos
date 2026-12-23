<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum CacheVisibility: string
{
    case Private = 'private';
    case Public = 'public';
}
