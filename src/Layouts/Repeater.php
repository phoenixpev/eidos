<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Logic\ShrinkBehavior;
use InvalidArgumentException;

class Repeater extends AbstractContainer
{
    protected ?int $minItems = null;

    protected ?int $maxItems = null;

    protected bool $reorderable = false;

    protected bool $collapsible = false;

    protected bool $cloneable = false;

    protected ?string $itemLabel = null;

    protected ?string $emptyState = null;

    protected ?string $relationship = null;

    protected ?string $orderColumn = null;

    protected bool $csvImportable = false;

    protected ?int $csvMaxRows = null;

    /** @var list<NodeContract> */
    protected array $pivotSchema = [];

    protected ?string $countFromField = null;

    protected ShrinkBehavior $countFromShrink = ShrinkBehavior::ConfirmIfFilled;

    protected int $countFromDebounceMs = 600;

    final protected function __construct(string $name)
    {
        $this->name = $name;
    }

    public static function make(string $name): static
    {
        return new static($name);
    }

    public function getComponent(): string
    {
        return 'repeater';
    }

    public function minItems(?int $minItems): static
    {
        if ($minItems !== null && $minItems < 0) {
            throw new InvalidArgumentException('Repeater minItems must be greater than or equal to 0.');
        }

        $this->minItems = $minItems;

        return $this;
    }

    public function maxItems(?int $maxItems): static
    {
        if ($maxItems !== null && $maxItems < 0) {
            throw new InvalidArgumentException('Repeater maxItems must be greater than or equal to 0.');
        }

        $this->maxItems = $maxItems;

        return $this;
    }

    public function reorderable(bool $reorderable = true): static
    {
        $this->reorderable = $reorderable;

        return $this;
    }

    public function collapsible(bool $collapsible = true): static
    {
        $this->collapsible = $collapsible;

        return $this;
    }

    public function cloneable(bool $cloneable = true): static
    {
        $this->cloneable = $cloneable;

        return $this;
    }

    public function itemLabel(?string $itemLabel): static
    {
        $this->itemLabel = $itemLabel;

        return $this;
    }

    public function emptyState(?string $emptyState): static
    {
        $this->emptyState = $emptyState;

        return $this;
    }

    /**
     * Bind this repeater to an Eloquent relationship (`hasMany` / `morphMany` / `belongsToMany`).
     */
    public function relationship(?string $relationship): static
    {
        $this->relationship = $relationship !== '' ? $relationship : null;

        return $this;
    }

    public function orderColumn(?string $orderColumn): static
    {
        $this->orderColumn = $orderColumn !== '' ? $orderColumn : null;

        return $this;
    }

    public function csvImportable(bool $enabled = true, ?int $maxRows = null): static
    {
        if ($maxRows !== null && $maxRows < 1) {
            throw new InvalidArgumentException('Repeater csvMaxRows must be greater than or equal to 1.');
        }

        $this->csvImportable = $enabled;
        $this->csvMaxRows = $maxRows;

        return $this;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    public function pivotSchema(array $nodes): static
    {
        $this->pivotSchema = $nodes;

        return $this;
    }

    public function getMinItems(): ?int
    {
        return $this->minItems;
    }

    public function getMaxItems(): ?int
    {
        return $this->maxItems;
    }

    public function isReorderable(): bool
    {
        return $this->reorderable;
    }

    public function isCollapsible(): bool
    {
        return $this->collapsible;
    }

    public function isCloneable(): bool
    {
        return $this->cloneable;
    }

    public function getItemLabel(): ?string
    {
        return $this->itemLabel;
    }

    public function getEmptyState(): ?string
    {
        return $this->emptyState;
    }

    public function getRelationship(): ?string
    {
        return $this->relationship;
    }

    public function getOrderColumn(): ?string
    {
        return $this->orderColumn;
    }

    public function isCsvImportable(): bool
    {
        return $this->csvImportable;
    }

    public function getCsvMaxRows(): ?int
    {
        return $this->csvMaxRows;
    }

    public function countFrom(
        string $field,
        ShrinkBehavior|string $shrink = ShrinkBehavior::ConfirmIfFilled,
        int $debounceMs = 600,
    ): static {
        $trimmed = trim($field);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Repeater countFrom field path cannot be empty.');
        }

        $this->countFromField = $trimmed;
        $this->countFromShrink = $shrink instanceof ShrinkBehavior ? $shrink : ShrinkBehavior::from($shrink);
        $this->countFromDebounceMs = max(0, $debounceMs);

        return $this;
    }

    /**
     * @return array{field: string, shrink: 'confirm_if_filled'|'silent', debounceMs: int}|null
     */
    public function getCountFrom(): ?array
    {
        if ($this->countFromField === null) {
            return null;
        }

        /** @var 'confirm_if_filled'|'silent' $shrink */
        $shrink = $this->countFromShrink->value;

        return [
            'field' => $this->countFromField,
            'shrink' => $shrink,
            'debounceMs' => $this->countFromDebounceMs,
        ];
    }

    /**
     * @return list<NodeContract>
     */
    public function getPivotSchema(): array
    {
        return $this->pivotSchema;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);
        $auto = [];

        if ($this->minItems !== null || $this->maxItems !== null) {
            if (
                $this->minItems !== null
                && $this->minItems > 0
                && ! in_array('required', $rules, true)
                && ! in_array('nullable', $rules, true)
                && ! in_array('sometimes', $rules, true)
                && ! in_array('present', $rules, true)
            ) {
                $auto[] = 'required';
            }

            if (! in_array('array', $rules, true)) {
                $auto[] = 'array';
            }

            if ($this->minItems !== null && ! $this->hasStringRulePrefix($rules, 'min:')) {
                $auto[] = "min:{$this->minItems}";
            }

            if ($this->maxItems !== null && ! $this->hasStringRulePrefix($rules, 'max:')) {
                $auto[] = "max:{$this->maxItems}";
            }
        }

        return [...$auto, ...$rules];
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return [
            'minItems' => $this->minItems,
            'maxItems' => $this->maxItems,
            'reorderable' => $this->reorderable,
            'collapsible' => $this->collapsible,
            'cloneable' => $this->cloneable,
            'itemLabel' => $this->itemLabel,
            'emptyState' => $this->emptyState,
            'emptyMessage' => $this->emptyState,
            'orderColumn' => $this->orderColumn,
            'csvImportable' => $this->csvImportable,
            'csvMaxRows' => $this->csvMaxRows,
        ];
    }

    /**
     * @param  list<mixed>  $rules
     */
    private function hasStringRulePrefix(array $rules, string $prefix): bool
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && str_starts_with($rule, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
