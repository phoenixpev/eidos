<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Enums\ScanStatus;

final readonly class UploadScanFailed
{
    public function __construct(
        public string $uploadId,
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId,
        public string $driver,
        public ScanStatus $status = ScanStatus::Error,
        public ?string $reason = null,
        public int $attempts = 0,
        public ?string $sha256 = null,
    ) {}

    /**
     * Return a redacted event payload with zero filenames, file bytes, raw tokens, or paths.
     *
     * @return array{
     *     upload_id: string,
     *     form_key: string,
     *     field_path: string,
     *     tenant_id: int|string|null,
     *     driver: string,
     *     status: string,
     *     signatures: list<string>,
     *     reason: ?string,
     *     attempts: int,
     *     sha256: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'upload_id' => $this->uploadId,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'tenant_id' => $this->tenantId,
            'driver' => $this->driver,
            'status' => $this->status->value,
            'signatures' => [],
            'reason' => $this->reason,
            'attempts' => $this->attempts,
            'sha256' => $this->sha256,
        ];
    }
}
