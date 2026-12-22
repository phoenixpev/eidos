<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Moderation\FieldModerationConfig;
use Eidos\Forms\Moderation\ModerationAction;
use Eidos\Forms\Moderation\ModerationCategory;

trait HasModeration
{
    protected ?FieldModerationConfig $moderationConfig = null;

    protected bool $moderationDisabled = false;

    /**
     * @param  list<ModerationCategory|string>  $categories
     * @param  list<string>|null  $using
     */
    public function moderate(
        array $categories = [ModerationCategory::Profanity, ModerationCategory::Pii],
        ModerationAction|string $action = ModerationAction::Warn,
        ?float $threshold = null,
        ?array $using = null,
        bool $live = false,
    ): static {
        $existing = $this->moderationConfig;
        $resolvedAction = $action instanceof ModerationAction ? $action : ModerationAction::from($action);
        $resolvedCategories = FieldModerationConfig::normalizeCategories($categories);
        $resolvedUsing = $using !== null
            ? FieldModerationConfig::normalizeDrivers($using)
            : ($existing?->using ?? ['wordlist']);
        $resolvedThreshold = $threshold ?? ($existing?->threshold ?? 0.7);

        $this->moderationDisabled = false;
        $this->moderationConfig = new FieldModerationConfig(
            categories: $resolvedCategories,
            defaultAction: $resolvedAction,
            categoryActions: $existing?->categoryActions ?? [],
            threshold: $resolvedThreshold,
            using: $resolvedUsing,
            live: $live,
            liveRemote: $existing?->liveRemote ?? false,
            allowRemote: $existing?->allowRemote ?? false,
            messages: $existing?->messages ?? [],
            warnMode: $existing?->warnMode ?? SoftValidationMode::Informational,
            disabled: false,
            explicit: true,
        );

        return $this;
    }

    public function withoutModeration(bool $without = true): static
    {
        $this->moderationDisabled = $without;

        if ($without) {
            $this->moderationConfig = new FieldModerationConfig(disabled: true);
        } elseif ($this->moderationConfig !== null && $this->moderationConfig->disabled) {
            $this->moderationConfig = null;
        }

        return $this;
    }

    public function moderateAction(ModerationCategory|string $category, ModerationAction|string $action): static
    {
        $resolvedCategory = $category instanceof ModerationCategory ? $category : ModerationCategory::from($category);
        $resolvedAction = $action instanceof ModerationAction ? $action : ModerationAction::from($action);
        $base = $this->moderationConfig ?? new FieldModerationConfig;
        $actions = $base->categoryActions;
        $actions[$resolvedCategory->value] = $resolvedAction;

        $this->moderationConfig = new FieldModerationConfig(
            categories: $base->categories,
            defaultAction: $base->defaultAction,
            categoryActions: $actions,
            threshold: $base->threshold,
            using: $base->using,
            live: $base->live,
            liveRemote: $base->liveRemote,
            allowRemote: $base->allowRemote,
            messages: $base->messages,
            warnMode: $base->warnMode,
            disabled: $base->disabled,
            explicit: $base->explicit,
        );

        return $this;
    }

    /**
     * @param  array<string, string>  $messages
     */
    public function moderationMessages(array $messages): static
    {
        $base = $this->moderationConfig ?? new FieldModerationConfig;
        $merged = [...$base->messages, ...$messages];

        $this->moderationConfig = new FieldModerationConfig(
            categories: $base->categories,
            defaultAction: $base->defaultAction,
            categoryActions: $base->categoryActions,
            threshold: $base->threshold,
            using: $base->using,
            live: $base->live,
            liveRemote: $base->liveRemote,
            allowRemote: $base->allowRemote,
            messages: $merged,
            warnMode: $base->warnMode,
            disabled: $base->disabled,
            explicit: $base->explicit,
        );

        return $this;
    }

    public function moderationWarnMode(SoftValidationMode|string $mode): static
    {
        $resolvedMode = $mode instanceof SoftValidationMode ? $mode : SoftValidationMode::from($mode);
        $base = $this->moderationConfig ?? new FieldModerationConfig;

        $this->moderationConfig = new FieldModerationConfig(
            categories: $base->categories,
            defaultAction: $base->defaultAction,
            categoryActions: $base->categoryActions,
            threshold: $base->threshold,
            using: $base->using,
            live: $base->live,
            liveRemote: $base->liveRemote,
            allowRemote: $base->allowRemote,
            messages: $base->messages,
            warnMode: $resolvedMode,
            disabled: $base->disabled,
            explicit: $base->explicit,
        );

        return $this;
    }

    public function liveRemote(bool $live = true): static
    {
        $base = $this->moderationConfig ?? new FieldModerationConfig;

        $this->moderationConfig = new FieldModerationConfig(
            categories: $base->categories,
            defaultAction: $base->defaultAction,
            categoryActions: $base->categoryActions,
            threshold: $base->threshold,
            using: $base->using,
            live: $base->live,
            liveRemote: $live,
            allowRemote: $base->allowRemote,
            messages: $base->messages,
            warnMode: $base->warnMode,
            disabled: $base->disabled,
            explicit: $base->explicit,
        );

        return $this;
    }

    public function allowRemoteModeration(bool $allow = true): static
    {
        $base = $this->moderationConfig ?? new FieldModerationConfig;

        $this->moderationConfig = new FieldModerationConfig(
            categories: $base->categories,
            defaultAction: $base->defaultAction,
            categoryActions: $base->categoryActions,
            threshold: $base->threshold,
            using: $base->using,
            live: $base->live,
            liveRemote: $base->liveRemote,
            allowRemote: $allow,
            messages: $base->messages,
            warnMode: $base->warnMode,
            disabled: $base->disabled,
            explicit: $base->explicit,
        );

        return $this;
    }

    public function hasModeration(): bool
    {
        return ! $this->moderationDisabled && $this->moderationConfig !== null && $this->moderationConfig->explicit;
    }

    public function isModerationDisabled(): bool
    {
        return $this->moderationDisabled;
    }

    public function getModerationConfig(): ?FieldModerationConfig
    {
        return $this->moderationConfig;
    }

    public function shouldLiveRemoteModerate(): bool
    {
        return $this->moderationConfig?->liveRemote ?? false;
    }

    public function allowsRemoteModeration(): bool
    {
        return $this->moderationConfig?->allowRemote ?? false;
    }

    public function getModerationWarnMode(): ?SoftValidationMode
    {
        return $this->moderationConfig?->warnMode;
    }
}
