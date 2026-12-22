<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

final readonly class QuestionContext
{
    /**
     * @param  array<string, mixed>  $state
     */
    public function __construct(
        public string $questionPath,
        public string $formKey,
        public ?string $attemptId,
        public array $state = [],
        public ?QuestionKey $key = null,
        public ?string $tenantId = null,
    ) {}
}
