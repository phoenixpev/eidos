<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class AnnotationRenderFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $uploadId,
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId,
        public string $reason,
    ) {}

    /**
     * Return a redacted payload with zero filenames, paths, text annotation content, or raw bytes.
     *
     * @return array{
     *     upload_id: string,
     *     form_key: string,
     *     field_path: string,
     *     tenant_id: int|string|null,
     *     reason: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'upload_id' => $this->uploadId,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'tenant_id' => $this->tenantId,
            'reason' => $this->reason,
        ];
    }
}
