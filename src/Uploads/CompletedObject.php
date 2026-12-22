<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use InvalidArgumentException;

final readonly class CompletedObject
{
    public function __construct(
        public string $disk,
        public string $path,
        public int $size,
        public ?string $sha256 = null,
        public ?string $detectedMime = null,
        public ?string $etag = null,
    ) {
        if (trim($this->disk) === '') {
            throw new InvalidArgumentException('Completed object disk cannot be empty.');
        }

        if (trim($this->path) === '') {
            throw new InvalidArgumentException('Completed object path cannot be empty.');
        }

        if ($this->size < 0) {
            throw new InvalidArgumentException('Completed object size must be non-negative.');
        }
    }
}
