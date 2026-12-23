<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SensitiveDataExported implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $fieldPaths
     */
    public function __construct(
        public string $formKey,
        public array $fieldPaths,
        public int $recordCount,
        public string $action,
        public ?string $viewerType = null,
        public ?string $viewerId = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'form_key' => $this->formKey,
            'field_paths' => $this->fieldPaths,
            'record_count' => $this->recordCount,
            'action' => $this->action,
            'viewer_type' => $this->viewerType,
            'viewer_id' => $this->viewerId,
            'tenant_id' => $this->tenantId,
        ];
    }
}
