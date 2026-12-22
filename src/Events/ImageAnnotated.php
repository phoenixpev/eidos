<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class ImageAnnotated implements ShouldDispatchAfterCommit
{
    /**
     * @param  array<string, int>  $shapeCounts
     */
    public function __construct(
        public string $uploadId,
        public string $derivedUploadId,
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId,
        public array $shapeCounts,
        public bool $redacted,
    ) {}

    /**
     * Return a redacted payload with zero filenames, text annotation content, or raw layer JSON.
     *
     * @return array{
     *     upload_id: string,
     *     derived_upload_id: string,
     *     form_key: string,
     *     field_path: string,
     *     tenant_id: int|string|null,
     *     shape_counts: array<string, int>,
     *     redacted: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'upload_id' => $this->uploadId,
            'derived_upload_id' => $this->derivedUploadId,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'tenant_id' => $this->tenantId,
            'shape_counts' => $this->shapeCounts,
            'redacted' => $this->redacted,
        ];
    }
}
