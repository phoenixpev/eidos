<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Config;

final readonly class McpConfig
{
    public ?string $description;

    public function __construct(
        public bool $enabled = false,
        ?string $description = null,
    ) {
        $this->description = self::normalizeOptionalText($description);
    }

    private static function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
