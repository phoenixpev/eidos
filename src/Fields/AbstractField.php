<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Fields\Traits\HasAuthorization;
use Eidos\Forms\Fields\Traits\HasConditions;
use Eidos\Forms\Fields\Traits\HasIdentity;
use Eidos\Forms\Fields\Traits\HasLayout;
use Eidos\Forms\Fields\Traits\HasLocalization;
use Eidos\Forms\Fields\Traits\HasPresentation;
use Eidos\Forms\Fields\Traits\HasSecurity;
use Eidos\Forms\Fields\Traits\HasState;
use Eidos\Forms\Fields\Traits\HasValidation;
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
    use HasLayout;
    use HasLocalization;
    use HasPresentation;
    use HasSecurity;
    use HasState;
    use HasValidation;
    use Macroable;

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
            'readonly' => $this->isReadonly() || ! $this->canBeEdited($context),
            'clearWhenHidden' => $this->getClearWhenHiddenOrNull()?->value,
            'validateOn' => $this->getValidateOn()?->value,
            'validationDebounceMs' => $this->getValidationDebounceMs(),
            'errorDisplay' => $this->getErrorDisplay(),
            'inputMask' => $this->getInputMask(),
            'unmaskOnSubmit' => $this->shouldUnmaskOnSubmit(),
            'deprecated' => $this->getDeprecated(),
            'conditions' => $this->serializeConditions(),
            'overrides' => $this->serializeOverrides(),
            'props' => $this->getComponentProps($context),
            'options' => $this->serializeOptions(),
            'remote' => $this->getRemoteConfig($context),
        ];

        if ($this->isExcludedFromAutosave()) {
            $schema['excludeFromAutosave'] = true;
        }

        if ($this->isExcludedFromDrafts()) {
            $schema['excludeFromDrafts'] = true;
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
}
