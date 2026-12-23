<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\Enums\LookupTrigger;
use Eidos\Forms\Fields\Traits\HasAuthorization;
use Eidos\Forms\Fields\Traits\HasConditions;
use Eidos\Forms\Fields\Traits\HasIdentity;
use Eidos\Forms\Fields\Traits\HasInboxPresentation;
use Eidos\Forms\Fields\Traits\HasLayout;
use Eidos\Forms\Fields\Traits\HasLocalization;
use Eidos\Forms\Fields\Traits\HasPresentation;
use Eidos\Forms\Fields\Traits\HasPrivacy;
use Eidos\Forms\Fields\Traits\HasSecurity;
use Eidos\Forms\Fields\Traits\HasState;
use Eidos\Forms\Fields\Traits\HasValidation;
use Eidos\Forms\Signing\HasSigner;
use Illuminate\Support\Traits\Macroable;
use Illuminate\Validation\Rules\RequiredIf;

/**
 * @phpstan-consistent-constructor
 */
abstract class AbstractField implements FieldContract
{
    use HasAuthorization;
    use HasConditions;
    use HasIdentity;
    use HasInboxPresentation;
    use HasLayout;
    use HasLocalization;
    use HasPresentation;
    use HasPrivacy;
    use HasSecurity;
    use HasSigner;
    use HasState;
    use HasValidation;
    use Macroable;

    private const FORBIDDEN_PATH_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    protected ?string $formula = null;

    /**
     * @var array{kind: 'field', source: string, map: array<int|string, mixed>|null, fallback: mixed, showResetAction: bool}|array{kind: 'formula', expression: string, showResetAction: bool}|null
     */
    protected ?array $defaultFrom = null;

    /**
     * @var array{
     *     provider: LookupProviderContract|class-string<LookupProviderContract>,
     *     trigger: LookupTrigger,
     *     buttonLabel: string|null,
     *     mapsTo: list<string>,
     *     overwriteDirty: bool,
     *     debounceMs: int,
     *     dependsOn: list<string>,
     *     minChars: int,
     * }|null
     */
    protected ?array $lookup = null;

    protected ?bool $analyticsOverride = null;

    protected bool $excludeFromBlankPrint = false;

    /** @var array<string, mixed>|null */
    protected ?array $blankPrintOptions = null;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    public static function make(string $name): static
    {
        return new static($name);
    }

    abstract public function getComponent(): string;

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function isVisible(array $state, array $context = []): bool
    {
        if (! $this->canBeSeen($context)) {
            return false;
        }

        return $this->evaluateVisibility($state, $context);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function isRequired(array $state, array $context = []): bool
    {
        return $this->required || $this->evaluateRequiredCondition($state, $context);
    }

    public function formula(string $expression): static
    {
        if ($this->defaultFrom !== null) {
            throw new \InvalidArgumentException("Field [{$this->name}] cannot combine formula() with defaultFrom() or defaultFromFormula().");
        }

        $this->formula = $expression;
        $this->readonly(true);

        return $this;
    }

    public function getFormula(): ?string
    {
        return $this->formula;
    }

    /**
     * @param  array<int|string, mixed>|null  $map
     */
    public function defaultFrom(
        string $sourceField,
        ?array $map = null,
        mixed $fallback = null,
        bool $showResetAction = false,
    ): static {
        if ($this->formula !== null) {
            throw new \InvalidArgumentException("Field [{$this->name}] cannot combine defaultFrom() with formula().");
        }

        $normalizedSource = $this->validateSafeFieldPath($sourceField, 'defaultFrom source', allowVariable: true);

        $this->defaultFrom = [
            'kind' => 'field',
            'source' => $normalizedSource,
            'map' => $map,
            'fallback' => $fallback,
            'showResetAction' => $showResetAction,
        ];

        return $this;
    }

    public function defaultFromFormula(
        string $expression,
        bool $showResetAction = false,
    ): static {
        if ($this->formula !== null) {
            throw new \InvalidArgumentException("Field [{$this->name}] cannot combine defaultFromFormula() with formula().");
        }

        $this->defaultFrom = [
            'kind' => 'formula',
            'expression' => $expression,
            'showResetAction' => $showResetAction,
        ];

        return $this;
    }

    /**
     * @return array{kind: 'field', source: string, map: array<int|string, mixed>|null, fallback: mixed, showResetAction: bool}|array{kind: 'formula', expression: string, showResetAction: bool}|null
     */
    public function getDefaultFrom(): ?array
    {
        return $this->defaultFrom;
    }

    /**
     * @param  list<string>  $mapsTo
     * @param  list<string>  $dependsOn
     */
    public function lookup(
        LookupProviderContract|string $provider,
        LookupTrigger|string $trigger = LookupTrigger::ActionButton,
        ?string $buttonLabel = null,
        array $mapsTo = [],
        bool $overwriteDirty = false,
        int $debounceMs = 400,
        array $dependsOn = [],
        int $minChars = 1,
    ): static {
        if (is_string($provider)) {
            if (! class_exists($provider) || ! is_a($provider, LookupProviderContract::class, true)) {
                throw new \InvalidArgumentException("Lookup provider [{$provider}] must implement LookupProviderContract.");
            }
        }

        $resolvedTrigger = is_string($trigger)
            ? LookupTrigger::from($trigger)
            : $trigger;

        $normalizedMapsTo = [];
        foreach ($mapsTo as $target) {
            $validatedTarget = $this->validateSafeFieldPath($target, 'lookup mapsTo');
            if (! in_array($validatedTarget, $normalizedMapsTo, true)) {
                $normalizedMapsTo[] = $validatedTarget;
            }
        }

        if ($normalizedMapsTo === []) {
            throw new \InvalidArgumentException("Field [{$this->name}] lookup() requires a non-empty mapsTo allowlist.");
        }

        $normalizedDependsOn = [];
        foreach ($dependsOn as $dependency) {
            $validatedDependency = $this->validateSafeFieldPath($dependency, 'lookup dependsOn');
            if (! in_array($validatedDependency, $normalizedDependsOn, true)) {
                $normalizedDependsOn[] = $validatedDependency;
            }
        }

        $this->lookup = [
            'provider' => $provider,
            'trigger' => $resolvedTrigger,
            'buttonLabel' => $buttonLabel,
            'mapsTo' => $normalizedMapsTo,
            'overwriteDirty' => $overwriteDirty,
            'debounceMs' => max(0, $debounceMs),
            'dependsOn' => $normalizedDependsOn,
            'minChars' => max(0, $minChars),
        ];

        return $this;
    }

    /**
     * @return array{
     *     provider: LookupProviderContract|class-string<LookupProviderContract>,
     *     trigger: LookupTrigger,
     *     buttonLabel: string|null,
     *     mapsTo: list<string>,
     *     overwriteDirty: bool,
     *     debounceMs: int,
     *     dependsOn: list<string>,
     *     minChars: int,
     * }|null
     */
    public function getLookup(): ?array
    {
        return $this->lookup;
    }

    public function withoutAnalytics(bool $exclude = true): static
    {
        $this->analyticsOverride = $exclude ? false : null;

        return $this;
    }

    public function withAnalytics(): static
    {
        $this->analyticsOverride = true;

        return $this;
    }

    public function getAnalyticsOverride(): ?bool
    {
        return $this->analyticsOverride;
    }

    public function excludeFromBlankPrint(bool $exclude = true): static
    {
        $this->excludeFromBlankPrint = $exclude;

        return $this;
    }

    public function isExcludedFromBlankPrint(): bool
    {
        return $this->excludeFromBlankPrint;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function blankPrint(array $options): static
    {
        $this->blankPrintOptions = $options;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getBlankPrintOptions(): ?array
    {
        return $this->blankPrintOptions;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    public function getRemoteConfig(array $context = []): ?array
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        $path = isset($context['path']) && is_string($context['path']) && $context['path'] !== ''
            ? $context['path']
            : $this->getPath();

        $label = $this->getLabel();

        $props = $this->getComponentProps($context);
        if ($this->isSensitive() || $this->isRedacted() || $this->isEncrypted()) {
            $props['sensitive'] = true;
        }

        $schema = [
            'nodeType' => 'field',
            'component' => $this->getComponent(),
            'name' => $this->getName(),
            'path' => $path,
            'label' => $this->resolveLocalized($label) ?? $label,
            'placeholder' => $this->resolveLocalized($this->getPlaceholder()),
            'hint' => $this->resolveLocalized($this->getHint()),
            'tooltip' => $this->resolveLocalized($this->getTooltip()),
            'prefix' => $this->getPrefix(),
            'suffix' => $this->getSuffix(),
            'icon' => $this->getIcon(),
            'copyable' => $this->isCopyable(),
            'columnSpan' => $this->getColumnSpan(),
            'columnStart' => $this->getColumnStart(),
            'labelPosition' => $this->getLabelPosition()?->value,
            'wrapperClass' => $this->getWrapperClass(),
            'inputClass' => $this->getInputClass(),
            'default' => $this->resolveDefault($context),
            'required' => $this->required,
            'disabled' => $this->isDisabled(),
            'readonly' => $this->isReadonly() || $this->formula !== null || ! $this->canBeEdited($context),
            'clearWhenHidden' => $this->getClearWhenHiddenOrNull()?->value,
            'validateOn' => $this->getValidateOn()?->value,
            'validationDebounceMs' => $this->getValidationDebounceMs(),
            'errorDisplay' => $this->getErrorDisplay(),
            'inputMask' => $this->getInputMask(),
            'unmaskOnSubmit' => $this->shouldUnmaskOnSubmit(),
            'deprecated' => $this->getDeprecated(),
            'conditions' => $this->serializeConditions(),
            'overrides' => $this->serializeOverrides(),
            'props' => $props,
            'options' => $this->serializeOptions(),
            'remote' => $this->getRemoteConfig($context),
        ];

        if ($this->isExcludedFromAutosave()) {
            $schema['excludeFromAutosave'] = true;
        }

        if ($this->isExcludedFromDrafts()) {
            $schema['excludeFromDrafts'] = true;
        }

        $softValidationMode = $this->getSoftValidationMode();
        if ($softValidationMode !== null) {
            $schema['softValidationMode'] = $softValidationMode->value;
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function serializeOptions(): array
    {
        return [];
    }

    /**
     * Determine whether an optional field should accept null submissions for auto-appended rules.
     *
     * @param  list<mixed>  $rules
     * @param  array<string, mixed>  $state
     */
    protected function shouldPrependNullable(array $rules, array $state): bool
    {
        if ($this->required) {
            return false;
        }

        foreach ($rules as $rule) {
            if (is_string($rule)) {
                $normalized = strtolower(trim($rule));
                if (
                    $normalized === 'required'
                    || str_starts_with($normalized, 'required_')
                    || $normalized === 'nullable'
                    || $normalized === 'filled'
                    || $normalized === 'accepted'
                    || str_starts_with($normalized, 'accepted_')
                    || $normalized === 'declined'
                    || str_starts_with($normalized, 'declined_')
                ) {
                    return false;
                }
            } elseif ($rule instanceof RequiredIf) {
                return false;
            }
        }

        if (
            $this->requiredCondition !== null
            && ! ($this->requiredCondition instanceof \Closure)
            && $this->evaluateRequiredCondition($state)
        ) {
            return false;
        }

        return true;
    }

    protected function validateSafeFieldPath(
        string $path,
        string $label,
        bool $allowVariable = false,
        bool $allowRelative = true,
    ): string {
        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new \InvalidArgumentException("Field [{$this->name}] {$label} path [{$path}] contains control characters.");
        }

        $trimmed = trim($path);
        if ($trimmed === '') {
            throw new \InvalidArgumentException("Field [{$this->name}] {$label} path must be a non-empty string.");
        }

        if ($allowVariable && preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*\z/', $trimmed) === 1) {
            return $trimmed;
        }

        $remainder = $trimmed;
        if (str_starts_with($remainder, '$.')) {
            if (! $allowRelative) {
                throw new \InvalidArgumentException("Field [{$this->name}] {$label} path [{$path}] cannot be relative.");
            }
            $remainder = substr($remainder, 2);
        } elseif (str_starts_with($remainder, '../')) {
            if (! $allowRelative) {
                throw new \InvalidArgumentException("Field [{$this->name}] {$label} path [{$path}] cannot be relative.");
            }
            while (str_starts_with($remainder, '../')) {
                $remainder = substr($remainder, 3);
            }
        }

        if ($remainder === '') {
            throw new \InvalidArgumentException("Field [{$this->name}] {$label} path [{$path}] is invalid.");
        }

        foreach (explode('.', $remainder) as $segment) {
            if (
                $segment === ''
                || in_array($segment, self::FORBIDDEN_PATH_SEGMENTS, true)
                || preg_match('/^[A-Za-z0-9_-]+\z/', $segment) !== 1
            ) {
                throw new \InvalidArgumentException("Field [{$this->name}] {$label} path [{$path}] contains an invalid or forbidden segment [{$segment}].");
            }
        }

        return $trimmed;
    }
}
