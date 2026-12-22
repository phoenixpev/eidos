<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DataSubjectRequestPlanned implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormDsrRequest $request,
        public string $planHash,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->request->id,
            'tenant_id' => $this->request->tenant_id,
            'type' => $this->request->type->value,
            'status' => $this->request->status->value,
            'plan_hash' => $this->planHash,
            'dry_run_at' => $this->request->dry_run_at?->toIso8601String(),
        ];
    }
}
