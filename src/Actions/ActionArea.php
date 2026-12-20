<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;

final class ActionArea
{
    protected ActionPosition $position = ActionPosition::Footer;

    protected ActionAlign $align = ActionAlign::End;

    /** @var list<AbstractAction> */
    protected array $actions = [];

    private function __construct() {}

    public static function make(): self
    {
        return new self();
    }

    public static function default(): self
    {
        return self::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([SubmitAction::make()]);
    }

    public function position(ActionPosition $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function align(ActionAlign $align): static
    {
        $this->align = $align;

        return $this;
    }

    /**
     * @param list<AbstractAction> $actions
     */
    public function actions(array $actions): static
    {
        $this->actions = array_values($actions);

        return $this;
    }

    public function getPosition(): ActionPosition
    {
        return $this->position;
    }

    public function getAlign(): ActionAlign
    {
        return $this->align;
    }

    /**
     * @return list<AbstractAction>
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    /**
     * @param array<string, mixed> $context
     * @return array{
     *     position: string,
     *     align: string,
     *     items: list<array<string, mixed>>,
     * }
     */
    public function toArray(array $context = []): array
    {
        $items = [];
        foreach ($this->actions as $action) {
            if (! $action->canBeSeen($context)) {
                continue;
            }

            $items[] = $action->toArray($context);
        }

        return [
            'position' => $this->position->value,
            'align' => $this->align->value,
            'items' => $items,
        ];
    }
}
