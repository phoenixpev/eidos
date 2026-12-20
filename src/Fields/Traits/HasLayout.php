<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Eidos\Forms\Enums\LabelPosition;

trait HasLayout
{
    /** @var array<string, int>|null */
    protected ?array $columnSpan = null;

    /** @var array<string, int>|null */
    protected ?array $columnStart = null;

    protected ?LabelPosition $labelPosition = null;

    /**
     * @param  int|array<string, int>  $span
     */
    public function columnSpan(int|array $span): static
    {
        $this->columnSpan = $this->normalizeResponsiveSpan($span);

        return $this;
    }

    public function columnSpanFull(): static
    {
        $this->columnSpan = ['default' => 12];

        return $this;
    }

    /**
     * @return array<string, int>|null
     */
    public function getColumnSpan(): ?array
    {
        return $this->columnSpan;
    }

    /**
     * @param  int|array<string, int>  $start
     */
    public function columnStart(int|array $start): static
    {
        $this->columnStart = $this->normalizeResponsiveSpan($start);

        return $this;
    }

    /**
     * @return array<string, int>|null
     */
    public function getColumnStart(): ?array
    {
        return $this->columnStart;
    }

    public function labelPosition(LabelPosition|string|null $position): static
    {
        $this->labelPosition = is_string($position)
            ? LabelPosition::from($position)
            : $position;

        return $this;
    }

    public function getLabelPosition(): ?LabelPosition
    {
        return $this->labelPosition;
    }

    /**
     * @param  int|array<string, int>  $value
     * @return array<string, int>
     */
    private function normalizeResponsiveSpan(int|array $value): array
    {
        if (is_int($value)) {
            return ['default' => max(1, min(12, $value))];
        }

        $allowed = ['default', 'sm', 'md', 'lg', 'xl'];
        $normalized = [];

        foreach ($value as $breakpoint => $cols) {
            if (! in_array($breakpoint, $allowed, true)) {
                throw new \InvalidArgumentException("Unsupported responsive breakpoint [{$breakpoint}].");
            }

            $normalized[$breakpoint] = max(1, min(12, $cols));
        }

        return $normalized;
    }
}
