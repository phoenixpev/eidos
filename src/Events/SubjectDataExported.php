<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubjectDataExported implements ShouldDispatchAfterCommit
{
    /**
     * @param  array<string, int>  $resourceCounts
     */
    public function __construct(
        public string $requestId,
        public array $resourceCounts,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'request_id' => $this->requestId,
            'resource_counts' => $this->resourceCounts,
            'tenant_id' => $this->tenantId,
        ];
    }
}
