<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Engine\LocaleData;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\LookupTable;
use Eidos\Forms\Support\ShortcutValidator;
use Illuminate\Container\Container as IlluminateContainer;
use InvalidArgumentException;

abstract class AbstractAction
{
    private const VARIANTS = [
        'primary',
        'secondary',
        'outline',
        'ghost',
        'destructive',
        'link',
    ];

    protected ?string $icon = null;

    protected bool $disabled = false;

    protected Condition|Closure|bool|null $visibleCondition = null;

    protected Condition|Closure|bool|null $hiddenCondition = null;

    protected ?Condition $disabledCondition = null;

    protected bool|Closure $canSee = true;

    /** @var string|list<string>|null */
    protected string|array|null $featureFlag = null;

    protected bool $featureFlagNegated = false;

    protected ?ConfirmDialog $confirm = null;

    protected ?string $url = null;

    protected ?string $shortcut = null;

    protected ?PostSubmitBehavior $postSubmit = null;

    /** @var list<string> */
    protected array $preserveFields = [];

    /** @var list<string> */
    protected array $reloadOnly = [];

    protected function __construct(
        protected string $name,
        protected string $label,
        protected string $loadingLabel,
        protected string $variant,
    ) {
        $this->variant($variant);
    }

    abstract public function getType(): string;

    public function getName(): string
    {
        return $this->name;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getLoadingLabel(): string
    {
        return $this->loadingLabel;
    }

    public function getVariant(): string
    {
        return $this->variant;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function getConfirm(): ?ConfirmDialog
    {
        return $this->confirm;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function getShortcut(): ?string
    {
        return $this->shortcut;
    }

    public function getPostSubmit(): ?PostSubmitBehavior
    {
        return $this->postSubmit;
    }

    /**
     * @return list<string>
     */
    public function getPreserveFields(): array
    {
        return $this->preserveFields;
    }

    /**
     * @return list<string>
     */
    public function getReloadOnly(): array
    {
        return $this->reloadOnly;
    }

    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function loadingLabel(string $loadingLabel): static
    {
        $this->loadingLabel = $loadingLabel;

        return $this;
    }

    public function variant(string $variant): static
    {
        if (! in_array($variant, self::VARIANTS, true)) {
            throw new InvalidArgumentException("Invalid action variant [{$variant}].");
        }

        $this->variant = $variant;

        return $this;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function disabled(bool $disabled = true): static
    {
        $this->disabled = $disabled;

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

    public function canSee(bool|Closure $condition): static
    {
        $this->canSee = $condition;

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
        $evalCtx = $this->hasEngineV2Context($context)
            ? $this->buildEvaluationContext($state, $context, $variables)
            : null;

        if ($this->visibleCondition === false) {
            return false;
        }

        if ($this->visibleCondition instanceof Condition && ! $this->evaluateActionCondition($evaluator, $this->visibleCondition, $state, $frames, $variables, $evalCtx)) {
            return false;
        }

        if ($this->visibleCondition instanceof Closure && ! (bool) ($this->visibleCondition)($state, $context)) {
            return false;
        }

        if ($this->hiddenCondition === true) {
            return false;
        }

        if ($this->hiddenCondition instanceof Condition && $this->evaluateActionCondition($evaluator, $this->hiddenCondition, $state, $frames, $variables, $evalCtx)) {
            return false;
        }

        if ($this->hiddenCondition instanceof Closure && (bool) ($this->hiddenCondition)($state, $context)) {
            return false;
        }

        return true;
    }

    public function confirm(
        ConfirmDialog|string|null $dialog,
        string $description = '',
        string $confirmLabel = 'Confirm',
        string $cancelLabel = 'Cancel',
        bool $destructive = false,
    ): static {
        if (is_string($dialog)) {
            $this->confirm = ConfirmDialog::make(
                title: $dialog,
                description: $description,
                confirmLabel: $confirmLabel,
                cancelLabel: $cancelLabel,
                destructive: $destructive,
            );
        } else {
            $this->confirm = $dialog;
        }

        return $this;
    }

    public function url(?string $url): static
    {
        $this->url = $url;

        return $this;
    }

    public function shortcut(?string $combo): static
    {
        if ($combo === null) {
            $this->shortcut = null;

            return $this;
        }

        ShortcutValidator::assertValid($combo);
        $this->shortcut = ShortcutValidator::normalize($combo);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        return [
            'type' => $this->getType(),
            'name' => $this->name,
            'label' => $this->label,
            'loadingLabel' => $this->loadingLabel,
            'variant' => $this->variant,
            'icon' => $this->icon,
            'disabled' => $this->disabled,
            'conditions' => [
                'visible' => $this->serializeVisibleCondition(),
                'disabled' => $this->disabledCondition?->toArray(),
            ],
            'confirm' => $this->confirm?->toArray(),
            'url' => $this->url,
            'shortcut' => $this->shortcut,
            'postSubmit' => $this->postSubmit?->value,
            'preserveFields' => $this->preserveFields,
            'reloadOnly' => $this->reloadOnly,
        ];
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
     * @param  array<string, mixed>  $context
     */
    private function hasEngineV2Context(array $context): bool
    {
        if (array_key_exists('engine_version', $context)) {
            $rawVersion = $context['engine_version'];

            return (is_int($rawVersion) ? $rawVersion : (is_numeric($rawVersion) ? (int) $rawVersion : 0)) >= 2;
        }

        foreach (['engine_context_vars', 'engine_user_vars', 'engine_lookup_tables', 'engine_server_flags', 'engine_timezone', 'engine_locale'] as $key) {
            if (array_key_exists($key, $context)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     */
    private function buildEvaluationContext(array $state, array $context, array $variables): EvaluationContext
    {
        $container = IlluminateContainer::getInstance();

        /** @var array<string, mixed> $contextVars */
        $contextVars = is_array($context['engine_context_vars'] ?? null) ? $context['engine_context_vars'] : [];
        /** @var array<string, mixed> $userVars */
        $userVars = is_array($context['engine_user_vars'] ?? null)
            ? $context['engine_user_vars']
            : ['authenticated' => ($context['user'] ?? null) !== null];
        if (! array_key_exists('authenticated', $userVars)) {
            $userVars['authenticated'] = ($context['user'] ?? null) !== null;
        }

        /** @var array<string, LookupTable> $lookupTables */
        $lookupTables = [];
        if (is_array($context['engine_lookup_tables'] ?? null)) {
            foreach ($context['engine_lookup_tables'] as $name => $table) {
                if (is_string($name) && $table instanceof LookupTable) {
                    $lookupTables[$name] = $table;
                }
            }
        }

        /** @var array<string, bool> $serverFlags */
        $serverFlags = [];
        if (is_array($context['engine_server_flags'] ?? null)) {
            foreach ($context['engine_server_flags'] as $flagKey => $flagValue) {
                if (is_string($flagKey)) {
                    $serverFlags[$flagKey] = (bool) $flagValue;
                }
            }
        }

        $timezone = is_string($context['engine_timezone'] ?? null) && $context['engine_timezone'] !== ''
            ? $context['engine_timezone']
            : 'UTC';
        $locale = is_string($context['engine_locale'] ?? null) && $context['engine_locale'] !== ''
            ? $context['engine_locale']
            : ($container->bound('translator') ? (string) $container->make('translator')->getLocale() : 'en');
        if ($locale === '') {
            $locale = 'en';
        }

        $localeData = $container->bound(LocaleData::class)
            ? $container->make(LocaleData::class)
            : LocaleData::default();
        $functions = $container->bound(FunctionRegistry::class)
            ? $container->make(FunctionRegistry::class)
            : new FunctionRegistry;

        return new EvaluationContext(
            state: $state,
            scope: null,
            computed: $variables,
            variables: [
                'context' => $contextVars,
                'user' => $userVars,
            ],
            lookupTables: $lookupTables,
            serverFlags: $serverFlags,
            timezone: $timezone,
            locale: $locale,
            now: CarbonImmutable::now('UTC'),
            localeData: $localeData,
            functions: $functions,
            allowServerOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     */
    private function evaluateActionCondition(
        ConditionEvaluator $evaluator,
        Condition $condition,
        array $state,
        array $frames,
        array $variables,
        ?EvaluationContext $evalCtx,
    ): bool {
        if ($evalCtx !== null) {
            return $evaluator->evaluateV2($condition, $evalCtx);
        }

        return $evaluator->evaluate($condition, $state, $frames, $variables);
    }
}
