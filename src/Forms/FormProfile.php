<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\Density;
use Eidos\Forms\Enums\ErrorDisplayStrategy;
use Eidos\Forms\Enums\ErrorPlacement;
use Eidos\Forms\Enums\FormLayout;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\LabelPosition;
use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Enums\ThemePreset;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Enums\WizardNavigation;
use Eidos\Forms\Support\ShortcutValidator;

final class FormProfile
{
    protected ?FormMode $mode = null;

    protected ?FormLayout $layout = null;

    /** @var array{ratio: '40/60'|'50/50'|'60/40'|'65/35', previewPosition: 'left'|'right', sticky: bool}|null */
    protected ?array $splitPreview = null;

    /** @var array{enabled: bool, position: 'left'|'right'}|null */
    protected ?array $outlineSidebar = null;

    /** @var array{debounceMs: int, syncQuery: bool, only: list<string>, preserveScroll: bool, autoSubmit: bool}|null */
    protected ?array $filter = null;

    /** @var array{recordIdsKey: string, modesKey: string}|null */
    protected ?array $bulkEdit = null;

    /** @var array{showQuestionNumbers: bool, allowKeyboardEnter: bool, groupByStep: bool}|null */
    protected ?array $conversational = null;

    protected ?Density $density = null;

    protected ?ThemePreset $theme = null;

    protected ?ValidationMode $validationMode = null;

    protected ?bool $usePrecognition = null;

    protected ?int $validationDebounceMs = null;

    protected ?bool $bailByDefault = null;

    protected ?SoftValidationMode $softValidationMode = null;

    /** @var array{enabled: bool, driver: string|null, ttlDays: int|null, purgeOnSubmit: bool|null}|null */
    protected ?array $drafts = null;

    /** @var array{enabled: bool, driver: string|null, debounceMs: int|null, ttlHours: int|null, purgeOnSubmit: bool|null}|null */
    protected ?array $autosave = null;

    protected ?ActionPosition $actionPosition = null;

    /** @var list<string>|null */
    protected ?array $middleware = null;

    protected ?int $columns = null;

    protected ?int $gap = null;

    protected ?LabelPosition $labelPosition = null;

    protected ?ClearWhenHidden $clearWhenHidden = null;

    protected ?string $timezone = null;

    protected ?WizardNavigation $wizardNavigation = null;

    /** @var array{strategy: ErrorDisplayStrategy, placement: ErrorPlacement}|null */
    protected ?array $errorDisplay = null;

    protected ?bool $dirtyGuard = null;

    protected ?bool $showProgress = null;

    protected ?string $modalSize = null;

    protected ?string $modalSide = null;

    protected ?bool $hideModalTitle = null;

    /** @var array{enabled: bool|null, submit: string|false|null, saveDraft: string|false|null, escape: 'auto'|'cancel'|false|null}|null */
    protected ?array $shortcuts = null;

    private function __construct() {}

    public static function make(): self
    {
        return new self;
    }

    public function mode(FormMode $mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    public function layout(FormLayout $layout): static
    {
        $this->layout = $layout;

        return $this;
    }

    public function splitPreview(
        string $ratio = '50/50',
        string $previewPosition = 'right',
        bool $sticky = true,
    ): static {
        $normalizedRatio = match ($ratio) {
            '40/60', '50/50', '60/40', '65/35' => $ratio,
            default => throw new \InvalidArgumentException("Invalid splitPreview ratio [{$ratio}]."),
        };

        $normalizedPosition = match ($previewPosition) {
            'left', 'right' => $previewPosition,
            default => throw new \InvalidArgumentException("Invalid splitPreview previewPosition [{$previewPosition}]."),
        };

        $this->layout = FormLayout::SplitPreview;
        $this->splitPreview = [
            'ratio' => $normalizedRatio,
            'previewPosition' => $normalizedPosition,
            'sticky' => $sticky,
        ];

        return $this;
    }

    public function outlineSidebar(
        bool $enabled = true,
        string $position = 'right',
    ): static {
        $normalizedPosition = match ($position) {
            'left', 'right' => $position,
            default => throw new \InvalidArgumentException("Invalid outlineSidebar position [{$position}]."),
        };

        $this->outlineSidebar = [
            'enabled' => $enabled,
            'position' => $normalizedPosition,
        ];

        return $this;
    }

    /**
     * @param  list<string>  $only
     */
    public function filter(
        int $debounceMs = 300,
        bool $syncQuery = true,
        array $only = [],
        bool $preserveScroll = true,
        bool $autoSubmit = true,
    ): static {
        $normalizedOnly = [];
        foreach ($only as $entry) {
            $trimmed = trim($entry);
            if ($trimmed !== '' && ! in_array($trimmed, $normalizedOnly, true)) {
                $normalizedOnly[] = $trimmed;
            }
        }

        $this->filter = [
            'debounceMs' => max(0, $debounceMs),
            'syncQuery' => $syncQuery,
            'only' => $normalizedOnly,
            'preserveScroll' => $preserveScroll,
            'autoSubmit' => $autoSubmit,
        ];

        return $this;
    }

    public function bulkEdit(
        string $recordIdsKey = '_record_ids',
        string $modesKey = '_bulk_modes',
    ): static {
        $forbidden = ['__proto__', 'constructor', 'prototype'];
        foreach (['recordIdsKey' => $recordIdsKey, 'modesKey' => $modesKey] as $label => $key) {
            if (in_array($key, $forbidden, true) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $key) !== 1) {
                throw new \InvalidArgumentException("Invalid bulkEdit {$label} [{$key}].");
            }
        }

        if ($recordIdsKey === $modesKey) {
            throw new \InvalidArgumentException('BulkEdit recordIdsKey and modesKey must be distinct.');
        }

        $this->bulkEdit = [
            'recordIdsKey' => $recordIdsKey,
            'modesKey' => $modesKey,
        ];

        return $this;
    }

    public function conversational(
        bool $showQuestionNumbers = true,
        bool $allowKeyboardEnter = true,
        bool $groupByStep = false,
    ): static {
        $this->conversational = [
            'showQuestionNumbers' => $showQuestionNumbers,
            'allowKeyboardEnter' => $allowKeyboardEnter,
            'groupByStep' => $groupByStep,
        ];

        return $this;
    }

    public function density(Density $density): static
    {
        $this->density = $density;

        return $this;
    }

    public function theme(ThemePreset $theme): static
    {
        $this->theme = $theme;

        return $this;
    }

    public function validationMode(ValidationMode $mode): static
    {
        $this->validationMode = $mode;

        return $this;
    }

    public function validation(
        ValidationMode $mode,
        ?bool $usePrecognition = null,
        ?int $debounceMs = null,
        ?bool $bailByDefault = null,
        SoftValidationMode|string|null $softMode = null,
    ): static {
        $this->validationMode = $mode;

        if ($usePrecognition !== null) {
            $this->usePrecognition = $usePrecognition;
        }

        if ($debounceMs !== null) {
            $this->validationDebounceMs = max(0, $debounceMs);
        }

        if ($bailByDefault !== null) {
            $this->bailByDefault = $bailByDefault;
        }

        if ($softMode !== null) {
            $this->softValidationMode($softMode);
        }

        return $this;
    }

    public function softValidationMode(SoftValidationMode|string $mode): static
    {
        $this->softValidationMode = is_string($mode) ? SoftValidationMode::from($mode) : $mode;

        return $this;
    }

    public function usePrecognition(bool $use = true): static
    {
        $this->usePrecognition = $use;

        return $this;
    }

    public function validationDebounceMs(int $ms): static
    {
        $this->validationDebounceMs = max(0, $ms);

        return $this;
    }

    public function bailByDefault(bool $bail = true): static
    {
        $this->bailByDefault = $bail;

        return $this;
    }

    public function drafts(
        bool $enabled = true,
        ?string $driver = null,
        ?int $ttlDays = null,
        ?bool $purgeOnSubmit = null,
    ): static {
        $this->drafts = [
            'enabled' => $enabled,
            'driver' => $driver,
            'ttlDays' => $ttlDays,
            'purgeOnSubmit' => $purgeOnSubmit,
        ];

        return $this;
    }

    public function autosave(
        bool $enabled = true,
        ?string $driver = null,
        ?int $debounceMs = null,
        ?int $ttlHours = null,
        ?bool $purgeOnSubmit = null,
    ): static {
        $this->autosave = [
            'enabled' => $enabled,
            'driver' => $driver,
            'debounceMs' => $debounceMs,
            'ttlHours' => $ttlHours,
            'purgeOnSubmit' => $purgeOnSubmit,
        ];

        return $this;
    }

    public function actionPosition(ActionPosition $position): static
    {
        $this->actionPosition = $position;

        return $this;
    }

    /**
     * @param  string|list<string>  $middleware
     */
    public function middleware(string|array $middleware): static
    {
        $items = is_array($middleware) ? $middleware : [$middleware];
        $normalized = [];

        foreach ($items as $entry) {
            $trimmed = trim($entry);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->middleware = $normalized;

        return $this;
    }

    public function columns(int $columns): static
    {
        $this->columns = max(1, min(12, $columns));

        return $this;
    }

    public function gap(int $gap): static
    {
        $this->gap = max(0, $gap);

        return $this;
    }

    public function labelPosition(LabelPosition $position): static
    {
        $this->labelPosition = $position;

        return $this;
    }

    public function clearWhenHidden(ClearWhenHidden $policy): static
    {
        $this->clearWhenHidden = $policy;

        return $this;
    }

    public function timezone(?string $timezone): static
    {
        $this->timezone = $timezone !== '' ? $timezone : null;

        return $this;
    }

    public function wizardNavigation(WizardNavigation $navigation): static
    {
        $this->wizardNavigation = $navigation;

        return $this;
    }

    public function errorDisplay(
        ErrorDisplayStrategy $strategy,
        ErrorPlacement $placement = ErrorPlacement::Inline,
    ): static {
        $this->errorDisplay = [
            'strategy' => $strategy,
            'placement' => $placement,
        ];

        return $this;
    }

    public function dirtyGuard(bool $enabled = true): static
    {
        $this->dirtyGuard = $enabled;

        return $this;
    }

    public function showProgress(bool $show = true): static
    {
        $this->showProgress = $show;

        return $this;
    }

    public function modal(string $size = 'lg', string $side = 'right', bool $hideTitle = false): static
    {
        $this->modalSize = $size;
        $this->modalSide = $side;
        $this->hideModalTitle = $hideTitle;

        return $this;
    }

    public function modalSize(string $size): static
    {
        $this->modalSize = $size;

        return $this;
    }

    public function modalSide(string $side): static
    {
        $this->modalSide = $side;

        return $this;
    }

    public function hideModalTitle(bool $hide = true): static
    {
        $this->hideModalTitle = $hide;

        return $this;
    }

    /**
     * Configure keyboard shortcut overrides for this profile.
     *
     * Pass `null` to leave an existing setting unchanged, or `false`/`''` on
     * `$submit`/`$saveDraft` to clear the binding.
     */
    public function shortcuts(
        ?bool $enabled = null,
        string|false|null $submit = null,
        string|false|null $saveDraft = null,
        string|false|null $escape = null,
    ): static {
        $current = $this->shortcuts ?? [
            'enabled' => null,
            'submit' => null,
            'saveDraft' => null,
            'escape' => null,
        ];

        if ($enabled !== null) {
            $current['enabled'] = $enabled;
        }

        if ($submit !== null) {
            $current['submit'] = ($submit === false || $submit === '')
                ? false
                : ShortcutValidator::normalize($submit);
        }

        if ($saveDraft !== null) {
            $current['saveDraft'] = ($saveDraft === false || $saveDraft === '')
                ? false
                : ShortcutValidator::normalize($saveDraft);
        }

        if ($escape !== null) {
            $current['escape'] = self::normalizeShortcutEscape($escape);
        }

        $this->shortcuts = $current;

        return $this;
    }

    public function withoutShortcuts(): static
    {
        return $this->shortcuts(enabled: false);
    }

    public function applyTo(FormConfig $config): void
    {
        if ($this->mode !== null) {
            $config->mode($this->mode);
        }

        if ($this->splitPreview !== null) {
            $config->splitPreview(
                ratio: $this->splitPreview['ratio'],
                previewPosition: $this->splitPreview['previewPosition'],
                sticky: $this->splitPreview['sticky'],
            );
        }

        if ($this->layout !== null) {
            $config->layout($this->layout);
        }

        if ($this->outlineSidebar !== null) {
            $config->outlineSidebar(
                enabled: $this->outlineSidebar['enabled'],
                position: $this->outlineSidebar['position'],
            );
        }

        if ($this->filter !== null) {
            $config->filter(
                debounceMs: $this->filter['debounceMs'],
                syncQuery: $this->filter['syncQuery'],
                only: $this->filter['only'],
                preserveScroll: $this->filter['preserveScroll'],
                autoSubmit: $this->filter['autoSubmit'],
            );
        }

        if ($this->bulkEdit !== null) {
            $config->bulkEdit(
                recordIdsKey: $this->bulkEdit['recordIdsKey'],
                modesKey: $this->bulkEdit['modesKey'],
            );
        }

        if ($this->conversational !== null) {
            $config->conversational(
                showQuestionNumbers: $this->conversational['showQuestionNumbers'],
                allowKeyboardEnter: $this->conversational['allowKeyboardEnter'],
                groupByStep: $this->conversational['groupByStep'],
            );
        }

        if ($this->density !== null) {
            $config->density($this->density);
        }

        if ($this->theme !== null) {
            $config->theme($this->theme);
        }

        if ($this->validationMode !== null) {
            $config->validation(
                mode: $this->validationMode,
                usePrecognition: $this->usePrecognition,
                debounceMs: $this->validationDebounceMs,
                bailByDefault: $this->bailByDefault,
                softMode: $this->softValidationMode,
            );
        } else {
            if ($this->usePrecognition !== null) {
                $config->usePrecognition($this->usePrecognition);
            }

            if ($this->validationDebounceMs !== null) {
                $config->validationDebounce($this->validationDebounceMs);
            }

            if ($this->bailByDefault !== null) {
                $config->bailByDefault($this->bailByDefault);
            }

            if ($this->softValidationMode !== null) {
                $config->softValidationMode($this->softValidationMode);
            }
        }

        if ($this->drafts !== null) {
            $config->drafts(
                enabled: $this->drafts['enabled'],
                driver: $this->drafts['driver'],
                ttlDays: $this->drafts['ttlDays'],
                purgeOnSubmit: $this->drafts['purgeOnSubmit'],
            );
        }

        if ($this->autosave !== null) {
            $config->autosave(
                enabled: $this->autosave['enabled'],
                driver: $this->autosave['driver'],
                debounceMs: $this->autosave['debounceMs'],
                ttlHours: $this->autosave['ttlHours'],
                purgeOnSubmit: $this->autosave['purgeOnSubmit'],
            );
        }

        if ($this->actionPosition !== null) {
            $config->actionPosition($this->actionPosition);
        }

        if ($this->middleware !== null) {
            $config->middleware($this->middleware);
        }

        if ($this->columns !== null) {
            $config->columns($this->columns);
        }

        if ($this->gap !== null) {
            $config->gap($this->gap);
        }

        if ($this->labelPosition !== null) {
            $config->labelPosition($this->labelPosition);
        }

        if ($this->clearWhenHidden !== null) {
            $config->clearWhenHidden($this->clearWhenHidden);
        }

        if ($this->timezone !== null) {
            $config->timezone($this->timezone);
        }

        if ($this->wizardNavigation !== null) {
            $config->wizardNavigation($this->wizardNavigation);
        }

        if ($this->errorDisplay !== null) {
            $config->errorDisplay($this->errorDisplay['strategy'], $this->errorDisplay['placement']);
        }

        if ($this->dirtyGuard !== null) {
            $config->dirtyGuard($this->dirtyGuard);
        }

        if ($this->showProgress !== null) {
            $config->showProgress($this->showProgress);
        }

        if ($this->modalSize !== null || $this->modalSide !== null || $this->hideModalTitle !== null) {
            $current = $config->getModal();
            $config->modal(
                size: $this->modalSize ?? $current['size'],
                side: $this->modalSide ?? $current['side'],
                hideTitle: $this->hideModalTitle ?? $current['hideTitle'],
            );
        }

        if ($this->shortcuts !== null) {
            $config->shortcuts(
                enabled: $this->shortcuts['enabled'],
                submit: $this->shortcuts['submit'],
                saveDraft: $this->shortcuts['saveDraft'],
                escape: $this->shortcuts['escape'],
            );
        }
    }

    public function getMode(): ?FormMode
    {
        return $this->mode;
    }

    public function getLayout(): ?FormLayout
    {
        return $this->layout;
    }

    /**
     * @return array{ratio: '40/60'|'50/50'|'60/40'|'65/35', previewPosition: 'left'|'right', sticky: bool}|null
     */
    public function getSplitPreview(): ?array
    {
        return $this->splitPreview;
    }

    /**
     * @return array{enabled: bool, position: 'left'|'right'}|null
     */
    public function getOutlineSidebar(): ?array
    {
        return $this->outlineSidebar;
    }

    /**
     * @return array{debounceMs: int, syncQuery: bool, only: list<string>, preserveScroll: bool, autoSubmit: bool}|null
     */
    public function getFilter(): ?array
    {
        return $this->filter;
    }

    /**
     * @return array{recordIdsKey: string, modesKey: string}|null
     */
    public function getBulkEdit(): ?array
    {
        return $this->bulkEdit;
    }

    /**
     * @return array{showQuestionNumbers: bool, allowKeyboardEnter: bool, groupByStep: bool}|null
     */
    public function getConversational(): ?array
    {
        return $this->conversational;
    }

    public function getDensity(): ?Density
    {
        return $this->density;
    }

    public function getTheme(): ?ThemePreset
    {
        return $this->theme;
    }

    public function getValidationMode(): ?ValidationMode
    {
        return $this->validationMode;
    }

    public function getUsePrecognition(): ?bool
    {
        return $this->usePrecognition;
    }

    public function getValidationDebounceMs(): ?int
    {
        return $this->validationDebounceMs;
    }

    public function getBailByDefault(): ?bool
    {
        return $this->bailByDefault;
    }

    public function getSoftValidationMode(): ?SoftValidationMode
    {
        return $this->softValidationMode;
    }

    /**
     * @return array{enabled: bool, driver: string|null, ttlDays: int|null, purgeOnSubmit: bool|null}|null
     */
    public function getDrafts(): ?array
    {
        return $this->drafts;
    }

    /**
     * @return array{enabled: bool, driver: string|null, debounceMs: int|null, ttlHours: int|null, purgeOnSubmit: bool|null}|null
     */
    public function getAutosave(): ?array
    {
        return $this->autosave;
    }

    public function getActionPosition(): ?ActionPosition
    {
        return $this->actionPosition;
    }

    /**
     * @return list<string>|null
     */
    public function getMiddleware(): ?array
    {
        return $this->middleware;
    }

    public function getColumns(): ?int
    {
        return $this->columns;
    }

    public function getGap(): ?int
    {
        return $this->gap;
    }

    public function getLabelPosition(): ?LabelPosition
    {
        return $this->labelPosition;
    }

    public function getClearWhenHidden(): ?ClearWhenHidden
    {
        return $this->clearWhenHidden;
    }

    public function getTimezone(): ?string
    {
        return $this->timezone;
    }

    public function getWizardNavigation(): ?WizardNavigation
    {
        return $this->wizardNavigation;
    }

    /**
     * @return array{strategy: ErrorDisplayStrategy, placement: ErrorPlacement}|null
     */
    public function getErrorDisplay(): ?array
    {
        return $this->errorDisplay;
    }

    public function getDirtyGuard(): ?bool
    {
        return $this->dirtyGuard;
    }

    public function getShowProgress(): ?bool
    {
        return $this->showProgress;
    }

    public function getModalSize(): ?string
    {
        return $this->modalSize;
    }

    public function getModalSide(): ?string
    {
        return $this->modalSide;
    }

    public function getHideModalTitle(): ?bool
    {
        return $this->hideModalTitle;
    }

    /**
     * @return array{enabled: bool, submit: string|null, saveDraft: string|null, escape: 'auto'|'cancel'|false}
     */
    public function getShortcuts(): array
    {
        $submit = $this->shortcuts['submit'] ?? null;
        $saveDraft = $this->shortcuts['saveDraft'] ?? null;

        return [
            'enabled' => $this->shortcuts['enabled'] ?? true,
            'submit' => is_string($submit) ? $submit : null,
            'saveDraft' => is_string($saveDraft) ? $saveDraft : null,
            'escape' => $this->shortcuts['escape'] ?? 'auto',
        ];
    }

    /**
     * @return 'auto'|'cancel'|false
     */
    private static function normalizeShortcutEscape(string|false $escape): string|false
    {
        return match ($escape) {
            'auto', 'cancel', false => $escape,
            default => throw new \InvalidArgumentException(
                "Invalid escape shortcut policy [{$escape}]. Expected 'auto', 'cancel', or false.",
            ),
        };
    }
}
