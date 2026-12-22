<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class QuizAttemptStarted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $attemptId,
        public string $formKey,
        public int $attemptNumber,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'attempt_id' => $this->attemptId,
            'form_key' => $this->formKey,
            'attempt_number' => $this->attemptNumber,
            'tenant_id' => $this->tenantId,
        ];
    }
}
