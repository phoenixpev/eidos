<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Moderation;

use Eidos\Forms\Contracts\ModeratorContract;
use Eidos\Forms\Moderation\ModerationCategory;
use Eidos\Forms\Moderation\ModerationFlag;
use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationResult;

final class FakeModerator implements ModeratorContract
{
    /** @var array<string, list<ModerationFlag>> */
    private array $flagsByField = [];

    /** @var list<ModerationFlag> */
    private array $globalFlags = [];

    /** @var array<string, string> */
    private array $failuresByField = [];

    /** @var list<ModerationInput> */
    private array $recordedInputs = [];

    public function __construct(
        private readonly bool $remote = false,
    ) {}

    public function name(): string
    {
        return 'fake';
    }

    public function isRemote(): bool
    {
        return $this->remote;
    }

    public function moderate(ModerationInput $input): ModerationResult
    {
        $this->recordedInputs[] = $input;

        if (isset($this->failuresByField[$input->fieldPath])) {
            return ModerationResult::failed($this->failuresByField[$input->fieldPath]);
        }

        if (isset($this->failuresByField['*'])) {
            return ModerationResult::failed($this->failuresByField['*']);
        }

        $flags = [
            ...($this->flagsByField[$input->fieldPath] ?? []),
            ...$this->globalFlags,
        ];

        return new ModerationResult(flags: $flags);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $spans
     */
    public function flag(
        string $fieldPath,
        ModerationCategory|string $category,
        float $score = 0.95,
        ?string $label = null,
        array $spans = [],
    ): self {
        $resolvedCategory = $category instanceof ModerationCategory
            ? $category
            : ModerationCategory::from($category);

        $this->flagsByField[$fieldPath][] = new ModerationFlag(
            category: $resolvedCategory,
            score: max(0.0, min(1.0, $score)),
            moderator: $this->name(),
            label: $label,
            spans: $spans,
        );

        return $this;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $spans
     */
    public function flagAll(
        ModerationCategory|string $category,
        float $score = 0.95,
        ?string $label = null,
        array $spans = [],
    ): self {
        $resolvedCategory = $category instanceof ModerationCategory
            ? $category
            : ModerationCategory::from($category);

        $this->globalFlags[] = new ModerationFlag(
            category: $resolvedCategory,
            score: max(0.0, min(1.0, $score)),
            moderator: $this->name(),
            label: $label,
            spans: $spans,
        );

        return $this;
    }

    public function fail(string $fieldPath = '*', string $reason = 'simulated_failure'): self
    {
        $this->failuresByField[$fieldPath] = $reason;

        return $this;
    }

    public function wasModerated(string $fieldPath): bool
    {
        foreach ($this->recordedInputs as $input) {
            if ($input->fieldPath === $fieldPath) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ModerationInput>
     */
    public function recordedInputs(): array
    {
        return $this->recordedInputs;
    }

    public function reset(): self
    {
        $this->flagsByField = [];
        $this->globalFlags = [];
        $this->failuresByField = [];
        $this->recordedInputs = [];

        return $this;
    }
}
