<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\DevTools;

final readonly class AiExtractionCompleted
{
    /**
     * @param  list<string>  $proposedPaths
     * @param  list<string>  $droppedPaths
     */
    public function __construct(
        public string $runId,
        public string $formKey,
        public string $fieldPath,
        public array $proposedPaths,
        public array $droppedPaths,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, list<string>|string|null>
     */
    public function toArray(): array
    {
        return [
            'run_id' => $this->runId,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'proposed_paths' => $this->proposedPaths,
            'dropped_paths' => $this->droppedPaths,
            'tenant_id' => $this->tenantId,
        ];
    }
}
