<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Closure;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\ServerConditionContract;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Logic\ServerConditionDefinition;
use Eidos\Forms\Logic\ServerConditionPending;
use stdClass;

trait HasConditions
{
    protected Condition|Closure|bool|null $visibleCondition = null;

    protected Condition|Closure|bool|null $hiddenCondition = null;

    protected Condition|Closure|bool|null $disabledCondition = null;

    protected Condition|Closure|bool|null $readonlyCondition = null;

    protected Condition|Closure|bool|null $requiredCondition = null;

    protected ?Condition $fetchCondition = null;

    /** @var array<string, ServerConditionDefinition> */
    protected array $serverConditions = [];

    /** @var list<array{when: Condition, attributes: array<string, mixed>}> */
    protected array $overrides = [];

    protected ?ClearWhenHidden $clearWhenHidden = null;

    /**
     * @param  Condition|array<string, mixed>|Closure|bool  $condition
     */
    public function visibleWhen(Condition|array|Closure|bool $condition): static
    {
        $this->visibleCondition = is_array($condition)
            ? Condition::fromArray($condition)
            : $condition;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|Closure|bool  $condition
     */
    public function hiddenWhen(Condition|array|Closure|bool $condition): static
    {
        $this->hiddenCondition = is_array($condition)
            ? Condition::fromArray($condition)
            : $condition;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|Closure|bool  $condition
     */
    public function disabledWhen(Condition|array|Closure|bool $condition): static
    {
        $this->disabledCondition = is_array($condition)
            ? Condition::fromArray($condition)
            : $condition;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|Closure|bool  $condition
     */
    public function readonlyWhen(Condition|array|Closure|bool $condition): static
    {
        $this->readonlyCondition = is_array($condition)
            ? Condition::fromArray($condition)
            : $condition;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|Closure|bool  $condition
     */
    public function requiredWhen(Condition|array|Closure|bool $condition): static
    {
        $this->requiredCondition = is_array($condition)
            ? Condition::fromArray($condition)
            : $condition;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|null  $condition
     */
    public function fetchWhen(Condition|array|null $condition): static
    {
        $this->fetchCondition = is_array($condition)
            ? Condition::fromArray($condition)
            : $condition;

        return $this;
    }

    /**
     * @param  Closure|class-string<ServerConditionContract>|ServerConditionContract  $handler
     * @param  list<string>  $dependsOn
     */
    public function visibleWhenServer(
        string $key,
        Closure|string|ServerConditionContract $handler,
        array $dependsOn = [],
        int $debounceMs = 300,
        ServerConditionPending|string $pending = ServerConditionPending::KeepLast,
        ?int $cacheFor = null,
        ?string $scope = null,
    ): static {
        $resolvedPending = $pending instanceof ServerConditionPending
            ? $pending
            : ServerConditionPending::from($pending);
        $targetPath = $this->getPath();

        $this->serverConditions[$key] = new ServerConditionDefinition(
            key: $key,
            handler: $handler,
            dependsOn: $dependsOn,
            debounceMs: max(0, $debounceMs),
            pending: $resolvedPending,
            cacheFor: $cacheFor,
            scope: $scope,
            targetPath: $targetPath !== '' ? $targetPath : null,
        );

        $serverCond = Condition::server($key);
        $this->visibleCondition = $this->visibleCondition instanceof Condition
            ? Condition::and($this->visibleCondition, $serverCond)
            : $serverCond;

        return $this;
    }

    /**
     * @param  Closure|class-string<ServerConditionContract>|ServerConditionContract  $handler
     * @param  list<string>  $dependsOn
     */
    public function requiredWhenServer(
        string $key,
        Closure|string|ServerConditionContract $handler,
        array $dependsOn = [],
        int $debounceMs = 300,
        ServerConditionPending|string $pending = ServerConditionPending::KeepLast,
        ?int $cacheFor = null,
        ?string $scope = null,
    ): static {
        $resolvedPending = $pending instanceof ServerConditionPending
            ? $pending
            : ServerConditionPending::from($pending);
        $targetPath = $this->getPath();

        $this->serverConditions[$key] = new ServerConditionDefinition(
            key: $key,
            handler: $handler,
            dependsOn: $dependsOn,
            debounceMs: max(0, $debounceMs),
            pending: $resolvedPending,
            cacheFor: $cacheFor,
            scope: $scope,
            targetPath: $targetPath !== '' ? $targetPath : null,
        );

        $serverCond = Condition::server($key);
        $this->requiredCondition = $this->requiredCondition instanceof Condition
            ? Condition::and($this->requiredCondition, $serverCond)
            : $serverCond;

        return $this;
    }

    /**
     * @return list<ServerConditionDefinition>
     */
    public function getServerConditions(): array
    {
        return array_values($this->serverConditions);
    }

    public function getVisibleCondition(): Condition|Closure|bool|null
    {
        return $this->visibleCondition;
    }

    public function getHiddenCondition(): Condition|Closure|bool|null
    {
        return $this->hiddenCondition;
    }

    public function getRequiredCondition(): Condition|Closure|bool|null
    {
        return $this->requiredCondition;
    }

    /**
     * @param  Condition|array<string, mixed>  $when
     * @param  array<string, mixed>  $attributes
     */
    public function overrideWhen(Condition|array $when, array $attributes): static
    {
        $this->overrides[] = [
            'when' => is_array($when) ? Condition::fromArray($when) : $when,
            'attributes' => $attributes,
        ];

        return $this;
    }

    public function clearWhenHidden(ClearWhenHidden|string $policy): static
    {
        $this->clearWhenHidden = is_string($policy)
            ? ClearWhenHidden::from($policy)
            : $policy;

        return $this;
    }

    public function getClearWhenHidden(): ClearWhenHidden
    {
        return $this->clearWhenHidden ?? ClearWhenHidden::OnSubmit;
    }

    protected function getClearWhenHiddenOrNull(): ?ClearWhenHidden
    {
        return $this->clearWhenHidden;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     */
    protected function evaluateVisibility(array $state, array $context = [], array $variables = []): bool
    {
        if (! $this->evaluateConditionNode($this->visibleCondition, $state, $context, true, $variables)) {
            return false;
        }

        if ($this->hiddenCondition !== null && $this->evaluateConditionNode($this->hiddenCondition, $state, $context, false, $variables)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     */
    protected function evaluateRequiredCondition(array $state, array $context = [], array $variables = []): bool
    {
        return $this->evaluateConditionNode($this->requiredCondition, $state, $context, false, $variables);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     */
    protected function evaluateDisabledCondition(array $state, array $context = [], array $variables = []): bool
    {
        return $this->evaluateConditionNode($this->disabledCondition, $state, $context, false, $variables);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     */
    protected function evaluateReadonlyCondition(array $state, array $context = [], array $variables = []): bool
    {
        return $this->evaluateConditionNode($this->readonlyCondition, $state, $context, false, $variables);
    }

    /**
     * @return array{
     *     visible: array<string, mixed>|null,
     *     disabled: array<string, mixed>|null,
     *     readonly: array<string, mixed>|null,
     *     required: array<string, mixed>|null,
     *     fetch: array<string, mixed>|null,
     * }
     */
    protected function serializeConditions(): array
    {
        return [
            'visible' => $this->serializeVisibleCondition(),
            'disabled' => $this->disabledCondition instanceof Condition ? $this->disabledCondition->toArray() : null,
            'readonly' => $this->readonlyCondition instanceof Condition ? $this->readonlyCondition->toArray() : null,
            'required' => $this->requiredCondition instanceof Condition ? $this->requiredCondition->toArray() : null,
            'fetch' => $this->fetchCondition?->toArray(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function serializeVisibleCondition(): ?array
    {
        $visible = $this->visibleCondition instanceof Condition ? $this->visibleCondition : null;
        $hidden = $this->hiddenCondition instanceof Condition ? Condition::not($this->hiddenCondition) : null;

        if ($visible !== null && $hidden !== null) {
            return Condition::and($visible, $hidden)->toArray();
        }

        if ($visible !== null) {
            return $visible->toArray();
        }

        if ($hidden !== null) {
            return $hidden->toArray();
        }

        return null;
    }

    /**
     * @return list<array{when: array<string, mixed>, attributes: array<string, mixed>|stdClass}>
     */
    protected function serializeOverrides(): array
    {
        return array_map(
            function (array $entry): array {
                $attributes = $entry['attributes'];
                if (isset($attributes['options']) && is_array($attributes['options'])) {
                    $attributes['options'] = array_map(
                        static fn (mixed $item): mixed => $item instanceof OptionItem ? $item->toArray() : $item,
                        array_values($attributes['options']),
                    );
                }

                return [
                    'when' => $entry['when']->toArray(),
                    'attributes' => $attributes === [] ? new stdClass : $attributes,
                ];
            },
            $this->overrides,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     */
    private function evaluateConditionNode(
        Condition|Closure|bool|null $condition,
        array $state,
        array $context,
        bool $default,
        array $variables = [],
    ): bool {
        if ($condition === null) {
            return $default;
        }

        if (is_bool($condition)) {
            return $condition;
        }

        if ($condition instanceof Closure) {
            return (bool) $condition($state, $context);
        }

        /** @var list<array<string, mixed>> $frames */
        $frames = [];
        $rawFrames = $context[HiddenStateCleaner::CONTEXT_FRAMES_KEY] ?? null;
        if (is_array($rawFrames)) {
            foreach ($rawFrames as $frame) {
                if (is_array($frame)) {
                    /** @var array<string, mixed> $frame */
                    $frames[] = $frame;
                }
            }
        }

        if ($variables === []) {
            $rawVariables = $context[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] ?? null;
            if (is_array($rawVariables)) {
                /** @var array<string, mixed> $rawVariables */
                $variables = $rawVariables;
            }
        }

        $evaluator = new ConditionEvaluator;
        if (EvaluationContext::hasEngineV2Context($context)) {
            $evalCtx = EvaluationContext::fromRuntimeContext(
                state: $state,
                context: $context,
                frames: $frames,
                variables: $variables,
            );

            return $evaluator->evaluateV2($condition, $evalCtx);
        }

        return $evaluator->evaluate($condition, $state, $frames, $variables);
    }
}
