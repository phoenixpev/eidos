<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

final readonly class CompleteUploadRequest
{
    /** @var list<array{partNumber: int, etag: string}> */
    public array $parts;

    /** @var list<string> */
    public array $acceptedTypes;

    /**
     * @param  list<array{partNumber: int, etag: string}>  $parts
     * @param  list<string>  $acceptedTypes
     */
    public function __construct(
        array $parts = [],
        public ?string $clientSha256 = null,
        array $acceptedTypes = [],
        public ?int $maxFileSizeBytes = null,
        public ?string $checksumAlgorithm = null,
    ) {
        $this->parts = array_values($parts);
        $this->acceptedTypes = array_values($acceptedTypes);
    }
}
