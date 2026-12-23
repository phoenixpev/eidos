<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Closure;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;

/**
 * Task-list section container (mirrors `Step` because `Step` is `final`).
 */
final class Task extends AbstractContainer
{
    protected bool $skippable = false;

    protected bool $optional = false;

    protected ?string $hint = null;

    /** @var array<string, int>|null */
    protected ?array $columns = null;

    protected int $gap = 4;

    /** @var list<string> */
    protected array $dependsOnTasks = [];

    protected Condition|Closure|bool|null $availableCondition = null;

    /** @var list<Step> */
    protected array $pages = [];

    private function __construct(string $name, ?string $label = null)
    {
        $this->name = $name;
        $this->label = $label;
    }

    public static function make(string $name, ?string $label = null): self
    {
        return new self($name, $label);
    }

    public function getComponent(): string
    {
        return 'task';
    }

    public function skippable(bool $skippable = true): static
    {
        $this->skippable = $skippable;

        return $this;
    }

    public function optional(bool $optional = true): static
    {
        $this->optional = $optional;

        return $this;
    }

    public function hint(?string $hint): static
    {
        $this->hint = $hint;

        return $this;
    }

    public function isSkippable(): bool
    {
        return $this->skippable;
    }

    public function isOptional(): bool
    {
        return $this->optional;
    }

    public function getHint(): ?string
    {
        return $this->hint;
    }

    /**
     * @param  int|array<string, int>|null  $columns
     */
    public function columns(int|array|null $columns): static
    {
        $this->columns = $this->normalizeResponsiveValue($columns, allowFull: false);

        return $this;
    }

    public function gap(int $gap): static
    {
        $this->gap = $gap;

        return $this;
    }

    /**
     * @param  list<string>  $tasks
     */
    public function dependsOnTasks(array $tasks): static
    {
        $normalized = [];
        foreach ($tasks as $task) {
            $trimmed = trim($task);
            if ($trimmed === '') {
                continue;
            }

            if ($trimmed === $this->name) {
                throw new InvalidSchemaDefinitionException("Task [{$this->name}] cannot depend on itself.");
            }

            if (! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->dependsOnTasks = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getDependsOnTasks(): array
    {
        return $this->dependsOnTasks;
    }

    /**
     * @param  Condition|Closure|array<string, mixed>|bool|null  $condition
     */
    public function availableWhen(Condition|Closure|array|bool|null $condition): static
    {
        $this->availableCondition = is_array($condition) ? Condition::fromArray($condition) : $condition;

        return $this;
    }

    public function getAvailableCondition(): Condition|Closure|bool|null
    {
        return $this->availableCondition;
    }

    /**
     * Turn this task into a linear sub-wizard of `Step` pages.
     *
     * @param  list<Step>  $steps
     */
    public function pages(array $steps): static
    {
        foreach ($steps as $step) {
            if (! $step instanceof Step) {
                throw new InvalidSchemaDefinitionException("Task [{$this->name}] pages must contain only Step instances.");
            }
        }

        $this->pages = array_values($steps);

        return $this;
    }

    /**
     * @return list<Step>
     */
    public function getPages(): array
    {
        return $this->pages;
    }

    /**
     * @return list<NodeContract>
     */
    public function getChildren(): array
    {
        return $this->pages !== [] ? $this->pages : $this->children;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function isAvailable(array $state, array $context = []): bool
    {
        if ($this->availableCondition === null || $this->availableCondition === true) {
            return true;
        }

        if ($this->availableCondition === false) {
            return false;
        }

        if ($this->availableCondition instanceof Closure) {
            return (bool) ($this->availableCondition)($state, $context);
        }

        $frames = $this->extractFrames($context);
        $rawVariables = $context[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] ?? null;
        /** @var array<string, mixed> $variables */
        $variables = is_array($rawVariables) ? $rawVariables : [];

        $evaluator = new ConditionEvaluator;
        if (EvaluationContext::hasEngineV2Context($context)) {
            $evalCtx = EvaluationContext::fromRuntimeContext(
                state: $state,
                context: $context,
                frames: $frames,
                variables: $variables,
            );

            return $evaluator->evaluateV2($this->availableCondition, $evalCtx);
        }

        return $evaluator->evaluate($this->availableCondition, $state, $frames, $variables);
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        $availability = null;
        if ($this->availableCondition instanceof Condition) {
            $availability = $this->availableCondition->toArray();
        } elseif ($this->availableCondition === false) {
            $availability = Condition::not(Condition::and())->toArray();
        }

        return [
            'skippable' => $this->skippable,
            'optional' => $this->optional,
            'hint' => $this->hint,
            'columns' => $this->columns,
            'gap' => $this->gap,
            'dependsOnTasks' => $this->dependsOnTasks,
            'availability' => $availability,
            'pages' => array_map(
                static fn (Step $step): string => $step->getName(),
                $this->pages,
            ),
        ];
    }
}
