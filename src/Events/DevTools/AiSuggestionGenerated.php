<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\DevTools;

final readonly class AiSuggestionGenerated
{
    public function __construct(
        public string $runId,
        public string $formKey,
        public string $fieldPath,
        public int $suggestionCount,
        public int $latencyMs,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'run_id' => $this->runId,
            'form_key' => $this->formKey,
            'field_path' => $this->fieldPath,
            'suggestion_count' => $this->suggestionCount,
            'latency_ms' => $this->latencyMs,
            'tenant_id' => $this->tenantId,
        ];
    }
}
