<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Models\TempUpload;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class TempUploadPromoted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $uploadId,
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId,
        public int $size,
        public ?string $detectedMime,
        public TempUploadStatus $status = TempUploadStatus::Promoted,
    ) {}

    public static function fromUpload(TempUpload $upload): self
    {
        return new self(
            uploadId: $upload->id,
            formKey: $upload->form_key,
            fieldPath: $upload->field_path,
            tenantId: $upload->tenant_id,
            size: $upload->size,
            detectedMime: $upload->detected_mime,
            status: TempUploadStatus::Promoted,
        );
    }

    /**
     * @return array{
     *     upload_id: string,
     *     form_key: string,
     *     field_path: string,
     *     tenant_id: string|null,
     *     size: int,
     *     detected_mime: string|null,
     *     status: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'upload_id' => $this->uploadId,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'tenant_id' => is_int($this->tenantId) ? (string) $this->tenantId : $this->tenantId,
            'size' => $this->size,
            'detected_mime' => $this->detectedMime,
            'status' => $this->status->value,
        ];
    }
}
