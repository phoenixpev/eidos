<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

final readonly class DraftRestored
{
    public function __construct(
        public string $formId,
        public string $draftId,
        public string $ownerKey,
        public int|string|null $subjectId,
        public int $fromVersion,
        public int $toVersion,
        public int|string|null $tenantId = null,
    ) {}
}
