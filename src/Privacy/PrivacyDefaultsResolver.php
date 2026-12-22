<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

use Closure;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Eidos\Forms\Privacy\Masking\RevealReason;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;

final class PrivacyDefaultsResolver
{
    private readonly Container $container;

    /** @var (Closure(FieldContract, Sensitivity, list<PiiCategoryContract>): array<string, mixed>)|null */
    private ?Closure $customResolver = null;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * @param  (Closure(FieldContract, Sensitivity, list<PiiCategoryContract>): array<string, mixed>)|null  $callback
     */
    public function resolveDefaultsUsing(?Closure $callback): void
    {
        $this->customResolver = $callback;
    }

    /**
     * Resolve effective privacy attributes for a field.
     *
     * Precedence (highest first):
     * 1. Explicit field call (regardless of fluent call order)
     * 2. Custom `Privacy::resolveDefaultsUsing()` override
     * 3. Form-level `$config->privacyDefaults([...])`
     * 4. `form-builder.privacy.pii.categories.{key}`
     * 5. `form-builder.privacy.pii.defaults.{sensitivity}`
     * 6. Package defaults
     *
     * @param  array<string, mixed>  $formDefaults
     * @param  list<PiiCategoryContract>  $inheritedCategories
     * @return array{
     *     categories: list<PiiCategoryContract>,
     *     sensitivity: Sensitivity|null,
     *     encrypted: bool,
     *     redacted: bool,
     *     sensitive: bool,
     *     excludeFromAutosave: bool,
     *     excludeFromDrafts: bool,
     *     excludeFromPartialCapture: bool,
     *     excludeFromTelemetryValues: bool,
     *     excludeFromTelemetryTiming: bool,
     *     destinations: bool,
     *     masked: MaskStrategy|null,
     *     revealable: bool,
     *     revealAbility: string|null,
     *     revealReason: RevealReason,
     *     remaskAfter: int,
     *     retention: RetentionPolicy|null,
     *     offlineAllowed: bool,
     * }
     */
    public function resolve(
        FieldContract $field,
        array $formDefaults = [],
        array $inheritedCategories = [],
    ): array {
        $isAbstractField = $field instanceof AbstractField;
        $notPii = $isAbstractField && $field->isNotPii();

        $categories = [];
        if (! $notPii) {
            $ownCategories = $isAbstractField ? $field->getPiiCategories() : [];
            $categories = $ownCategories !== [] ? $ownCategories : $inheritedCategories;
        }

        $sensitivity = null;
        if ($categories !== []) {
            $sensitivities = array_map(
                static fn (PiiCategoryContract $cat): Sensitivity => $cat->sensitivity(),
                $categories,
            );
            $sensitivity = Sensitivity::highest(...$sensitivities);
        }

        $defaultAbility = $this->readStringConfig('form-builder.privacy.masking.default_ability', 'form-builder.reveal');
        $defaultRemask = max(1, $this->readIntConfig('form-builder.privacy.masking.default_remask_seconds', 30));

        $base = $this->packageDefaults($sensitivity, $field instanceof FileUpload, $defaultAbility, $defaultRemask);

        if ($sensitivity !== null) {
            $configSensitivityDefaults = $this->readArrayConfig("form-builder.privacy.pii.defaults.{$sensitivity->value}");
            $base = $this->mergeLayer($base, $configSensitivityDefaults);

            foreach ($categories as $category) {
                $catDefaults = $this->readArrayConfig("form-builder.privacy.pii.categories.{$category->key()}");
                if ($catDefaults !== []) {
                    $base = $this->mergeLayer($base, $catDefaults);
                }

                $catRetention = $this->readArrayConfig("form-builder.privacy.retention.categories.{$category->key()}");
                if ($catRetention !== [] && $base['retention'] === null) {
                    $base['retention'] = RetentionPolicy::fromConfigArray($catRetention);
                }
            }
        }

        if ($formDefaults !== []) {
            $base = $this->mergeLayer($base, $formDefaults);
        }

        if ($sensitivity !== null && $this->customResolver !== null) {
            $customOverrides = ($this->customResolver)($field, $sensitivity, $categories);
            if ($customOverrides !== []) {
                $base = $this->mergeLayer($base, $customOverrides);
            }
        }

        // Layer 1: explicit field settings always beat derived defaults regardless of call order.
        $masked = $base['masked'];
        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('masked')) {
            if ($field->isMaskingExplicitlyDisabled()) {
                $masked = null;
            } else {
                $masked = $field->getMaskStrategy() ?? $masked ?? ($field instanceof FileUpload ? MaskStrategy::full() : MaskStrategy::last(4));
            }
        }

        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('encrypted')) {
            $encrypted = $field->isEncrypted();
        } else {
            $encrypted = $field->isEncrypted() || $base['encrypted'];
        }

        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('redacted')) {
            $redacted = $field->isRedacted();
        } else {
            $redacted = $field->isRedacted() || $base['redacted'] || $masked !== null;
        }

        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('sensitive')) {
            $sensitive = $field->isSensitive();
        } else {
            $sensitive = $field->isSensitive() || $base['sensitive'];
        }

        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('excludeFromAutosave')) {
            $excludeFromAutosave = $field->isExcludedFromAutosave();
        } else {
            $excludeFromAutosave = $field->isExcludedFromAutosave() || ! $base['client_autosave'] || $masked !== null;
        }

        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('excludeFromDrafts')) {
            $excludeFromDrafts = $field->isExcludedFromDrafts();
        } else {
            $excludeFromDrafts = $field->isExcludedFromDrafts() || $masked !== null;
        }

        $destinations = $base['destinations'];
        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('destinations')) {
            $destinations = ! $field->isExcludedFromDestinations();
        }

        $revealable = $masked !== null ? $base['revealable'] : false;
        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('revealable')) {
            $revealable = $field->isRevealable() === true;
        }

        $revealAbility = $base['revealAbility'];
        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('revealAbility')) {
            $revealAbility = $field->getRevealAbility();
        }

        $revealReason = $base['revealReason'];
        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('revealReason')) {
            $revealReason = $field->getRevealReason() ?? $revealReason;
        }

        $remaskAfter = $base['remaskAfter'];
        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('remaskAfter')) {
            $remaskAfter = $field->getRevealRemaskAfter() ?? $remaskAfter;
        }

        $retention = $base['retention'];
        if ($isAbstractField && $field->hasExplicitPrivacyAttribute('retention')) {
            $retention = $field->getRetentionPolicy();
        }

        return [
            'categories' => $categories,
            'sensitivity' => $sensitivity,
            'encrypted' => $encrypted,
            'redacted' => $redacted,
            'sensitive' => $sensitive,
            'excludeFromAutosave' => $excludeFromAutosave,
            'excludeFromDrafts' => $excludeFromDrafts,
            'excludeFromPartialCapture' => $sensitivity !== null,
            'excludeFromTelemetryValues' => $sensitivity !== null,
            'excludeFromTelemetryTiming' => $sensitivity === Sensitivity::Special,
            'destinations' => $destinations,
            'masked' => $masked,
            'revealable' => $revealable,
            'revealAbility' => $revealAbility,
            'revealReason' => $revealReason,
            'remaskAfter' => $remaskAfter,
            'retention' => $retention,
            'offlineAllowed' => $sensitivity === null || $sensitivity === Sensitivity::Standard,
        ];
    }

    /**
     * @return array{
     *     encrypted: bool,
     *     redacted: bool,
     *     sensitive: bool,
     *     client_autosave: bool,
     *     destinations: bool,
     *     masked: MaskStrategy|null,
     *     revealable: bool,
     *     revealAbility: string|null,
     *     revealReason: RevealReason,
     *     remaskAfter: int,
     *     retention: RetentionPolicy|null,
     * }
     */
    private function packageDefaults(
        ?Sensitivity $sensitivity,
        bool $isFile,
        string $defaultAbility,
        int $defaultRemask,
    ): array {
        return match ($sensitivity) {
            Sensitivity::Standard => [
                'encrypted' => false,
                'redacted' => true,
                'sensitive' => false,
                'client_autosave' => true,
                'destinations' => true,
                'masked' => null,
                'revealable' => false,
                'revealAbility' => $defaultAbility,
                'revealReason' => RevealReason::None,
                'remaskAfter' => $defaultRemask,
                'retention' => null,
            ],
            Sensitivity::Sensitive => [
                'encrypted' => true,
                'redacted' => true,
                'sensitive' => true,
                'client_autosave' => false,
                'destinations' => false,
                'masked' => $isFile ? MaskStrategy::full() : MaskStrategy::last(4),
                'revealable' => true,
                'revealAbility' => $defaultAbility,
                'revealReason' => RevealReason::Optional,
                'remaskAfter' => $defaultRemask,
                'retention' => null,
            ],
            Sensitivity::Special => [
                'encrypted' => true,
                'redacted' => true,
                'sensitive' => true,
                'client_autosave' => false,
                'destinations' => false,
                'masked' => MaskStrategy::full(),
                'revealable' => true,
                'revealAbility' => $defaultAbility,
                'revealReason' => RevealReason::Required,
                'remaskAfter' => $defaultRemask,
                'retention' => null,
            ],
            null => [
                'encrypted' => false,
                'redacted' => false,
                'sensitive' => false,
                'client_autosave' => true,
                'destinations' => true,
                'masked' => null,
                'revealable' => false,
                'revealAbility' => null,
                'revealReason' => RevealReason::None,
                'remaskAfter' => $defaultRemask,
                'retention' => null,
            ],
        };
    }

    /**
     * @param  array{
     *     encrypted: bool,
     *     redacted: bool,
     *     sensitive: bool,
     *     client_autosave: bool,
     *     destinations: bool,
     *     masked: MaskStrategy|null,
     *     revealable: bool,
     *     revealAbility: string|null,
     *     revealReason: RevealReason,
     *     remaskAfter: int,
     *     retention: RetentionPolicy|null,
     * }  $base
     * @param  array<string, mixed>  $overrides
     * @return array{
     *     encrypted: bool,
     *     redacted: bool,
     *     sensitive: bool,
     *     client_autosave: bool,
     *     destinations: bool,
     *     masked: MaskStrategy|null,
     *     revealable: bool,
     *     revealAbility: string|null,
     *     revealReason: RevealReason,
     *     remaskAfter: int,
     *     retention: RetentionPolicy|null,
     * }
     */
    private function mergeLayer(array $base, array $overrides): array
    {
        if (array_key_exists('encrypted', $overrides) && is_bool($overrides['encrypted'])) {
            $base['encrypted'] = $overrides['encrypted'];
        }
        if (array_key_exists('redacted', $overrides) && is_bool($overrides['redacted'])) {
            $base['redacted'] = $overrides['redacted'];
        }
        if (array_key_exists('sensitive', $overrides) && is_bool($overrides['sensitive'])) {
            $base['sensitive'] = $overrides['sensitive'];
        }
        if (array_key_exists('client_autosave', $overrides) && is_bool($overrides['client_autosave'])) {
            $base['client_autosave'] = $overrides['client_autosave'];
        }
        if (array_key_exists('destinations', $overrides) && is_bool($overrides['destinations'])) {
            $base['destinations'] = $overrides['destinations'];
        }
        if (array_key_exists('masked', $overrides)) {
            $rawMasked = $overrides['masked'];
            if ($rawMasked === null || $rawMasked === false) {
                $base['masked'] = null;
            } elseif ($rawMasked instanceof MaskStrategy) {
                $base['masked'] = $rawMasked;
            } elseif (is_string($rawMasked) && $rawMasked !== '') {
                $base['masked'] = MaskStrategy::fromString($rawMasked);
            }
        }
        if (array_key_exists('revealable', $overrides) && is_bool($overrides['revealable'])) {
            $base['revealable'] = $overrides['revealable'];
        }
        if (array_key_exists('reveal_ability', $overrides)) {
            $rawAbility = $overrides['reveal_ability'];
            $base['revealAbility'] = is_string($rawAbility) && trim($rawAbility) !== '' ? trim($rawAbility) : null;
        }
        if (array_key_exists('reveal_reason', $overrides)) {
            $rawReason = $overrides['reveal_reason'];
            if ($rawReason instanceof RevealReason) {
                $base['revealReason'] = $rawReason;
            } elseif (is_string($rawReason)) {
                $parsed = RevealReason::tryFrom($rawReason);
                if ($parsed !== null) {
                    $base['revealReason'] = $parsed;
                }
            }
        }
        if (array_key_exists('remask_after', $overrides) && is_int($overrides['remask_after'])) {
            $base['remaskAfter'] = max(1, $overrides['remask_after']);
        }
        if (array_key_exists('retention', $overrides)) {
            $rawRetention = $overrides['retention'];
            if ($rawRetention === null || $rawRetention instanceof RetentionPolicy) {
                $base['retention'] = $rawRetention;
            } elseif (is_array($rawRetention)) {
                /** @var array<string, mixed> $rawRetention */
                $base['retention'] = RetentionPolicy::fromConfigArray($rawRetention);
            }
        }

        return $base;
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function readIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    /**
     * @return array<string, mixed>
     */
    private function readArrayConfig(string $key): array
    {
        if (! $this->container->bound('config')) {
            return [];
        }

        $value = $this->container->make('config')->get($key);
        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}
