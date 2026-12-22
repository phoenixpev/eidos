<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

final readonly class ModerationOutcome
{
    /**
     * @param  list<ModerationFlag>  $flags
     * @param  array<string, ModerationAction>  $actions  Resolved action keyed by ModerationCategory value.
     * @param  list<array{moderator: string, reason: string}>  $errorModerators
     */
    public function __construct(
        public array $flags,
        public array $actions,
        public ?ModerationAction $strongestAction = null,
        public bool $hasErrors = false,
        public array $errorModerators = [],
    ) {}

    public static function clean(): self
    {
        return new self(flags: [], actions: []);
    }

    public function hasFlags(): bool
    {
        return $this->flags !== [];
    }

    public function shouldBlock(): bool
    {
        return $this->strongestAction === ModerationAction::Block;
    }

    public function shouldRedact(): bool
    {
        return $this->hasAction(ModerationAction::Redact);
    }

    public function shouldFlag(): bool
    {
        return $this->hasAction(ModerationAction::Flag);
    }

    public function shouldWarn(): bool
    {
        return $this->hasAction(ModerationAction::Warn);
    }

    public function hasAction(ModerationAction $action): bool
    {
        foreach ($this->actions as $resolved) {
            if ($resolved === $action) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ModerationFlag>
     */
    public function flagsForAction(ModerationAction $action): array
    {
        $matched = [];
        foreach ($this->flags as $flag) {
            $resolved = $this->actions[$flag->category->value] ?? null;
            if ($resolved === $action) {
                $matched[] = $flag;
            }
        }

        return $matched;
    }

    /**
     * Return merged, non-overlapping [start, length] UTF-8 code point spans for all redact-action flags.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function redactSpans(): array
    {
        $raw = [];
        foreach ($this->flagsForAction(ModerationAction::Redact) as $flag) {
            foreach ($flag->spans as $span) {
                if ($span[0] >= 0 && $span[1] > 0) {
                    $raw[] = $span;
                }
            }
        }

        return self::mergeSpans($raw);
    }

    /**
     * Return redacted summary entries for form_submissions.meta.moderation.flags.
     *
     * @return list<array{field: string, category: string, score: float, moderator: string}>
     */
    public function toMetaFlags(string $fieldPath): array
    {
        $entries = [];
        foreach ($this->flags as $flag) {
            $entries[] = $flag->toSummaryArray($fieldPath);
        }

        return $entries;
    }

    /**
     * Sort and merge overlapping or adjacent [start, length] spans.
     *
     * @param  list<array{0: int, 1: int}>  $spans
     * @return list<array{0: int, 1: int}>
     */
    public static function mergeSpans(array $spans): array
    {
        if ($spans === []) {
            return [];
        }

        $normalized = [];
        foreach ($spans as $span) {
            $start = $span[0];
            $length = $span[1];
            if ($start < 0 || $length <= 0) {
                continue;
            }

            $normalized[] = [$start, $start + $length];
        }

        if ($normalized === []) {
            return [];
        }

        usort(
            $normalized,
            static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1],
        );

        $merged = [];
        $currentStart = $normalized[0][0];
        $currentEnd = $normalized[0][1];

        $count = count($normalized);
        for ($i = 1; $i < $count; $i++) {
            $nextStart = $normalized[$i][0];
            $nextEnd = $normalized[$i][1];

            if ($nextStart <= $currentEnd) {
                if ($nextEnd > $currentEnd) {
                    $currentEnd = $nextEnd;
                }

                continue;
            }

            $merged[] = [$currentStart, $currentEnd - $currentStart];
            $currentStart = $nextStart;
            $currentEnd = $nextEnd;
        }

        $merged[] = [$currentStart, $currentEnd - $currentStart];

        return $merged;
    }
}
