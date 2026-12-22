<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

use Eidos\Forms\Enums\SoftValidationMode;
use InvalidArgumentException;

final readonly class FieldModerationConfig
{
    /**
     * @param  list<ModerationCategory>  $categories
     * @param  array<string, ModerationAction>  $categoryActions
     * @param  list<string>  $using
     * @param  array<string, string>  $messages
     */
    public function __construct(
        public array $categories = [ModerationCategory::Profanity, ModerationCategory::Pii],
        public ModerationAction $defaultAction = ModerationAction::Warn,
        public array $categoryActions = [],
        public float $threshold = 0.7,
        public array $using = ['wordlist'],
        public bool $live = false,
        public bool $liveRemote = false,
        public bool $allowRemote = false,
        public array $messages = [],
        public SoftValidationMode $warnMode = SoftValidationMode::Informational,
        public bool $disabled = false,
        public bool $explicit = false,
    ) {
        if (! is_finite($this->threshold) || $this->threshold < 0.0 || $this->threshold > 1.0) {
            throw new InvalidArgumentException('Moderation threshold must be a finite number between 0.0 and 1.0.');
        }
    }

    public function actionFor(ModerationCategory $category): ModerationAction
    {
        return $this->categoryActions[$category->value] ?? $this->defaultAction;
    }

    public function messageFor(ModerationCategory $category): ?string
    {
        $message = $this->messages[$category->value] ?? null;

        return $message !== null && trim($message) !== '' ? $message : null;
    }

    /**
     * @return array{live: bool}
     */
    public function toSchemaArray(): array
    {
        return [
            'live' => $this->live,
        ];
    }

    /**
     * @param  list<ModerationCategory|string>  $categories
     * @return list<ModerationCategory>
     */
    public static function normalizeCategories(array $categories): array
    {
        $normalized = [];
        $seen = [];

        foreach ($categories as $category) {
            $enum = $category instanceof ModerationCategory
                ? $category
                : ModerationCategory::from($category);

            if (isset($seen[$enum->value])) {
                continue;
            }

            $seen[$enum->value] = true;
            $normalized[] = $enum;
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $using
     * @return list<string>
     */
    public static function normalizeDrivers(array $using): array
    {
        $normalized = [];
        $seen = [];

        foreach ($using as $driver) {
            $trimmed = strtolower(trim($driver));
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $normalized[] = $trimmed;
        }

        return $normalized;
    }

    /**
     * Build a config instance from form-level defaults and optional field overrides.
     *
     * @param  array<string, mixed>  $defaults
     */
    public static function fromDefaults(array $defaults, ?self $override = null): ?self
    {
        if ($override !== null && $override->disabled) {
            return null;
        }

        if ($override !== null && $override->explicit) {
            return $override;
        }

        $scope = $defaults['scope'] ?? null;
        $isAllFreeText = $scope === ModerationScope::AllFreeText
            || $scope === ModerationScope::AllFreeText->value;

        if (! $isAllFreeText && $override === null) {
            return null;
        }

        $rawCategories = $defaults['categories'] ?? [ModerationCategory::Profanity, ModerationCategory::Pii];
        $categories = is_array($rawCategories)
            ? self::normalizeCategories(self::filterCategoryInputs($rawCategories))
            : [ModerationCategory::Profanity, ModerationCategory::Pii];

        $rawAction = $defaults['action'] ?? ModerationAction::Warn;
        $defaultAction = self::parseAction($rawAction) ?? ModerationAction::Warn;

        $categoryActions = [];
        $rawCategoryActions = $defaults['category_actions'] ?? $defaults['actions'] ?? [];
        if (is_array($rawCategoryActions)) {
            foreach ($rawCategoryActions as $catKey => $catAction) {
                $parsedCat = is_string($catKey) ? ModerationCategory::tryFrom($catKey) : null;
                $parsedAct = self::parseAction($catAction);
                if ($parsedCat !== null && $parsedAct !== null) {
                    $categoryActions[$parsedCat->value] = $parsedAct;
                }
            }
        }

        $rawThreshold = $defaults['threshold'] ?? 0.7;
        $threshold = (is_int($rawThreshold) || is_float($rawThreshold)) && is_finite((float) $rawThreshold)
            ? max(0.0, min(1.0, (float) $rawThreshold))
            : 0.7;

        $rawUsing = $defaults['using'] ?? ['wordlist'];
        $using = is_array($rawUsing)
            ? self::normalizeDrivers(self::filterStringList($rawUsing))
            : ['wordlist'];

        $live = ($defaults['live'] ?? false) === true;
        $liveRemote = ($defaults['live_remote'] ?? $defaults['liveRemote'] ?? false) === true;
        $allowRemote = ($defaults['allow_remote'] ?? $defaults['allowRemote'] ?? false) === true;

        $messages = [];
        $rawMessages = $defaults['messages'] ?? [];
        if (is_array($rawMessages)) {
            foreach ($rawMessages as $key => $message) {
                if (is_string($key) && is_string($message) && trim($message) !== '') {
                    $messages[$key] = $message;
                }
            }
        }

        $warnMode = self::parseWarnMode($defaults['warn_mode'] ?? $defaults['warnMode'] ?? null)
            ?? SoftValidationMode::Informational;

        if ($override !== null) {
            return new self(
                categories: $categories,
                defaultAction: $defaultAction,
                categoryActions: [...$categoryActions, ...$override->categoryActions],
                threshold: $threshold,
                using: $using,
                live: $override->live || $live,
                liveRemote: $override->liveRemote || $liveRemote,
                allowRemote: $override->allowRemote || $allowRemote,
                messages: [...$messages, ...$override->messages],
                warnMode: $override->warnMode,
                disabled: false,
                explicit: false,
            );
        }

        return new self(
            categories: $categories,
            defaultAction: $defaultAction,
            categoryActions: $categoryActions,
            threshold: $threshold,
            using: $using,
            live: $live,
            liveRemote: $liveRemote,
            allowRemote: $allowRemote,
            messages: $messages,
            warnMode: $warnMode,
            disabled: false,
            explicit: false,
        );
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<ModerationCategory|string>
     */
    private static function filterCategoryInputs(array $values): array
    {
        $items = [];
        foreach ($values as $value) {
            if ($value instanceof ModerationCategory || is_string($value)) {
                $items[] = $value;
            }
        }

        return $items;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function filterStringList(array $values): array
    {
        $items = [];
        foreach ($values as $value) {
            if (is_string($value)) {
                $items[] = $value;
            }
        }

        return $items;
    }

    private static function parseAction(mixed $value): ?ModerationAction
    {
        if ($value instanceof ModerationAction) {
            return $value;
        }

        return is_string($value) ? ModerationAction::tryFrom($value) : null;
    }

    private static function parseWarnMode(mixed $value): ?SoftValidationMode
    {
        if ($value instanceof SoftValidationMode) {
            return $value;
        }

        return is_string($value) ? SoftValidationMode::tryFrom($value) : null;
    }
}
