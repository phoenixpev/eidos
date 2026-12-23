<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

final readonly class ScaffoldRequest
{
    /**
     * @param  list<string>  $allowedComponents
     * @param  list<string>  $allowedRules
     */
    public function __construct(
        public string $prompt,
        public array $allowedComponents,
        public array $allowedRules,
        public int $timeoutSeconds,
    ) {}

    /**
     * @return array{
     *     prompt: string,
     *     allowedComponents: list<string>,
     *     allowedRules: list<string>,
     *     timeoutSeconds: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'prompt' => $this->prompt,
            'allowedComponents' => $this->allowedComponents,
            'allowedRules' => $this->allowedRules,
            'timeoutSeconds' => $this->timeoutSeconds,
        ];
    }
}
