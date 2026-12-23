<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\Enums\PhoneDisplayFormat;
use Eidos\Forms\Enums\PhoneNumberType;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Phone\PhoneNumberNormalizer;
use Eidos\Forms\Support\NormalizationContext;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\WireNormalizationFailure;
use Eidos\Forms\Validation\Rules\Phone;
use Illuminate\Http\Request;
use stdClass;

class PhoneInput extends AbstractField implements ContextualNormalizesWireValue, ProvidesLintChecks
{
    protected ?string $defaultCountry = null;

    protected ?string $defaultCountryFrom = null;

    protected ?Closure $defaultCountryResolver = null;

    /** @var list<string>|null */
    protected ?array $countries = null;

    /** @var list<string>|null */
    protected ?array $excludeCountries = null;

    /** @var list<string> */
    protected array $preferredCountries = [];

    /** @var list<PhoneNumberType>|null */
    protected ?array $allowedTypes = null;

    protected bool $strict = true;

    protected PhoneDisplayFormat $displayFormat = PhoneDisplayFormat::International;

    protected ?string $extensionField = null;

    protected bool $showCountryPicker = true;

    protected PhoneNumberNormalizer $normalizer;

    public function __construct(string $name)
    {
        parent::__construct($name);
        $this->normalizer = new PhoneNumberNormalizer;
        $this->pii(PiiCategory::Phone);
    }

    public function getComponent(): string
    {
        return 'phone';
    }

    public function defaultCountry(string $country): static
    {
        $this->defaultCountry = PhoneNumberNormalizer::normalizeRegion($country);

        return $this;
    }

    public function defaultCountryFrom(string $fieldPath): static
    {
        $this->defaultCountryFrom = $this->validateSafeFieldPath($fieldPath, 'defaultCountryFrom');

        return $this;
    }

    /**
     * @param  Closure(Request): ?string  $resolver
     */
    public function defaultCountryUsing(Closure $resolver): static
    {
        $this->defaultCountryResolver = $resolver;

        return $this;
    }

    /**
     * @param  list<string>  $countries
     */
    public function countries(array $countries): static
    {
        $normalized = [];
        foreach ($countries as $code) {
            $region = PhoneNumberNormalizer::normalizeRegion($code);
            if ($region !== null && ! in_array($region, $normalized, true)) {
                $normalized[] = $region;
            }
        }
        $this->countries = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $countries
     */
    public function excludeCountries(array $countries): static
    {
        $normalized = [];
        foreach ($countries as $code) {
            $region = PhoneNumberNormalizer::normalizeRegion($code);
            if ($region !== null && ! in_array($region, $normalized, true)) {
                $normalized[] = $region;
            }
        }
        $this->excludeCountries = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $countries
     */
    public function preferredCountries(array $countries): static
    {
        $normalized = [];
        foreach ($countries as $code) {
            $region = PhoneNumberNormalizer::normalizeRegion($code);
            if ($region !== null && ! in_array($region, $normalized, true)) {
                $normalized[] = $region;
            }
        }
        $this->preferredCountries = $normalized;

        return $this;
    }

    /**
     * @param  list<PhoneNumberType>  $types
     */
    public function allowedTypes(array $types): static
    {
        $this->allowedTypes = $types;

        return $this;
    }

    public function strict(bool $strict = true): static
    {
        $this->strict = $strict;

        return $this;
    }

    public function lenient(bool $lenient = true): static
    {
        $this->strict = ! $lenient;

        return $this;
    }

    public function displayFormat(PhoneDisplayFormat|string $format): static
    {
        $this->displayFormat = is_string($format)
            ? PhoneDisplayFormat::from($format)
            : $format;

        return $this;
    }

    public function extension(string $field): static
    {
        $this->extensionField = $this->validateSafeFieldPath($field, 'extension');

        return $this;
    }

    public function getExtensionField(): ?string
    {
        return $this->extensionField;
    }

    public function showCountryPicker(bool $show = true): static
    {
        $this->showCountryPicker = $show;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function resolveDefaultCountry(array $state = [], array $context = []): ?string
    {
        if ($this->defaultCountryFrom !== null) {
            $raw = PathResolver::get($state, $this->defaultCountryFrom);
            if (is_string($raw) && PhoneNumberNormalizer::isIsoAlpha2($raw)) {
                return strtoupper($raw);
            }
        }

        if ($this->defaultCountryResolver !== null && isset($context['request']) && $context['request'] instanceof Request) {
            $resolved = ($this->defaultCountryResolver)($context['request']);
            if (is_string($resolved) && PhoneNumberNormalizer::isIsoAlpha2($resolved)) {
                return strtoupper($resolved);
            }
        }

        if ($this->defaultCountry !== null) {
            return $this->defaultCountry;
        }

        try {
            if (function_exists('config')) {
                $configured = config('form-builder.phone.default_country', 'GB');
                if (is_string($configured) && PhoneNumberNormalizer::isIsoAlpha2($configured)) {
                    return strtoupper($configured);
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly outside Laravel config container.
        }

        return 'GB';
    }

    public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed
    {
        if ($wire === null || $wire === '') {
            return null;
        }

        $input = null;
        $country = null;

        if (is_string($wire)) {
            $input = $wire;
        } elseif (is_array($wire)) {
            $rawInput = $wire['input'] ?? null;
            if ($rawInput === null || $rawInput === '') {
                return null;
            }
            if (! is_string($rawInput)) {
                return new WireNormalizationFailure('form-builder::validation.phone.invalid', original: $wire);
            }
            $input = $rawInput;
            $rawCountry = $wire['country'] ?? null;
            if (is_string($rawCountry) && PhoneNumberNormalizer::isIsoAlpha2($rawCountry)) {
                $country = strtoupper($rawCountry);
            }
        } else {
            return new WireNormalizationFailure('form-builder::validation.phone.invalid', original: $wire);
        }

        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        $effectiveRegion = str_starts_with($trimmed, '+')
            ? null
            : ($country ?? $this->resolveDefaultCountry($context->state, $context->context));

        $parsed = $this->normalizer->parse($trimmed, $effectiveRegion, $this->extensionField !== null);
        if ($parsed === null) {
            return new WireNormalizationFailure('form-builder::validation.phone.invalid', original: $wire);
        }

        $context->setMeta('phone_region', $parsed['region']);
        $context->setMeta('phone_type', $parsed['type']->value);
        if ($parsed['extension'] !== null) {
            $context->setMeta('phone_extension', $parsed['extension']);
        }

        return $parsed['e164'];
    }

    public function toWireValue(mixed $canonical, NormalizationContext $context): mixed
    {
        if ($canonical === null || $canonical === '') {
            return null;
        }

        if (is_array($canonical) && array_key_exists('input', $canonical)) {
            return $canonical;
        }

        if (! is_string($canonical)) {
            return null;
        }

        $defaultCountry = $this->resolveDefaultCountry($context->state, $context->context);
        $parsed = $this->normalizer->parse($canonical, $defaultCountry, $this->extensionField !== null);
        if ($parsed === null) {
            return [
                'input' => $canonical,
                'country' => $defaultCountry,
            ];
        }

        return [
            'input' => $this->normalizer->format($parsed['e164'], $this->displayFormat),
            'country' => $parsed['region'] ?? $defaultCountry,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);
        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        $rules[] = new Phone(
            countries: $this->countries,
            excludeCountries: $this->excludeCountries,
            types: $this->allowedTypes,
            strict: $this->strict,
            defaultCountry: $this->resolveDefaultCountry($state),
            allowExtension: $this->extensionField !== null,
            normalizer: $this->normalizer,
        );

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        $issues = [];
        if ($this->countries !== null && $this->excludeCountries !== null) {
            $issues[] = [
                'rule' => 'phone_countries_conflict',
                'severity' => 'warning',
                'path' => $path,
                'message' => "PhoneInput [{$path}] specifies both countries() and excludeCountries(); allowlist wins.",
                'meta' => new stdClass,
            ];
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'phone' => [
                'defaultCountry' => $this->resolveDefaultCountry([], $context),
                'defaultCountryFrom' => $this->defaultCountryFrom,
                'countries' => $this->countries,
                'excludeCountries' => $this->excludeCountries,
                'preferredCountries' => $this->preferredCountries,
                'displayFormat' => $this->displayFormat->value,
                'showCountryPicker' => $this->showCountryPicker,
                'extensionPath' => $this->extensionField,
            ],
        ];
    }
}
