<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DataSubjectRequestVerified implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormDsrRequest $request,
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
            'verification_method' => $this->request->verification_method?->value,
            'verified_at' => $this->request->verified_at?->toIso8601String(),
        ];
    }
}
