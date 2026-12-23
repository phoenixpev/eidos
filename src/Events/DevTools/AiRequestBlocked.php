<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\DevTools;

final readonly class AiRequestBlocked
{
    public function __construct(
        public string $formKey,
        public ?string $fieldPath,
        public string $reasonCode,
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
            'tenant_id' => $this->tenantId,
        ];
    }
}
