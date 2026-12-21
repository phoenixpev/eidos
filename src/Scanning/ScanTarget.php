<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

final readonly class ScanTarget
{
    public function __construct(
        public string $disk,
        public string $path,
        public int $size,
        public ?string $sha256 = null,
        public ?string $mime = null,
        public string $uploadId = '',
    ) {
        if ($this->disk === '') {
            throw new InvalidArgumentException('Scan target disk cannot be empty.');
        }

        if ($this->path === '') {
            throw new InvalidArgumentException('Scan target path cannot be empty.');
        }

        if ($this->size < 0) {
            throw new InvalidArgumentException('Scan target size must be non-negative.');
        }
    }

    /**
     * Open a read-only stream for the target object on its configured disk.
     *
     * @return resource
     */
    public function stream(): mixed
    {
        $stream = Storage::disk($this->disk)->readStream($this->path);

        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to open read stream for scan target.');
        }

        return $stream;
    }
}
