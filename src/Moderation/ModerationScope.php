<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

enum ModerationScope: string
{
    case AllFreeText = 'all_free_text';
    case ExplicitOnly = 'explicit_only';
}
