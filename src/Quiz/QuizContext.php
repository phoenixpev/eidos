<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

final readonly class QuizContext
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public string $formKey,
        public ?string $attemptId = null,
        public ?string $respondentKey = null,
        public int $attemptNumber = 1,
        public ?string $tenantId = null,
        public array $context = [],
    ) {}
}
