<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class ResumableUploadCompleted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $sessionId,
        public string $protocol,
        public int $size,
        public string $formKey,
        public string $fieldPath,
        public int|string|null $tenantId,
        public ?string $tempUploadId = null,
    ) {}

    /**
     * Return a redacted payload with zero filenames, secrets, paths, or raw tokens.
     *
     * @return array{
     *     session_id: string,
     *     protocol: string,
     *     size: int,
     *     form_key: string,
     *     field_path: string,
     *     tenant_id: int|string|null,
     *     temp_upload_id: ?string,
     * }
     */
    public function toArray(): array
    {
        return [
            'session_id' => $this->sessionId,
            'protocol' => $this->protocol,
            'size' => $this->size,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'tenant_id' => $this->tenantId,
            'temp_upload_id' => $this->tempUploadId,
        ];
    }
}
