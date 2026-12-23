<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class RecordsPurged implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $recordIds
     */
    public function __construct(
        public string $resource,
        public ?string $formKey,
        public string $action,
        public int $count,
        public array $recordIds,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'resource' => $this->resource,
            'form_key' => $this->formKey,
            'action' => $this->action,
            'count' => $this->count,
            'record_ids' => $this->recordIds,
            'tenant_id' => $this->tenantId,
        ];
    }
}
