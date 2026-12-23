<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Eidos\Forms\Privacy\Masking\RevealReason;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\Sensitivity;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Illuminate\Container\Container as IlluminateContainer;
use InvalidArgumentException;

trait HasPrivacy
{
    /** @var list<PiiCategoryContract> */
    protected array $piiCategories = [];

    protected bool $notPii = false;

    protected bool $isSubjectIdentifier = false;

    protected ?string $subjectIdentifierType = null;

    protected ?RetentionPolicy $retentionPolicy = null;

    protected ?MaskStrategy $maskStrategy = null;

    protected ?bool $maskingEnabled = null;

    protected ?bool $revealable = null;

    protected ?string $revealAbility = null;

    protected ?RevealReason $revealReason = null;

    protected ?int $revealRemaskAfter = null;

    protected ?bool $excludedFromDestinations = null;

    protected bool $includeSensitiveInDestinations = false;

    /** @var array<string, bool> */
    protected array $explicitPrivacyAttributes = [];

    public function pii(PiiCategoryContract|string ...$categories): static
    {
        if ($categories === []) {
            throw new InvalidArgumentException('At least one PII category must be provided to pii().');
        }

        $resolved = [];
        foreach ($categories as $category) {
            $instance = $category instanceof PiiCategoryContract
                ? $category
                : $this->resolvePiiCategoryFromString($category);

            if (! $this->containsPiiCategory($resolved, $instance)) {
                $resolved[] = $instance;
            }
        }

        $this->piiCategories = $resolved;
        $this->notPii = false;

        return $this;
    }

    public function notPii(bool $notPii = true): static
    {
        $this->notPii = $notPii;
        if ($notPii) {
            $this->piiCategories = [];
            $this->isSubjectIdentifier = false;
            $this->subjectIdentifierType = null;
        }

        return $this;
    }

    public function isNotPii(): bool
    {
        return $this->notPii;
    }

    public function hasPii(): bool
    {
        return $this->piiCategories !== [];
    }

    public function getPiiCategory(): ?PiiCategoryContract
    {
        return $this->piiCategories[0] ?? null;
    }

    /**
     * @return list<PiiCategoryContract>
     */
    public function getPiiCategories(): array
    {
        return $this->piiCategories;
    }

    public function getSensitivity(): ?Sensitivity
    {
        if ($this->piiCategories === []) {
            return null;
        }

        $sensitivities = array_map(
            static fn (PiiCategoryContract $category): Sensitivity => $category->sensitivity(),
            $this->piiCategories,
        );

        return Sensitivity::highest(...$sensitivities);
    }

    public function subjectIdentifier(SubjectIdentifierType|bool|string|null $type = true): static
    {
        $this->explicitPrivacyAttributes['subjectIdentifier'] = true;

        if ($type === false) {
            $this->isSubjectIdentifier = false;
            $this->subjectIdentifierType = null;

            return $this;
        }

        $this->isSubjectIdentifier = true;

        if ($type === true || $type === null) {
            $this->subjectIdentifierType = null;

            return $this;
        }

        if ($type instanceof SubjectIdentifierType) {
            $this->subjectIdentifierType = $type->value;

            return $this;
        }

        $trimmed = trim($type);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Subject identifier type must not be empty.');
        }

        $this->subjectIdentifierType = strtolower($trimmed);

        return $this;
    }

    public function isSubjectIdentifier(): bool
    {
        return $this->isSubjectIdentifier;
    }

    public function getSubjectIdentifierType(): ?string
    {
        if (! $this->isSubjectIdentifier) {
            return null;
        }

        if ($this->subjectIdentifierType !== null) {
            return $this->subjectIdentifierType;
        }

        foreach ($this->piiCategories as $category) {
            $inferred = SubjectIdentifierType::inferFromCategory($category);
            if ($inferred !== null) {
                return $inferred->value;
            }
        }

        return null;
    }

    public function retention(?RetentionPolicy $policy): static
    {
        $this->retentionPolicy = $policy;
        $this->explicitPrivacyAttributes['retention'] = true;

        return $this;
    }

    public function getRetentionPolicy(): ?RetentionPolicy
    {
        return $this->retentionPolicy;
    }

    public function masked(MaskStrategy|string|bool|null $strategy = true): static
    {
        $this->explicitPrivacyAttributes['masked'] = true;

        if ($strategy === false || $strategy === null) {
            $this->maskingEnabled = false;
            $this->maskStrategy = null;

            return $this;
        }

        $this->maskingEnabled = true;

        if ($strategy === true) {
            $this->maskStrategy = null;

            return $this;
        }

        $this->maskStrategy = $strategy instanceof MaskStrategy
            ? $strategy
            : MaskStrategy::fromString($strategy);

        return $this;
    }

    public function isMaskingExplicitlyDisabled(): bool
    {
        return $this->maskingEnabled === false;
    }

    public function isMasked(): bool
    {
        return $this->maskingEnabled === true;
    }

    public function getMaskStrategy(): ?MaskStrategy
    {
        return $this->maskStrategy;
    }

    public function revealable(
        bool|string|null $ability = null,
        RevealReason|string|null $reason = null,
        ?int $remaskAfter = null,
    ): static {
        $this->explicitPrivacyAttributes['revealable'] = true;

        if ($ability === false) {
            $this->revealable = false;
            $this->revealAbility = null;

            return $this;
        }

        $this->revealable = true;

        if (is_string($ability)) {
            $trimmed = trim($ability);
            $this->revealAbility = $trimmed !== '' ? $trimmed : null;
            $this->explicitPrivacyAttributes['revealAbility'] = true;
        }

        if ($reason !== null) {
            $this->revealReason = $reason instanceof RevealReason
                ? $reason
                : RevealReason::from($reason);
            $this->explicitPrivacyAttributes['revealReason'] = true;
        }

        if ($remaskAfter !== null) {
            $this->revealRemaskAfter = max(1, $remaskAfter);
            $this->explicitPrivacyAttributes['remaskAfter'] = true;
        }

        return $this;
    }

    public function isRevealable(): ?bool
    {
        return $this->revealable;
    }

    public function getRevealAbility(): ?string
    {
        return $this->revealAbility;
    }

    public function getRevealReason(): ?RevealReason
    {
        return $this->revealReason;
    }

    public function getRevealRemaskAfter(): ?int
    {
        return $this->revealRemaskAfter;
    }

    public function excludeFromDestinations(bool $exclude = true): static
    {
        $this->excludedFromDestinations = $exclude;
        $this->explicitPrivacyAttributes['destinations'] = true;

        return $this;
    }

    public function isExcludedFromDestinations(): bool
    {
        return $this->excludedFromDestinations === true;
    }

    public function getExcludedFromDestinationsOverride(): ?bool
    {
        return $this->excludedFromDestinations;
    }

    public function includeSensitiveInDestinations(bool $include = true): static
    {
        $this->includeSensitiveInDestinations = $include;
        if ($include) {
            $this->excludedFromDestinations = false;
            $this->explicitPrivacyAttributes['destinations'] = true;
        }

        return $this;
    }

    public function includesSensitiveInDestinations(): bool
    {
        return $this->includeSensitiveInDestinations;
    }

    public function markExplicitPrivacyAttribute(string $attribute): static
    {
        $this->explicitPrivacyAttributes[$attribute] = true;

        return $this;
    }

    public function hasExplicitPrivacyAttribute(string $attribute): bool
    {
        return $this->explicitPrivacyAttributes[$attribute] ?? false;
    }

    /**
     * @return list<string>
     */
    public function getExplicitPrivacyAttributes(): array
    {
        return array_keys($this->explicitPrivacyAttributes);
    }

    /**
     * @param  list<PiiCategoryContract>  $existing
     */
    private function containsPiiCategory(array $existing, PiiCategoryContract $candidate): bool
    {
        foreach ($existing as $item) {
            if ($item->key() === $candidate->key()) {
                return true;
            }
        }

        return false;
    }

    private function resolvePiiCategoryFromString(string $key): PiiCategoryContract
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound(PrivacyManager::class)) {
            return $container->make(PrivacyManager::class)->resolveCategory($key);
        }

        return PiiCategory::from($key);
    }
}
