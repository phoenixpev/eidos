<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\Operator;

class RadioGroup extends AbstractOptionField
{
    /** @var list<string> */
    private const ALLOWED_LAYOUTS = ['list', 'vertical', 'horizontal', 'cards', 'scale'];

    protected int $columns = 1;

    protected string $direction = 'vertical';

    protected bool $card = false;

    protected ?string $layout = null;

    protected ?string $scaleStackOn = null;

    protected bool $showMidpointLabel = false;

    protected bool $colorize = false;

    protected ?Textarea $npsFollowUpField = null;

    public function getComponent(): string
    {
        return 'radio-group';
    }

    public function columns(int $columns): static
    {
        $this->columns = max(1, min(12, $columns));

        return $this;
    }

    public function direction(string $direction): static
    {
        if (! in_array($direction, ['vertical', 'horizontal'], true)) {
            throw new \InvalidArgumentException("Invalid direction [{$direction}]. Expected 'vertical' or 'horizontal'.");
        }

        $this->direction = $direction;

        return $this;
    }

    public function card(bool $card = true): static
    {
        $this->card = $card;
        if ($card) {
            $this->layout = 'cards';
        } elseif ($this->layout === 'cards') {
            $this->layout = null;
        }

        return $this;
    }

    public function layout(string $layout): static
    {
        if (! in_array($layout, self::ALLOWED_LAYOUTS, true)) {
            throw new \InvalidArgumentException("Invalid RadioGroup layout [{$layout}].");
        }

        $this->layout = $layout;
        if ($layout === 'cards') {
            $this->card = true;
        } elseif ($layout === 'scale') {
            $this->card = false;
        }

        return $this;
    }

    public function getLayout(): string
    {
        return $this->layout ?? ($this->card ? 'cards' : 'list');
    }

    public function scaleStackOn(?string $breakpoint): static
    {
        if ($breakpoint !== null && ! in_array($breakpoint, ['sm', 'md'], true)) {
            throw new \InvalidArgumentException("Invalid scaleStackOn breakpoint [{$breakpoint}]. Expected 'sm', 'md', or null.");
        }

        $this->scaleStackOn = $breakpoint;

        return $this;
    }

    public function getScaleStackOn(): ?string
    {
        return $this->scaleStackOn;
    }

    public function showMidpointLabel(bool $show = true): static
    {
        $this->showMidpointLabel = $show;

        return $this;
    }

    public function colorize(bool $colorize = true): static
    {
        $this->colorize = $colorize;

        return $this;
    }

    /**
     * Attach a conditional follow-up Textarea keyed on this NPS field using E10 `between` overrides.
     */
    public function npsFollowUp(?string $path = null): static
    {
        $followUpPath = $path !== null && trim($path) !== ''
            ? trim($path)
            : "{$this->getPath()}_reason";

        $sourcePath = $this->getPath();

        $this->npsFollowUpField = Textarea::make($followUpPath)
            ->path($followUpPath)
            ->label('Tell us more')
            ->visibleWhen(Condition::filled($sourcePath))
            ->overrideWhen(
                Condition::where($sourcePath, Operator::Between, [0, 6]),
                ['label' => 'What could we do better?'],
            )
            ->overrideWhen(
                Condition::where($sourcePath, Operator::Between, [7, 8]),
                ['label' => 'What would make it a 9 or 10?'],
            )
            ->overrideWhen(
                Condition::where($sourcePath, Operator::Between, [9, 10]),
                ['label' => 'What do you value most?'],
            );

        return $this;
    }

    public function getNpsFollowUpField(): ?Textarea
    {
        return $this->npsFollowUpField;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $props = [
            'columns' => $this->columns,
            'direction' => $this->direction,
            'orientation' => $this->direction,
            'card' => $this->card,
            'layout' => $this->layout ?? ($this->card ? 'cards' : 'list'),
        ];

        if ($this->layout === 'scale' || $this->scaleStackOn !== null) {
            $props['scaleStackOn'] = $this->scaleStackOn;
        }
        if ($this->showMidpointLabel) {
            $props['showMidpointLabel'] = true;
        }
        if ($this->colorize) {
            $props['colorize'] = true;
        }

        return $props;
    }
}
