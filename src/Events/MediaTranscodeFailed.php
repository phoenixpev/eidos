<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class MediaTranscodeFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $sourceUploadId,
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId,
        public string $targetMime,
        public string $reason,
    ) {}

    /**
     * Return a redacted payload with zero filenames, paths, bytes, or command output.
     *
     * @return array{
     *     source_upload_id: string,
     *     form_key: string,
     *     field_path: string,
     *     tenant_id: int|string|null,
     *     target_mime: string,
     *     reason: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'source_upload_id' => $this->sourceUploadId,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'tenant_id' => $this->tenantId,
            'target_mime' => $this->targetMime,
            'reason' => $this->reason,
        ];
    }
}
