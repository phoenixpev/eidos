<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum OptionTemplate: string
{
    case Simple = 'simple';
    case WithDescription = 'with_description';
    case AvatarWithSubtitle = 'avatar_with_subtitle';
    case BadgeRow = 'badge_row';
}
