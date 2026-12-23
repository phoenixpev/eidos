<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class TranslationsImported
{
    public function __construct(
        public string $formKey,
        public string $locale,
        public int $imported,
        public int $skipped,
        public int $warnings,
        public int|string|null $tenantId = null,
    ) {}
}
