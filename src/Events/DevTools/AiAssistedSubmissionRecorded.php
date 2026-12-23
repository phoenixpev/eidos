<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\DevTools;

final readonly class AiAssistedSubmissionRecorded
{
    /**
     * @param  list<string>  $runIds
     * @param  list<string>  $appliedPaths
     */
    public function __construct(
        public ?string $submissionId,
        public array $runIds,
        public array $appliedPaths,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, list<string>|string|null>
     */
    public function toArray(): array
    {
        return [
            'submission_id' => $this->submissionId,
            'run_ids' => $this->runIds,
            'applied_paths' => $this->appliedPaths,
            'tenant_id' => $this->tenantId,
        ];
    }
}
