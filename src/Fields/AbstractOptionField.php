<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use BackedEnum;
use Closure;
use Eidos\Forms\Capacity\FullBehavior;
use Eidos\Forms\Contracts\CapacityProviderContract;
use Eidos\Forms\Contracts\HasLabel;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Enums\CacheVisibility;
use Eidos\Forms\Enums\DependencyBehavior;
use Eidos\Forms\Enums\OptionTemplate;
use Eidos\Forms\Fields\Options\Option;
use Eidos\Forms\Fields\Traits\HasQuizScoring;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Reporting\ReportingMeta;
use Eidos\Forms\Support\EnumOptionResolver;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

abstract class AbstractOptionField extends AbstractField
{
    use HasQuizScoring;

    public const DEFAULT_OTHER_SENTINEL = '__other__';

    private const ALLOWED_MODAL_SIZES = ['sm', 'md', 'lg', 'xl', '2xl', 'full'];

    private const ALLOWED_MODAL_MODES = ['modal', 'slide_over'];

    /** @var list<OptionItem> */
    protected array $options = [];

    /** @var array{sentinel: string, label: string, placeholder: string}|null */
    protected ?array $allowOther = null;

    /** @var list<string> */
    protected array $exclusiveOptions = [];

    /**
     * E09 companion-path allowOther() specification (null when only Wave 4A inline mode is used).
     *
     * @var array{value: string|int, label: string, path: string, inputLabel: string, placeholder: string|null, maxLength: int, required: bool}|null
     */
    protected ?array $companionOther = null;

    protected ?string $otherPathOverride = null;

    protected ?Closure $otherFieldConfigurator = null;

    /** @var array<string, string> */
    protected array $otherValidationMessages = [];

    /**
     * Server-only option capacities parsed from Option::capacity().
     *
     * @var array<string, int|null>
     */
    protected array $optionCapacities = [];

    /**
     * Server-only correct option values parsed from Option::correct(). NEVER serialized.
     *
     * @var list<string|int>
     */
    protected array $optionCorrectValues = [];

    /** @var list<string|int> */
    protected array $optionPinnedValues = [];

    /** @var list<string> */
    protected array $optionExclusiveValues = [];

    protected ?string $capacityPoolKey = null;

    protected ?int $showRemainingBelow = null;

    protected FullBehavior $whenFullBehavior = FullBehavior::Disable;

    protected ?int $maxWaitlist = null;

    protected ?int $holdMinutes = null;

    protected ?string $quantityFromField = null;

    protected int $quantityMax = 1;

    /** @var list<string>|null */
    protected ?array $releaseOnStatuses = null;

    /** @var CapacityProviderContract|class-string<CapacityProviderContract>|null */
    protected CapacityProviderContract|string|null $capacityProvider = null;

    protected bool $shuffleOptions = false;

    /** @var list<string|int> */
    protected array $explicitPinnedOptions = [];

    protected ?ReportingMeta $reportingMeta = null;

    protected ?string $notApplicableValue = null;

    protected ?string $notApplicableLabel = null;

    protected bool $searchable = false;

    protected int $minChars = 0;

    protected int $debounceMs = 250;

    protected bool $clearable = true;

    /** @var OptionProviderContract|class-string<OptionProviderContract>|null */
    protected OptionProviderContract|string|null $optionProvider = null;

    protected ?string $remoteEndpoint = null;

    /** @var list<string> */
    protected array $dependsOn = [];

    protected DependencyBehavior $dependencyBehavior = DependencyBehavior::ClearAndRefetch;

    protected bool $paginated = false;

    protected int $perPage = 20;

    protected OptionTemplate $optionTemplate = OptionTemplate::Simple;

    protected ?string $waitingPlaceholder = null;

    /** @var list<OptionItem> */
    protected array $hydratedSelected = [];

    protected ?string $relationship = null;

    protected string $relationshipTitleAttribute = 'name';

    /**
     * @var array{
     *     formClass: class-string<AbstractForm>,
     *     buttonLabel: ?string,
     *     modalTitle: ?string,
     *     prefillField: ?string,
     *     modalSize: ?string,
     *     modalMode: ?string,
     * }|null
     */
    protected ?array $createOptionForm = null;

    protected ?CacheVisibility $httpCacheVisibility = null;

    protected ?int $httpCacheMaxAge = null;

    /**
     * @var array{
     *     sourcePaths: list<string>,
     *     minConfidence: float|null,
     *     maxSuggestions: int|null,
     *     instructions: string|null,
     * }|null
     */
    protected ?array $aiSuggestConfig = null;

    /**
     * @param  array<int|string, mixed>|class-string<BackedEnum>  $options
     */
    public function options(array|string $options): static
    {
        $this->optionCapacities = [];
        $this->optionCorrectValues = [];
        $this->optionPinnedValues = [];
        $this->optionExclusiveValues = [];

        if (is_string($options)) {
            $this->options = $this->normalizeEnumOptions($options);

            return $this;
        }

        $this->options = $this->normalizeOptionItems($options, captureMetadata: true);

        return $this;
    }

    /**
     * @return list<OptionItem>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function httpCache(CacheVisibility|string $visibility, ?int $maxAge = null): static
    {
        $this->httpCacheVisibility = $visibility instanceof CacheVisibility
            ? $visibility
            : CacheVisibility::from($visibility);
        $this->httpCacheMaxAge = $maxAge !== null ? max(0, $maxAge) : null;

        return $this;
    }

    public function getHttpCacheVisibility(): ?CacheVisibility
    {
        return $this->httpCacheVisibility;
    }

    public function getHttpCacheMaxAge(): ?int
    {
        return $this->httpCacheMaxAge;
    }

    /**
     * @param  string|list<string>  $sources
     */
    public function aiSuggestFrom(
        string|array $sources,
        ?float $minConfidence = null,
        ?int $maxSuggestions = null,
        ?string $instructions = null,
    ): static {
        $rawList = is_string($sources) ? [$sources] : $sources;
        $normalized = [];
        foreach ($rawList as $source) {
            $trimmed = $this->validateSafeFieldPath($source, 'aiSuggestFrom source');
            if (! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        if ($normalized === []) {
            throw new \InvalidArgumentException("Field [{$this->name}] aiSuggestFrom() requires at least one source path.");
        }

        $this->aiSuggestConfig = [
            'sourcePaths' => $normalized,
            'minConfidence' => $minConfidence !== null ? max(0.0, min(1.0, $minConfidence)) : null,
            'maxSuggestions' => $maxSuggestions !== null ? max(1, min(10, $maxSuggestions)) : null,
            'instructions' => $instructions !== null && trim($instructions) !== '' ? trim($instructions) : null,
        ];

        return $this;
    }

    /**
     * @return array{
     *     sourcePaths: list<string>,
     *     minConfidence: float|null,
     *     maxSuggestions: int|null,
     *     instructions: string|null,
     * }|null
     */
    public function getAiSuggestConfig(): ?array
    {
        return $this->aiSuggestConfig;
    }

    public function searchable(bool $searchable = true, int $minChars = 0, int $debounceMs = 250): static
    {
        $this->searchable = $searchable;
        $this->minChars = max(0, $minChars);
        $this->debounceMs = max(0, $debounceMs);

        return $this;
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    public function clearable(bool $clearable = true): static
    {
        $this->clearable = $clearable;

        return $this;
    }

    public function isClearable(): bool
    {
        return $this->clearable;
    }

    public function allowOther(
        bool|string $sentinelOrEnabled = true,
        ?string $label = 'Other',
        ?string $placeholder = 'Please specify...',
        ?string $path = null,
        ?string $inputLabel = null,
        ?int $maxLength = null,
        ?bool $required = null,
        string|int|BackedEnum|null $value = null,
    ): static {
        if ($sentinelOrEnabled === false) {
            $this->allowOther = null;
            $this->companionOther = null;

            return $this;
        }

        $rawSentinel = $value !== null
            ? ($value instanceof BackedEnum ? $value->value : $value)
            : (is_string($sentinelOrEnabled) ? $sentinelOrEnabled : self::DEFAULT_OTHER_SENTINEL);

        if (is_string($rawSentinel)) {
            $rawSentinel = trim($rawSentinel);
            if ($rawSentinel === '') {
                throw new \InvalidArgumentException("Field [{$this->name}] allowOther sentinel must be a non-empty string.");
            }
        }

        $resolvedLabel = $label;
        if (($resolvedLabel === null || trim($resolvedLabel) === '' || $resolvedLabel === 'Other') && $value instanceof BackedEnum) {
            $resolvedLabel = $this->resolveEnumCaseLabel($value);
        }
        $finalLabel = ($resolvedLabel !== null && trim($resolvedLabel) !== '') ? $resolvedLabel : 'Other';
        $inlinePlaceholder = ($placeholder !== null && trim($placeholder) !== '') ? $placeholder : 'Please specify...';

        $this->allowOther = [
            'sentinel' => (string) $rawSentinel,
            'label' => $finalLabel,
            'placeholder' => $inlinePlaceholder,
        ];

        $usesCompanionMode = $path !== null
            || $inputLabel !== null
            || $maxLength !== null
            || $required !== null
            || $value !== null
            || $placeholder === null
            || $this->otherPathOverride !== null
            || $this->otherFieldConfigurator !== null;

        if ($usesCompanionMode) {
            $resolvedPath = $path ?? $this->otherPathOverride ?? $this->defaultOtherPath();
            $validatedPath = $this->validateSafeFieldPath($resolvedPath, 'allowOther path', allowVariable: false, allowRelative: false);

            $configuredMaxLength = $maxLength ?? $this->configuredOtherMaxLength();
            $configuredRequired = $required ?? $this->configuredOtherRequired();

            $this->companionOther = [
                'value' => $rawSentinel,
                'label' => $finalLabel,
                'path' => $validatedPath,
                'inputLabel' => ($inputLabel !== null && trim($inputLabel) !== '') ? $inputLabel : 'Please specify',
                'placeholder' => $placeholder,
                'maxLength' => max(1, $configuredMaxLength),
                'required' => $configuredRequired,
            ];
        } else {
            $this->companionOther = null;
        }

        return $this;
    }

    /**
     * @return array{sentinel: string, label: string, placeholder: string}|null
     */
    public function getAllowOther(): ?array
    {
        return $this->allowOther;
    }

    public function otherPath(string $path): static
    {
        $validated = $this->validateSafeFieldPath($path, 'otherPath', allowVariable: false, allowRelative: false);
        $this->otherPathOverride = $validated;

        if ($this->allowOther !== null) {
            $this->companionOther = [
                'value' => $this->companionOther['value'] ?? $this->allowOther['sentinel'],
                'label' => $this->companionOther['label'] ?? $this->allowOther['label'],
                'path' => $validated,
                'inputLabel' => $this->companionOther['inputLabel'] ?? 'Please specify',
                'placeholder' => $this->companionOther !== null ? $this->companionOther['placeholder'] : $this->allowOther['placeholder'],
                'maxLength' => $this->companionOther['maxLength'] ?? $this->configuredOtherMaxLength(),
                'required' => $this->companionOther['required'] ?? $this->configuredOtherRequired(),
            ];
        }

        return $this;
    }

    /**
     * Customize the companion "Other" TextInput (inherits parent privacy/security defaults unless overridden).
     *
     * @param  Closure(TextInput): (TextInput|void)  $configure
     */
    public function otherField(Closure $configure): static
    {
        $this->otherFieldConfigurator = $configure;

        if ($this->allowOther !== null && $this->companionOther === null) {
            $this->otherPath($this->otherPathOverride ?? $this->defaultOtherPath());
        }

        return $this;
    }

    /**
     * @param  array<string, string>  $messages
     */
    public function otherValidationMessages(array $messages): static
    {
        $this->otherValidationMessages = [
            ...$this->otherValidationMessages,
            ...$messages,
        ];

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getOtherValidationMessages(): array
    {
        return $this->otherValidationMessages;
    }

    public function isCompanionOtherEnabled(): bool
    {
        return $this->companionOther !== null;
    }

    public function getOtherPath(): ?string
    {
        return $this->companionOther['path'] ?? $this->otherPathOverride;
    }

    /**
     * @return array{value: string|int, label: string, path: string, inputLabel: string, placeholder: string|null, maxLength: int, required: bool}|null
     */
    public function getOtherSpec(): ?array
    {
        if ($this->companionOther === null) {
            return null;
        }

        return [
            'value' => $this->companionOther['value'],
            'label' => $this->resolveLocalized($this->companionOther['label']) ?? $this->companionOther['label'],
            'path' => $this->companionOther['path'],
            'inputLabel' => $this->resolveLocalized($this->companionOther['inputLabel']) ?? $this->companionOther['inputLabel'],
            'placeholder' => $this->resolveLocalized($this->companionOther['placeholder']),
            'maxLength' => $this->companionOther['maxLength'],
            'required' => $this->companionOther['required'],
        ];
    }

    public function buildOtherCompanionField(): ?TextInput
    {
        $spec = $this->getOtherSpec();
        if ($spec === null) {
            return null;
        }

        $companion = TextInput::make($spec['path'])
            ->path($spec['path'])
            ->label($spec['inputLabel'])
            ->placeholder($spec['placeholder'])
            ->maxLength($spec['maxLength'])
            ->required($spec['required']);

        if ($this->isEncrypted()) {
            $companion->encrypted(true, $this->shouldEncryptOnModel());
        }
        if ($this->isRedacted()) {
            $companion->redacted(true);
        }
        if ($this->isSensitive()) {
            $companion->sensitive(true);
        }
        if ($this->isExcludedFromDrafts()) {
            $companion->excludeFromDrafts(true);
        }
        if ($this->isExcludedFromAutosave()) {
            $companion->excludeFromAutosave(true);
        }
        if ($this->isExcludedFromSubmissionStore()) {
            $companion->excludeFromSubmissionStore(true);
        }
        if ($this->isNotPii()) {
            $companion->notPii(true);
        } elseif ($this->getPiiCategories() !== []) {
            $companion->pii(...$this->getPiiCategories());
        }

        if ($this->otherFieldConfigurator !== null) {
            $configured = ($this->otherFieldConfigurator)($companion);
            if ($configured instanceof TextInput) {
                return $configured;
            }
        }

        return $companion;
    }

    /**
     * @param  list<string|int>  $values
     */
    public function exclusiveOptions(array $values): static
    {
        $normalized = [];
        foreach ($values as $value) {
            $stringValue = is_int($value) ? (string) $value : trim($value);
            if ($stringValue !== '' && ! in_array($stringValue, $normalized, true)) {
                $normalized[] = $stringValue;
            }
        }

        $this->exclusiveOptions = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExclusiveOptions(): array
    {
        $merged = $this->exclusiveOptions;
        foreach ($this->optionExclusiveValues as $value) {
            if (! in_array($value, $merged, true)) {
                $merged[] = $value;
            }
        }

        return $merged;
    }

    public function capacityPool(string $poolKey): static
    {
        $trimmed = trim($poolKey);
        if ($trimmed === '') {
            throw new \InvalidArgumentException("Field [{$this->name}] capacityPool must be a non-empty string.");
        }

        $this->capacityPoolKey = $trimmed;

        return $this;
    }

    public function getCapacityPoolKey(): ?string
    {
        return $this->capacityPoolKey;
    }

    public function showRemaining(?int $below = 5): static
    {
        $this->showRemainingBelow = $below !== null ? max(0, $below) : null;

        return $this;
    }

    public function getShowRemainingBelow(): ?int
    {
        return $this->showRemainingBelow;
    }

    public function whenFull(FullBehavior|string $behavior, ?int $maxWaitlist = null): static
    {
        $this->whenFullBehavior = is_string($behavior)
            ? FullBehavior::from($behavior)
            : $behavior;
        $this->maxWaitlist = $maxWaitlist !== null ? max(0, $maxWaitlist) : null;

        return $this;
    }

    public function getWhenFullBehavior(): FullBehavior
    {
        return $this->whenFullBehavior;
    }

    public function getMaxWaitlist(): ?int
    {
        return $this->maxWaitlist;
    }

    public function holdOnSelect(int $minutes = 10): static
    {
        $this->holdMinutes = max(1, $minutes);

        return $this;
    }

    public function getHoldMinutes(): ?int
    {
        return $this->holdMinutes;
    }

    public function quantityFrom(string $fieldPath, int $max = 1): static
    {
        $this->quantityFromField = $this->validateSafeFieldPath($fieldPath, 'quantityFrom', allowVariable: false, allowRelative: false);
        $this->quantityMax = max(1, $max);

        return $this;
    }

    /**
     * @return array{field: string, max: int}|null
     */
    public function getQuantityFrom(): ?array
    {
        if ($this->quantityFromField === null) {
            return null;
        }

        return [
            'field' => $this->quantityFromField,
            'max' => $this->quantityMax,
        ];
    }

    /**
     * @param  list<string>  $statuses
     */
    public function releaseOn(array $statuses): static
    {
        $normalized = [];
        foreach ($statuses as $status) {
            $trimmed = strtolower(trim($status));
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->releaseOnStatuses = $normalized;

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getReleaseOn(): ?array
    {
        return $this->releaseOnStatuses;
    }

    /**
     * @param  CapacityProviderContract|class-string<CapacityProviderContract>  $provider
     */
    public function capacityUsing(CapacityProviderContract|string $provider): static
    {
        if (is_string($provider) && (! class_exists($provider) || ! (new \ReflectionClass($provider))->implementsInterface(CapacityProviderContract::class))) {
            throw new \InvalidArgumentException("Capacity provider [{$provider}] must implement CapacityProviderContract.");
        }

        $this->capacityProvider = $provider;

        return $this;
    }

    /**
     * @return CapacityProviderContract|class-string<CapacityProviderContract>|null
     */
    public function getCapacityProvider(): CapacityProviderContract|string|null
    {
        return $this->capacityProvider;
    }

    /**
     * @return array<string, int|null>
     */
    public function getStaticOptionCapacities(): array
    {
        return $this->optionCapacities;
    }

    public function hasCapacity(): bool
    {
        if ($this->capacityProvider !== null || $this->capacityPoolKey !== null) {
            return true;
        }

        foreach ($this->optionCapacities as $capacity) {
            if ($capacity !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Server-only answer keys collected from Option::correct(). NEVER serialize to client!
     *
     * @return list<string|int>
     */
    public function getCorrectOptionValues(): array
    {
        return $this->optionCorrectValues;
    }

    /**
     * @param  list<string|int>  $pin
     */
    public function shuffleOptions(bool $shuffle = true, array $pin = []): static
    {
        $this->shuffleOptions = $shuffle;
        $this->explicitPinnedOptions = $pin;

        return $this;
    }

    public function shouldShuffleOptions(): bool
    {
        return $this->shuffleOptions;
    }

    /**
     * @return list<string|int>
     */
    public function getPinnedOptionValues(): array
    {
        return $this->explicitPinnedOptions;
    }

    /**
     * Compute absolute authored indices that must remain pinned when shuffling options
     * (explicit pins, Option::pinned(), exclusive options, Other sentinel, and N/A).
     *
     * @return list<int>
     */
    public function getAutoPinnedOptionIndices(): array
    {
        $pinnedStrings = [];
        foreach ([...$this->explicitPinnedOptions, ...$this->optionPinnedValues, ...$this->getExclusiveOptions()] as $value) {
            $pinnedStrings[(string) $value] = true;
        }
        if ($this->allowOther !== null) {
            $pinnedStrings[$this->allowOther['sentinel']] = true;
        }
        if ($this->notApplicableValue !== null) {
            $pinnedStrings[$this->notApplicableValue] = true;
        }

        $indices = [];
        foreach ($this->options as $index => $option) {
            if (isset($pinnedStrings[(string) $option->value])) {
                $indices[] = $index;
            }
        }

        return $indices;
    }

    public function reporting(ReportingMeta $meta): static
    {
        $this->reportingMeta = $meta;

        return $this;
    }

    public function getReportingMeta(): ?ReportingMeta
    {
        return $this->reportingMeta;
    }

    public function reverseScored(bool $reverse = true): static
    {
        if ($this->reportingMeta !== null) {
            $this->reportingMeta = $this->reportingMeta->withReverseScored($reverse);
        }

        return $this;
    }

    public function construct(string $construct): static
    {
        if ($this->reportingMeta !== null) {
            $this->reportingMeta = $this->reportingMeta->withConstruct($construct);
        }

        return $this;
    }

    public function withNotApplicable(string $label = 'Not applicable', string $value = 'n/a'): static
    {
        $this->notApplicableValue = $value;
        $this->notApplicableLabel = $label;

        $exists = false;
        foreach ($this->options as $option) {
            if ((string) $option->value === $value) {
                $exists = true;
                break;
            }
        }
        if (! $exists) {
            $this->options[] = OptionItem::make($value, $label);
        }

        if (! in_array($value, $this->optionPinnedValues, true)) {
            $this->optionPinnedValues[] = $value;
        }

        if ($this->reportingMeta !== null) {
            $this->reportingMeta = $this->reportingMeta->withExcluded($value);
        }

        return $this;
    }

    public function getNotApplicableValue(): ?string
    {
        return $this->notApplicableValue;
    }

    public function isQuizGraded(): bool
    {
        if ($this->quizUngraded) {
            return false;
        }

        return $this->hasCorrectAnswer || $this->questionGrader !== null || $this->optionCorrectValues !== [];
    }

    public function shouldValidateStaticOptions(): bool
    {
        return $this->validatesAgainstStaticOptions();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        $schema = parent::toArray($context);
        $exclusive = $this->getExclusiveOptions();
        $otherSpec = $this->getOtherSpec();

        if (
            $this->allowOther === null
            && $exclusive === []
            && $this->reportingMeta === null
            && $this->notApplicableValue === null
            && ! $this->hasCorrectAnswer
            && $this->questionGrader === null
            && ! $this->quizUngraded
            && $this->optionCorrectValues === []
        ) {
            return $schema;
        }

        $props = isset($schema['props']) && is_array($schema['props']) ? $schema['props'] : [];
        if ($this->allowOther !== null) {
            $props['allowOther'] = [
                'sentinel' => $this->allowOther['sentinel'],
                'label' => $this->resolveLocalized($this->allowOther['label']) ?? $this->allowOther['label'],
                'placeholder' => $this->resolveLocalized($this->allowOther['placeholder']) ?? $this->allowOther['placeholder'],
            ];
        }

        if ($exclusive !== []) {
            $props['exclusiveOptions'] = $exclusive;
            $schema['exclusive'] = $exclusive;
        }

        if ($otherSpec !== null) {
            $schema['other'] = $otherSpec;
        }

        if ($this->reportingMeta !== null) {
            $schema['reporting'] = $this->reportingMeta->toArray();
        }

        if ($this->notApplicableValue !== null) {
            $props['notApplicableValue'] = $this->notApplicableValue;
            $props['notApplicableLabel'] = $this->resolveLocalized($this->notApplicableLabel) ?? $this->notApplicableLabel;
        }

        // SECURITY: emit ONLY public non-sensitive quiz descriptor (never correct/penalty/feedback/explanation).
        if ($this->isQuizGraded() || $this->quizUngraded) {
            $showPoints = ($context['quizShowPoints'] ?? true) === true;
            $schema['quiz'] = $this->getPublicQuizSpec($showPoints);
        }

        $schema['props'] = $props;

        return $schema;
    }

    /**
     * @param  OptionProviderContract|class-string<OptionProviderContract>  $provider
     */
    public function remoteOptions(OptionProviderContract|string $provider): static
    {
        if (is_string($provider)) {
            $this->optionProvider = $this->assertOptionProviderClass($provider);

            return $this;
        }

        $this->optionProvider = $provider;

        return $this;
    }

    /**
     * @return OptionProviderContract|class-string<OptionProviderContract>|null
     */
    public function getOptionProvider(): OptionProviderContract|string|null
    {
        return $this->optionProvider;
    }

    public function remoteEndpoint(?string $endpoint): static
    {
        $this->remoteEndpoint = $endpoint;

        return $this;
    }

    /**
     * @param  list<string>|string  $fields
     */
    public function dependsOn(array|string $fields): static
    {
        $list = is_array($fields) ? $fields : [$fields];
        $normalized = [];

        foreach ($list as $field) {
            if ($field !== '' && ! in_array($field, $normalized, true)) {
                $normalized[] = $field;
            }
        }

        $this->dependsOn = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getDependsOn(): array
    {
        return $this->dependsOn;
    }

    public function onDependencyChange(DependencyBehavior|string $behavior): static
    {
        $this->dependencyBehavior = is_string($behavior)
            ? DependencyBehavior::from($behavior)
            : $behavior;

        return $this;
    }

    public function getDependencyBehavior(): DependencyBehavior
    {
        return $this->dependencyBehavior;
    }

    public function paginated(bool $paginated = true, int $perPage = 20): static
    {
        $this->paginated = $paginated;
        $this->perPage = max(1, $perPage);

        return $this;
    }

    public function isPaginated(): bool
    {
        return $this->paginated;
    }

    public function getPerPage(): int
    {
        return $this->perPage;
    }

    public function optionTemplate(OptionTemplate|string $template): static
    {
        $this->optionTemplate = is_string($template)
            ? OptionTemplate::from($template)
            : $template;

        return $this;
    }

    public function getOptionTemplate(): OptionTemplate
    {
        return $this->optionTemplate;
    }

    public function waitingPlaceholder(?string $placeholder): static
    {
        $this->waitingPlaceholder = $placeholder;

        return $this;
    }

    public function getWaitingPlaceholder(): ?string
    {
        return $this->waitingPlaceholder;
    }

    /**
     * @param  list<OptionItem|array<string, mixed>>  $items
     */
    public function hydratedSelected(array $items): static
    {
        $this->hydratedSelected = $this->normalizeOptionItems($items);

        return $this;
    }

    /**
     * @return list<OptionItem>
     */
    public function getHydratedSelected(): array
    {
        return $this->hydratedSelected;
    }

    public function relationship(string $name, string $titleAttribute = 'name'): static
    {
        $this->relationship = $name;
        $this->relationshipTitleAttribute = $titleAttribute;

        return $this;
    }

    public function getRelationship(): ?string
    {
        return $this->relationship;
    }

    public function getRelationshipTitleAttribute(): string
    {
        return $this->relationshipTitleAttribute;
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    public function createOptionForm(
        string $formClass,
        ?string $buttonLabel = null,
        ?string $modalTitle = null,
        ?string $prefillField = null,
        ?string $modalSize = null,
        ?string $modalMode = null,
    ): static {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new \InvalidArgumentException("Create option form [{$formClass}] must be a subclass of AbstractForm.");
        }

        $normalizedModalSize = null;
        if ($modalSize !== null) {
            $candidateSize = strtolower(trim($modalSize));
            if (! in_array($candidateSize, self::ALLOWED_MODAL_SIZES, true)) {
                throw new \InvalidArgumentException("Invalid modal size [{$modalSize}].");
            }
            $normalizedModalSize = $candidateSize;
        }

        $normalizedModalMode = null;
        if ($modalMode !== null) {
            $candidateMode = strtolower(trim($modalMode));
            if (! in_array($candidateMode, self::ALLOWED_MODAL_MODES, true)) {
                throw new \InvalidArgumentException("Invalid modal mode [{$modalMode}].");
            }
            $normalizedModalMode = $candidateMode;
        }

        $normalizedPrefillField = null;
        if ($prefillField !== null) {
            $normalizedPrefillField = $this->validateSafeFieldPath(
                $prefillField,
                'createOptionForm prefillField',
                allowVariable: false,
                allowRelative: false,
            );
        }

        $this->createOptionForm = [
            'formClass' => $formClass,
            'buttonLabel' => $buttonLabel,
            'modalTitle' => $modalTitle,
            'prefillField' => $normalizedPrefillField,
            'modalSize' => $normalizedModalSize,
            'modalMode' => $normalizedModalMode,
        ];

        return $this;
    }

    /**
     * @return array{
     *     formClass: class-string<AbstractForm>,
     *     buttonLabel: ?string,
     *     modalTitle: ?string,
     *     prefillField: ?string,
     *     modalSize: ?string,
     *     modalMode: ?string,
     * }|null
     */
    public function getCreateOptionForm(): ?array
    {
        return $this->createOptionForm;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->notApplicableValue !== null) {
            $naValue = $this->notApplicableValue;
            $min = null;
            $max = null;
            $hasInteger = false;
            $filtered = [];

            foreach ($rules as $rule) {
                if (is_string($rule)) {
                    $normalized = strtolower(trim($rule));
                    if ($normalized === 'integer') {
                        $hasInteger = true;

                        continue;
                    }
                    if (preg_match('/^between:(-?\d+),(-?\d+)\z/', $normalized, $matches) === 1) {
                        $min = (int) $matches[1];
                        $max = (int) $matches[2];

                        continue;
                    }
                }
                $filtered[] = $rule;
            }

            $bounds = $min !== null ? [$min, $max] : null;
            if ($hasInteger || $bounds !== null) {
                $filtered[] = static function (string $attribute, mixed $value, Closure $fail) use ($naValue, $bounds): void {
                    if ($value === null || $value === '' || $value === $naValue) {
                        return;
                    }

                    $num = Values::toNumber($value);
                    if ($num === null || floor($num) !== $num) {
                        $fail("The {$attribute} field must be an integer or {$naValue}.");

                        return;
                    }

                    if ($bounds !== null && ($num < $bounds[0] || $num > $bounds[1])) {
                        $fail("The {$attribute} field must be between {$bounds[0]} and {$bounds[1]}.");
                    }
                };
            }

            $rules = $filtered;
        }

        if ($this->validatesAgainstStaticOptions() && $this->optionProvider === null && $this->options !== []) {
            if ($this->shouldPrependNullable($rules, $state)) {
                array_unshift($rules, 'nullable');
            }

            if ($this->allowOther === null) {
                $values = array_map(
                    static fn (OptionItem $item): string|int => $item->value,
                    $this->options,
                );
                $rules[] = Rule::in($values);
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    public function getRemoteConfig(array $context = []): ?array
    {
        if ($this->optionProvider === null) {
            return null;
        }

        $path = isset($context['path']) && is_string($context['path']) && $context['path'] !== ''
            ? $context['path']
            : $this->getPath();

        $endpoint = $this->resolveRemoteEndpoint($context, $path);
        $hydrated = $this->hydratedSelected;

        if (isset($context['hydratedSelected']) && is_array($context['hydratedSelected'])) {
            $hydrated = $this->normalizeOptionItems($context['hydratedSelected']);
        }

        return [
            'endpoint' => $endpoint,
            'dependsOn' => $this->dependsOn,
            'dependencyBehavior' => $this->dependencyBehavior->value,
            'searchable' => $this->searchable,
            'minChars' => $this->minChars,
            'debounceMs' => $this->debounceMs,
            'paginated' => $this->paginated,
            'perPage' => $this->perPage,
            'optionTemplate' => $this->optionTemplate->value,
            'waitingPlaceholder' => $this->resolveLocalized($this->waitingPlaceholder),
            'hydratedSelected' => array_map(
                static fn (OptionItem $item): array => $item->toArray(),
                $hydrated,
            ),
        ];
    }

    protected function validatesAgainstStaticOptions(): bool
    {
        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function serializeOptions(): array
    {
        return array_map(
            static fn (OptionItem $item): array => $item->toArray(),
            $this->options,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveRemoteEndpoint(array $context, string $path): string
    {
        if ($this->remoteEndpoint !== null && $this->remoteEndpoint !== '') {
            return $this->remoteEndpoint;
        }

        if (isset($context['remoteEndpoint']) && is_string($context['remoteEndpoint']) && $context['remoteEndpoint'] !== '') {
            return $context['remoteEndpoint'];
        }

        if (isset($context['formId']) && is_string($context['formId']) && $context['formId'] !== '') {
            $prefix = isset($context['routePrefix']) && is_string($context['routePrefix']) && $context['routePrefix'] !== ''
                ? trim($context['routePrefix'], '/')
                : '_form-builder';

            return "/{$prefix}/{$context['formId']}/fields/{$path}/options";
        }

        return '';
    }

    /**
     * @return class-string<OptionProviderContract>
     */
    private function assertOptionProviderClass(string $provider): string
    {
        if (! is_a($provider, OptionProviderContract::class, true)) {
            throw new \InvalidArgumentException("Option provider [{$provider}] must implement OptionProviderContract.");
        }

        return $provider;
    }

    /**
     * @return list<OptionItem>
     */
    private function normalizeEnumOptions(string $enumClass): array
    {
        if (! enum_exists($enumClass) || ! is_subclass_of($enumClass, BackedEnum::class)) {
            throw new \InvalidArgumentException("Option enum [{$enumClass}] must be a BackedEnum class.");
        }

        // Preserve Wave 4A non-strict color compatibility (e.g. Tailwind palette tokens) via EnumOptionResolver.
        return EnumOptionResolver::resolveAll($enumClass, validateColor: false);
    }

    private function resolveEnumCaseLabel(BackedEnum $case): string
    {
        return $case instanceof HasLabel
            ? $case->getLabel()
            : (method_exists($case, 'label')
                ? (string) $case->label()
                : Str::headline($case->name));
    }

    private function defaultOtherPath(): string
    {
        $suffix = '_other';
        if (function_exists('config')) {
            $configured = config('form-builder.choice.other.path_suffix', '_other');
            if (is_string($configured) && trim($configured) !== '') {
                $suffix = trim($configured);
            }
        }

        return $this->getPath().$suffix;
    }

    private function configuredOtherMaxLength(): int
    {
        if (function_exists('config')) {
            $configured = config('form-builder.choice.other.max_length', 255);
            if (is_int($configured) && $configured >= 1) {
                return $configured;
            }
        }

        return 255;
    }

    private function configuredOtherRequired(): bool
    {
        if (function_exists('config')) {
            return config('form-builder.choice.other.required', true) === true;
        }

        return true;
    }

    /**
     * @param  array<int|string, mixed>  $raw
     * @return list<OptionItem>
     */
    private function normalizeOptionItems(array $raw, bool $captureMetadata = false): array
    {
        $items = [];
        $isList = array_is_list($raw);

        foreach ($raw as $key => $entry) {
            if ($entry instanceof Option) {
                $items[] = $entry->toOptionItem();

                if ($captureMetadata) {
                    $optionValue = $entry->getValue();
                    $valueKey = (string) $optionValue;

                    if ($entry->hasExplicitCapacity()) {
                        $this->optionCapacities[$valueKey] = $entry->getCapacity();
                    }
                    if ($entry->isCorrect() && ! in_array($optionValue, $this->optionCorrectValues, true)) {
                        $this->optionCorrectValues[] = $optionValue;
                    }
                    if ($entry->isPinned() && ! in_array($optionValue, $this->optionPinnedValues, true)) {
                        $this->optionPinnedValues[] = $optionValue;
                    }
                    if ($entry->isExclusive() && ! in_array($valueKey, $this->optionExclusiveValues, true)) {
                        $this->optionExclusiveValues[] = $valueKey;
                    }
                }

                continue;
            }

            if ($entry instanceof OptionItem) {
                $items[] = $entry;

                continue;
            }

            if (is_array($entry) && array_key_exists('value', $entry) && array_key_exists('label', $entry)) {
                $value = $entry['value'];
                $label = $entry['label'];

                if (! is_string($value) && ! is_int($value)) {
                    throw new \InvalidArgumentException('OptionItem value must be a string or integer.');
                }

                $description = isset($entry['description']) && is_string($entry['description'])
                    ? $entry['description']
                    : null;
                $group = isset($entry['group']) && is_string($entry['group'])
                    ? $entry['group']
                    : null;
                $disabled = (bool) ($entry['disabled'] ?? false);
                /** @var array<string, mixed> $meta */
                $meta = isset($entry['meta']) && is_array($entry['meta'])
                    ? $entry['meta']
                    : [];
                $icon = isset($entry['icon']) && is_string($entry['icon'])
                    ? $entry['icon']
                    : null;
                $color = isset($entry['color']) && is_string($entry['color'])
                    ? $entry['color']
                    : null;

                $items[] = new OptionItem(
                    value: $value,
                    label: is_string($label) ? $label : (is_scalar($label) ? (string) $label : ''),
                    description: $description,
                    group: $group,
                    disabled: $disabled,
                    meta: $meta,
                    icon: $icon,
                    color: $color,
                );

                continue;
            }

            if ($isList && (is_string($entry) || is_int($entry))) {
                $items[] = new OptionItem(value: $entry, label: (string) $entry);

                continue;
            }

            $items[] = new OptionItem(
                value: $key,
                label: is_string($entry) ? $entry : (is_scalar($entry) ? (string) $entry : ''),
            );
        }

        return $items;
    }
}
