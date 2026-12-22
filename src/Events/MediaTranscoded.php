<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class MediaTranscoded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $sourceUploadId,
        public string $derivedUploadId,
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId,
        public string $variant,
        public string $targetMime,
        public int $size,
    ) {}

    /**
     * Return a redacted payload with zero filenames, paths, bytes, or command arguments.
     *
     * @return array{
     *     source_upload_id: string,
     *     derived_upload_id: string,
     *     form_key: string,
     *     field_path: string,
     *     tenant_id: int|string|null,
     *     variant: string,
     *     target_mime: string,
     *     size: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'source_upload_id' => $this->sourceUploadId,
            'derived_upload_id' => $this->derivedUploadId,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'tenant_id' => $this->tenantId,
            'variant' => $this->variant,
            'target_mime' => $this->targetMime,
            'size' => $this->size,
        ];
    }
}
