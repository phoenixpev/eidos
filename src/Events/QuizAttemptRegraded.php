<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class QuizAttemptRegraded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $attemptId,
        public string $formKey,
        public ?float $oldScorePercent,
        public float $newScorePercent,
        public ?bool $oldPassed = null,
        public ?bool $newPassed = null,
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
            'old_score_percent' => $this->oldScorePercent,
            'new_score_percent' => $this->newScorePercent,
            'old_passed' => $this->oldPassed,
            'new_passed' => $this->newPassed,
            'tenant_id' => $this->tenantId,
        ];
    }
}
