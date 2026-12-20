<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Enums;

enum ProjectStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft Project',
            self::Active => 'Active Project',
            self::Archived => 'Archived Project',
        };
    }
}
