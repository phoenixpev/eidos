<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Enums\ScanStatus;

final readonly class UploadQuarantined
{
    /**
     * @param  list<string>  $signatures
     */
    public function __construct(
        public string $uploadId,
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId,
        public string $driver,
        public ScanStatus $status = ScanStatus::Infected,
        public array $signatures = [],
        public ?string $sha256 = null,
        public ?string $engineVersion = null,
        public ?string $reason = null,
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
     *     sha256: ?string,
     *     engine_version: ?string,
     *     reason: ?string,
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
            'signatures' => $this->signatures,
            'sha256' => $this->sha256,
            'engine_version' => $this->engineVersion,
            'reason' => $this->reason,
        ];
    }
}
