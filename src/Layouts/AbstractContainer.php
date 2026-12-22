<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Closure;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Fields\Traits\HasPrivacy;
use InvalidArgumentException;

abstract class AbstractContainer implements ContainerContract
{
    use HasPrivacy;

    protected string $name = '';

    protected ?string $path = null;

    protected ?string $label = null;

    protected ?string $description = null;

    protected ?string $icon = null;

    /** @var list<NodeContract> */
    protected array $children = [];

    /** @var array<string, int>|null */
    protected ?array $columnSpan = null;

    /** @var array<string, int>|null */
    protected ?array $columnStart = null;

    protected bool $disabled = false;

    protected bool $readonly = false;

    protected ClearWhenHidden $clearWhenHidden = ClearWhenHidden::OnSubmit;

    protected Condition|Closure|bool|null $visibleCondition = null;

    protected Condition|Closure|bool|null $hiddenCondition = null;

    protected ?Condition $disabledCondition = null;

    protected ?Condition $readonlyCondition = null;

    protected bool|Closure $canSee = true;

    protected bool|Closure $canEdit = true;

    /** @var string|list<string>|null */
    protected string|array|null $featureFlag = null;

    protected bool $featureFlagNegated = false;

    /** @var list<mixed>|Closure */
    protected array|Closure $rules = [];

    /** @var array<string, string> */
    protected array $validationMessages = [];

    /** @var list<mixed>|Closure */
    protected array|Closure $softRules = [];

    /** @var array<string, string> */
    protected array $softValidationMessages = [];

    protected ?SoftValidationMode $softValidationMode = null;

    protected bool $shuffleChildren = false;

    /** @var list<string> */
    protected array $pinnedChildren = [];

    abstract public function getComponent(): string;

    public function getName(): string
    {
        return $this->name;
    }

    public function getPath(): string
    {
        return $this->path ?? $this->getPrefix() ?? $this->name;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    /**
     * @return list<NodeContract>
     */
    public function getChildren(): array
    {
        return $this->children;
    }

    /**
     * @param  list<string>  $pin
     */
    public function shuffleChildren(bool $shuffle = true, array $pin = []): static
    {
        $this->shuffleChildren = $shuffle;
        $this->pinnedChildren = array_values($pin);

        return $this;
    }

    public function shouldShuffleChildren(): bool
    {
        return $this->shuffleChildren;
    }

    /**
     * @return list<string>
     */
    public function getPinnedChildren(): array
    {
        return $this->pinnedChildren;
    }

    public function getPrefix(): ?string
    {
        return null;
    }

    public function getRelationship(): ?string
    {
        return null;
    }

    /**
     * @return array<string, int>|null
     */
    public function getColumnSpan(): ?array
    {
        return $this->columnSpan;
    }

    /**
     * @return array<string, int>|null
     */
    public function getColumnStart(): ?array
    {
        return $this->columnStart;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function isReadonly(): bool
    {
        return $this->readonly;
    }

    public function getClearWhenHidden(): ClearWhenHidden
    {
        return $this->clearWhenHidden;
    }

    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function path(?string $path): static
    {
        $this->path = $path;

        return $this;
    }

    public function label(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /**
     * @param  list<NodeContract>  $children
     */
    public function schema(array $children): static
    {
        $this->children = $children;

        return $this;
    }

    /**
     * Return a shallow clone with replaced child nodes (for SchemaSerializer hydration).
     *
     * @param  list<NodeContract>  $children
     */
    public function withChildren(array $children): static
    {
        $clone = clone $this;
        $clone->children = $children;

        return $clone;
    }

    /**
     * @param  int|string|array<string, int>|null  $span
     */
    public function columnSpan(int|string|array|null $span): static
    {
        $this->columnSpan = $this->normalizeResponsiveValue($span, allowFull: true);

        return $this;
    }

    public function columnSpanFull(): static
    {
        $this->columnSpan = ['default' => 12];

        return $this;
    }

    /**
     * @param  int|array<string, int>|null  $start
     */
    public function columnStart(int|array|null $start): static
    {
        $this->columnStart = $this->normalizeResponsiveValue($start, allowFull: false);

        return $this;
    }

    public function disabled(bool $disabled = true): static
    {
        $this->disabled = $disabled;

        return $this;
    }

    public function readonly(bool $readonly = true): static
    {
        $this->readonly = $readonly;

        return $this;
    }

    public function clearWhenHidden(ClearWhenHidden $policy = ClearWhenHidden::OnHidden): static
    {
        $this->clearWhenHidden = $policy;

        return $this;
    }

    /**
     * @param  Condition|Closure|array<string, mixed>|bool|null  $condition
     */
    public function visibleWhen(Condition|Closure|array|bool|null $condition): static
    {
        $this->visibleCondition = is_array($condition) ? Condition::fromArray($condition) : $condition;

        return $this;
    }

    /**
     * @param  Condition|Closure|array<string, mixed>|bool|null  $condition
     */
    public function hiddenWhen(Condition|Closure|array|bool|null $condition): static
    {
        $this->hiddenCondition = is_array($condition) ? Condition::fromArray($condition) : $condition;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|null  $condition
     */
    public function disabledWhen(Condition|array|null $condition): static
    {
        $this->disabledCondition = is_array($condition) ? Condition::fromArray($condition) : $condition;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|null  $condition
     */
    public function readonlyWhen(Condition|array|null $condition): static
    {
        $this->readonlyCondition = is_array($condition) ? Condition::fromArray($condition) : $condition;

        return $this;
    }

    public function canSee(bool|Closure $condition): static
    {
        $this->canSee = $condition;

        return $this;
    }

    public function canEdit(bool|Closure $condition): static
    {
        $this->canEdit = $condition;

        return $this;
    }

    /**
     * @param  string|array<array-key, string>  $feature
     */
    public function whenFeature(string|array $feature): static
    {
        $this->featureFlag = is_array($feature) ? array_values($feature) : $feature;
        $this->featureFlagNegated = false;

        return $this;
    }

    /**
     * @param  string|array<array-key, string>  $feature
     */
    public function unlessFeature(string|array $feature): static
    {
        $this->featureFlag = is_array($feature) ? array_values($feature) : $feature;
        $this->featureFlagNegated = true;

        return $this;
    }

    /**
     * @return string|list<string>|null
     */
    public function getFeatureFlag(): string|array|null
    {
        return $this->featureFlag;
    }

    public function isFeatureFlagNegated(): bool
    {
        return $this->featureFlagNegated;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function canBeSeen(array $context = []): bool
    {
        if (is_bool($this->canSee)) {
            return $this->canSee;
        }

        return (bool) ($this->canSee)($context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function canBeEdited(array $context = []): bool
    {
        if (is_bool($this->canEdit)) {
            return $this->canEdit;
        }

        return (bool) ($this->canEdit)($context);
    }

    /**
     * @param  list<mixed>|Closure  $rules
     */
    public function rules(array|Closure $rules): static
    {
        $this->rules = $rules;

        return $this;
    }

    /**
     * @param  array<string, string>  $messages
     */
    public function validationMessages(array $messages): static
    {
        $this->validationMessages = $messages;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        if ($this->rules instanceof Closure) {
            $resolved = ($this->rules)($state);

            return is_array($resolved) ? array_values($resolved) : [];
        }

        return $this->rules;
    }

    /**
     * @return array<string, string>
     */
    public function getValidationMessages(): array
    {
        return $this->validationMessages;
    }

    /**
     * @param  list<mixed>|Closure  $rules
     */
    public function softRules(array|Closure $rules): static
    {
        $this->softRules = $rules;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getSoftRules(array $state): array
    {
        if ($this->softRules instanceof Closure) {
            $resolved = ($this->softRules)($state);

            return is_array($resolved) ? array_values($resolved) : [];
        }

        return $this->softRules;
    }

    /**
     * @param  array<string, string>  $messages
     */
    public function softValidationMessages(array $messages): static
    {
        $this->softValidationMessages = $messages;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getSoftValidationMessages(): array
    {
        return $this->softValidationMessages;
    }

    public function softValidationMode(SoftValidationMode|string|null $mode): static
    {
        $this->softValidationMode = is_string($mode) ? SoftValidationMode::from($mode) : $mode;

        return $this;
    }

    public function getSoftValidationMode(): ?SoftValidationMode
    {
        return $this->softValidationMode;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function isVisible(array $state, array $context = []): bool
    {
        if (! $this->canBeSeen($context)) {
            return false;
        }

        $frames = $this->extractFrames($context);
        $variables = [];
        $rawVariables = $context[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] ?? null;
        if (is_array($rawVariables)) {
            /** @var array<string, mixed> $rawVariables */
            $variables = $rawVariables;
        }
        $evaluator = new ConditionEvaluator;
        $evalCtx = (
            ($this->visibleCondition instanceof Condition || $this->hiddenCondition instanceof Condition)
            && EvaluationContext::hasEngineV2Context($context)
        )
            ? EvaluationContext::fromRuntimeContext(
                state: $state,
                context: $context,
                frames: $frames,
                variables: $variables,
            )
            : null;

        if ($this->visibleCondition === false) {
            return false;
        }

        if ($this->visibleCondition instanceof Condition) {
            $visible = $evalCtx !== null
                ? $evaluator->evaluateV2($this->visibleCondition, $evalCtx)
                : $evaluator->evaluate($this->visibleCondition, $state, $frames, $variables);
            if (! $visible) {
                return false;
            }
        }

        if ($this->visibleCondition instanceof Closure && ! (bool) ($this->visibleCondition)($state, $context)) {
            return false;
        }

        if ($this->hiddenCondition === true) {
            return false;
        }

        if ($this->hiddenCondition instanceof Condition) {
            $hidden = $evalCtx !== null
                ? $evaluator->evaluateV2($this->hiddenCondition, $evalCtx)
                : $evaluator->evaluate($this->hiddenCondition, $state, $frames, $variables);
            if ($hidden) {
                return false;
            }
        }

        if ($this->hiddenCondition instanceof Closure && (bool) ($this->hiddenCondition)($state, $context)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>|null  $serializedChildren
     * @return array<string, mixed>
     */
    public function toArray(array $context = [], ?array $serializedChildren = null): array
    {
        if ($serializedChildren !== null) {
            $children = $serializedChildren;
        } else {
            $children = [];
            foreach ($this->children as $child) {
                if (method_exists($child, 'canBeSeen') && $child->canBeSeen($context) === false) {
                    continue;
                }

                $children[] = $child->toArray($context);
            }
        }

        return [
            'nodeType' => 'container',
            'component' => $this->getComponent(),
            'name' => $this->name,
            'path' => $this->getPath(),
            'label' => $this->label,
            'description' => $this->description,
            'icon' => $this->icon,
            'columnSpan' => $this->columnSpan,
            'columnStart' => $this->columnStart,
            'disabled' => $this->disabled,
            'readonly' => $this->readonly || ! $this->canBeEdited($context),
            'conditions' => [
                'visible' => $this->serializeVisibleCondition(),
                'disabled' => $this->disabledCondition?->toArray(),
                'readonly' => $this->readonlyCondition?->toArray(),
            ],
            'props' => $this->containerProps(),
            'children' => $children,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function serializeVisibleCondition(): ?array
    {
        $parts = [];

        if ($this->visibleCondition instanceof Condition) {
            $parts[] = $this->visibleCondition;
        } elseif ($this->visibleCondition === false) {
            $parts[] = Condition::not(Condition::and());
        }

        if ($this->hiddenCondition instanceof Condition) {
            $parts[] = Condition::not($this->hiddenCondition);
        } elseif ($this->hiddenCondition === true) {
            $parts[] = Condition::not(Condition::and());
        }

        if ($parts === []) {
            return null;
        }

        if (count($parts) === 1) {
            return $parts[0]->toArray();
        }

        return Condition::all($parts)->toArray();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    protected function extractFrames(array $context): array
    {
        $rawFrames = $context[HiddenStateCleaner::CONTEXT_FRAMES_KEY] ?? [];
        if (! is_array($rawFrames)) {
            return [];
        }

        $frames = [];
        foreach ($rawFrames as $frame) {
            if (is_array($frame)) {
                /** @var array<string, mixed> $frame */
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    /**
     * @param  int|string|array<string, int>|null  $value
     * @return array<string, int>|null
     */
    protected function normalizeResponsiveValue(int|string|array|null $value, bool $allowFull): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return ['default' => $value];
        }

        if (is_string($value)) {
            if ($allowFull && $value === 'full') {
                return ['default' => 12];
            }

            throw new InvalidArgumentException("Invalid responsive layout value [{$value}].");
        }

        $normalized = [];
        foreach ($value as $breakpoint => $number) {
            $normalized[$breakpoint] = $number;
        }

        return $normalized;
    }
}
