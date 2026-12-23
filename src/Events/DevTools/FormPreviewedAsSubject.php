<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\DevTools;

final readonly class FormPreviewedAsSubject
{
    public function __construct(
        public string $formKey,
        public ?string $viewerType,
        public int|string|null $viewerId,
        public ?string $subjectType,
        public int|string|null $subjectId,
        public ?string $persona,
        public ?string $tenantId,
        public string $at,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'viewer_type' => $this->viewerType,
            'viewer_id' => $this->viewerId,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'persona' => $this->persona,
            'tenant_id' => $this->tenantId,
            'at' => $this->at,
        ];
    }
}
