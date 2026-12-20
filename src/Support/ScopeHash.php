<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

final class ScopeHash
{
    public static function make(?string $tenantId, string $formKey, string $ownerKey, ?string $subjectId): string
    {
        return hash('sha256', json_encode([
            $tenantId ?? '',
            $formKey,
            $ownerKey,
            $subjectId ?? '',
        ], JSON_THROW_ON_ERROR));
    }
}
