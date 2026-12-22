<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class QuizFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $attemptId,
        public string $formKey,
        public float $scorePercent,
        public ?float $passMark = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, float|string|null>
     */
    public function toArray(): array
    {
        return [
            'attempt_id' => $this->attemptId,
            'form_key' => $this->formKey,
            'score_percent' => $this->scorePercent,
            'pass_mark' => $this->passMark,
            'tenant_id' => $this->tenantId,
        ];
    }
}
