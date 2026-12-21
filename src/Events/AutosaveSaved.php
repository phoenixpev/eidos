<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

final readonly class AutosaveSaved
{
    public function __construct(
        public string $formId,
        public string $ownerKey,
        public int|string|null $subjectId,
        public int $version,
        public ?string $lastActiveStep,
        public string $savedAt,
        public ?string $driver = null,
        public int|string|null $tenantId = null,
    ) {}
}
