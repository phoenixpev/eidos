<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\UploadSessionStatus;

final readonly class UploadProgress
{
    /** @var list<array{partNumber: int, size: int, etag: string}> */
    public array $uploadedParts;

    /**
     * @param  list<array{partNumber: int, size: int, etag: string}>  $uploadedParts
     */
    public function __construct(
        public string $sessionId,
        public string $protocol,
        public UploadSessionStatus $status,
        public int $uploadLength,
        public int $uploadOffset,
        public ?int $partSize = null,
        public ?int $partCount = null,
        array $uploadedParts = [],
        public ?CarbonImmutable $expiresAt = null,
    ) {
        $this->uploadedParts = array_values($uploadedParts);
    }

    /**
     * @return array{
     *     status: string,
     *     uploadLength: int,
     *     offset: int,
     *     partSize: ?int,
     *     partCount: ?int,
     *     uploaded: list<array{partNumber: int, size: int, etag: string}>,
     *     expiresAt: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'uploadLength' => $this->uploadLength,
            'offset' => $this->uploadOffset,
            'partSize' => $this->partSize,
            'partCount' => $this->partCount,
            'uploaded' => $this->uploadedParts,
            'expiresAt' => $this->expiresAt?->toIso8601String(),
        ];
    }
}
