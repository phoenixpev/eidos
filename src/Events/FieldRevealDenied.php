<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class FieldRevealDenied implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public string $fieldPath,
        public string $reasonCode,
        public ?string $viewerType = null,
        public ?string $viewerId = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'reason_code' => $this->reasonCode,
            'viewer_type' => $this->viewerType,
            'viewer_id' => $this->viewerId,
            'tenant_id' => $this->tenantId,
        ];
    }
}
