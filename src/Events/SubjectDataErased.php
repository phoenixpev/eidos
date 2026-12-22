<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class SubjectDataErased implements ShouldDispatchAfterCommit
{
    /**
     * @param  array<string, array<string, int>>  $outcomes
     * @param  list<string>  $erasedSubmissionIds
     */
    public function __construct(
        public string $requestId,
        public array $outcomes,
        public array $erasedSubmissionIds,
        public int $withheldCount = 0,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'request_id' => $this->requestId,
            'outcomes' => $this->outcomes,
            'erased_submission_ids' => $this->erasedSubmissionIds,
            'withheld_count' => $this->withheldCount,
            'tenant_id' => $this->tenantId,
        ];
    }
}
