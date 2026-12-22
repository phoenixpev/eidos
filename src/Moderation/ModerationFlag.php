<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

final readonly class ModerationFlag
{
    /**
     * @param  list<array{0: int, 1: int}>  $spans  [start, length] offsets in the original text (UTF-8 code points).
     */
    public function __construct(
        public ModerationCategory $category,
        public float $score,
        public string $moderator,
        public ?string $label = null,
        public array $spans = [],
    ) {}

    /**
     * Return a redacted summary containing zero raw text, labels, or spans.
     *
     * @return array{field: string, category: string, score: float, moderator: string}
     */
    public function toSummaryArray(string $fieldPath): array
    {
        return [
            'field' => $fieldPath,
            'category' => $this->category->value,
            'score' => $this->score,
            'moderator' => $this->moderator,
        ];
    }
}
