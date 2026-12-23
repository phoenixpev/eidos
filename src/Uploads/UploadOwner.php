<?php

declare(strict_types=1);

namespace Eidos\Forms\Uploads;

use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Support\TenantContext;
use SensitiveParameter;

final readonly class UploadOwner
{
    public ?string $tenantId;

    public string $formKey;

    public string $fieldPath;

    public string $ownerKeyHash;

    public function __construct(
        string $formKey,
        string $fieldPath,
        #[SensitiveParameter]
        string $ownerKey,
        int|string|null $tenantId = null,
    ) {
        $this->tenantId = TenantContext::normalize($tenantId);
        $this->formKey = $formKey;
        $this->fieldPath = $fieldPath;
        $this->ownerKeyHash = hash('sha256', $ownerKey);
    }

    public static function make(
        string $formKey,
        string $fieldPath,
        #[SensitiveParameter]
        string $ownerKey,
        int|string|null $tenantId = null,
    ): self {
        return new self(
            formKey: $formKey,
            fieldPath: $fieldPath,
            ownerKey: $ownerKey,
            tenantId: $tenantId,
        );
    }

    public function matches(TempUpload $upload): bool
    {
        $tenantMatches = $this->tenantId === null
            ? $upload->tenant_id === null
            : ($upload->tenant_id !== null && hash_equals($this->tenantId, $upload->tenant_id));

        return $tenantMatches
            && hash_equals($this->formKey, $upload->form_key)
            && hash_equals($this->fieldPath, $upload->field_path)
            && hash_equals($this->ownerKeyHash, $upload->owner_key_hash);
    }
}
