<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Privacy\Models\FormRetentionRun;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class RetentionRunCompleted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormRetentionRun $run,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->run->id,
            'tenant_id' => $this->run->tenant_id,
            'dry_run' => $this->run->dry_run,
            'status' => $this->run->status,
            'triggered_by' => $this->run->triggered_by,
            'started_at' => $this->run->started_at->toIso8601String(),
            'finished_at' => $this->run->finished_at?->toIso8601String(),
            'totals' => $this->run->totals,
        ];
    }
}
