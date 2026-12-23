<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

final readonly class StoredFileRef
{
    public function __construct(
        public string $disk,
        public string $path,
        public ?string $fieldPath = null,
        public ?string $originalName = null,
        public ?string $mimeType = null,
        public ?int $sizeBytes = null,
    ) {}
}
