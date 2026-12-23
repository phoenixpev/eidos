<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

final readonly class ClassificationRequest
{
    /**
     * @param  list<array{value: int|string, label: string, description?: string}>  $candidates
     */
    public function __construct(
        public string $text,
        public array $candidates,
        public int $maxSuggestions,
        public ?string $instructions,
        public string $locale,
        public int $timeoutSeconds,
    ) {}

    /**
     * @return array{
     *     text: string,
     *     candidates: list<array{value: int|string, label: string, description?: string}>,
     *     maxSuggestions: int,
     *     instructions: string|null,
     *     locale: string,
     *     timeoutSeconds: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'candidates' => $this->candidates,
            'maxSuggestions' => $this->maxSuggestions,
            'instructions' => $this->instructions,
            'locale' => $this->locale,
            'timeoutSeconds' => $this->timeoutSeconds,
        ];
    }
}
