<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Enums\PiiCategory;

enum SubjectIdentifierType: string
{
    case Email = 'email';
    case Phone = 'phone';
    case GovernmentId = 'government_id';
    case UserId = 'user_id';
    case Custom = 'custom';

    public static function inferFromCategory(PiiCategoryContract $category): ?self
    {
        return match ($category->key()) {
            PiiCategory::Email->value => self::Email,
            PiiCategory::Phone->value => self::Phone,
            PiiCategory::GovernmentId->value => self::GovernmentId,
            default => null,
        };
    }
}
