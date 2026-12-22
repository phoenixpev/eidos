<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class QuizAttemptGraded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $attemptId,
        public string $formKey,
        public float $scoreRaw,
        public float $scoreMax,
        public float $scorePercent,
        public ?bool $passed = null,
        public ?string $tenantId = null,
    ) {}

    /**
     * @return array<string, float|bool|string|null>
     */
    public function toArray(): array
    {
        return [
            'attempt_id' => $this->attemptId,
            'form_key' => $this->formKey,
            'score_raw' => $this->scoreRaw,
            'score_max' => $this->scoreMax,
            'score_percent' => $this->scorePercent,
            'passed' => $this->passed,
            'tenant_id' => $this->tenantId,
        ];
    }
}
