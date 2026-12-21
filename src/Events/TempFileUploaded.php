<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

final readonly class TempFileUploaded
{
    public function __construct(
        public string $formId,
        public string $fieldPath,
        public string $token,
        public string $ownerKey,
        public string $mime,
        public int $size,
        public string $disk,
        public string $path,
        public int|string|null $tenantId = null,
    ) {}
}
