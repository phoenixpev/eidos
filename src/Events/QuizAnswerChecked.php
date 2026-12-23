<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class QuizAnswerChecked implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $attemptId,
        public string $formKey,
        public string $questionPath,
        public string $outcome,
        public ?string $tenantId = null,
    ) {}

    /**
     * Redacted zero-answer payload safe for logs and telemetry.
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'attempt_id' => $this->attemptId,
            'form_key' => $this->formKey,
            'question_path' => $this->questionPath,
            'outcome' => $this->outcome,
            'tenant_id' => $this->tenantId,
        ];
    }
}
