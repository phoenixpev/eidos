<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Privacy\Models\FormLegalHold;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class LegalHoldReleased implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormLegalHold $hold,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->hold->id,
            'tenant_id' => $this->hold->tenant_id,
            'scope_type' => $this->hold->scope_type,
            'scope_ref' => $this->hold->scope_ref,
            'released_at' => $this->hold->released_at?->toIso8601String(),
        ];
    }
}
