<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Closure;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\SubmissionStepContract;
use Eidos\Forms\Destinations\Destination;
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
use Eidos\Forms\Forms\Concerns\HasEnterpriseConfig;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Pipelines\SubmissionContext;
use Eidos\Forms\Support\ShortcutValidator;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final class FormConfig
{
    use HasEnterpriseConfig;

    /** @var list<string> */
    public const RESERVED_VARIABLE_PREFIXES = ['context', 'user', 'index', 'submission', 'quiz', 'score'];

    private const ALLOWED_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    private const ALLOWED_MODAL_SIZES = ['sm', 'md', 'lg', 'xl', '2xl', 'full'];

    private const ALLOWED_MODAL_SIDES = ['left', 'right'];

    /** @var list<string> */
    private const FORBIDDEN_BULK_KEYS = ['__proto__', 'constructor', 'prototype'];

    protected string $endpointUrl = '';

    protected string $endpointMethod = 'POST';

    protected ?string $validateEndpoint = null;

    protected FormMode $mode = FormMode::SinglePage;

    protected FormLayout $layout = FormLayout::Standard;

    /** @var array{ratio: '40/60'|'50/50'|'60/40'|'65/35', previewPosition: 'left'|'right', sticky: bool} */
    protected array $splitPreview = [
        'ratio' => '50/50',
        'previewPosition' => 'right',
        'sticky' => true,
    ];

    /** @var array{enabled: bool, position: 'left'|'right'} */
    protected array $outlineSidebar = [
        'enabled' => false,
        'position' => 'right',
    ];

    /** @var array{debounceMs: int, syncQuery: bool, only: list<string>, preserveScroll: bool, autoSubmit: bool} */
    protected array $filter = [
        'debounceMs' => 300,
        'syncQuery' => true,
        'only' => [],
        'preserveScroll' => true,
        'autoSubmit' => true,
    ];

    /** @var array{recordIdsKey: string, modesKey: string} */
    protected array $bulkEdit = [
        'recordIdsKey' => '_record_ids',
        'modesKey' => '_bulk_modes',
    ];

    /** @var array{showQuestionNumbers: bool, allowKeyboardEnter: bool, groupByStep: bool} */
    protected array $conversational = [
        'showQuestionNumbers' => true,
        'allowKeyboardEnter' => true,
        'groupByStep' => false,
    ];

    /** @var list<array{nodes: list<NodeContract>, into: ?string}> */
    protected array $mergedSchemas = [];

    protected Density $density = Density::Comfortable;

    protected ThemePreset $theme = ThemePreset::Default;

    protected int $columns = 12;

    protected int $gap = 4;

    protected LabelPosition $labelPosition = LabelPosition::Top;

    protected ClearWhenHidden $clearWhenHidden = ClearWhenHidden::OnSubmit;

    protected string|Closure|null $timezone = null;

    protected string $fallbackTimezone = 'UTC';

    protected WizardNavigation $wizardNavigation = WizardNavigation::Linear;

    protected ErrorDisplayStrategy $errorDisplayStrategy = ErrorDisplayStrategy::First;

    protected ErrorPlacement $errorPlacement = ErrorPlacement::Inline;

    protected bool $dirtyGuard = true;

    protected bool $showProgress = true;

    protected string $modalSize = 'lg';

    protected string $modalSide = 'right';

    protected bool $hideModalTitle = false;

    protected ?ActionPosition $actionPosition = null;

    /** @var list<string> */
    protected array $middleware = [];

    protected ValidationMode $validationMode = ValidationMode::OnSubmit;

    protected bool $usePrecognition = true;

    protected int $validationDebounceMs = 350;

    protected bool $bailByDefault = false;

    protected SoftValidationMode $softValidationMode = SoftValidationMode::Informational;

    protected bool $draftsEnabled = false;

    protected string $draftDriver = 'database';

    protected int $draftTtlDays = 30;

    protected bool $purgeDraftsOnSubmit = true;

    protected bool $autosaveEnabled = false;

    protected string $autosaveDriver = 'local_storage';

    protected int $autosaveDebounceMs = 1500;

    protected int $autosaveTtlHours = 72;

    protected bool $purgeAutosaveOnSubmit = true;

    protected bool $autosaveOfflineQueue = false;

    protected bool $autosaveCrossTabSync = false;

    protected bool $revisionsEnabled = false;

    protected int $revisionsMaxPerSubject = 100;

    protected bool $templatesEnabled = false;

    protected bool $templatesAllowShared = false;

    protected int $templatesMaxPerOwner = 50;

    protected bool $historyEnabled = false;

    protected int $historyMaxEntries = 50;

    protected int $historyDebounceMs = 300;

    protected bool $queuedEnabled = false;

    protected bool $deferredEnabled = false;

    protected ?string $deferredScheduledForField = null;

    protected ?string $deferredQueue = null;

    protected ?string $deferredConnection = null;

    protected int $deferredMaxAttempts = 3;

    /** @var list<int> */
    protected array $deferredBackoff = [10, 60, 300];

    protected int $deferredTimeoutSeconds = 120;

    /** @var list<class-string<SubmissionStepContract>|SubmissionStepContract|Closure(SubmissionContext, Closure): mixed|callable(SubmissionContext, Closure): mixed> */
    protected array $pipelineSteps = [];

    protected bool $pipelineTransactional = true;

    /** @var list<array{driver: string, config: array<string, mixed>}> */
    protected array $destinations = [];

    /** @var list<Destination> */
    protected array $outboundDestinations = [];

    protected bool $optimisticLockEnabled = true;

    protected string $optimisticLockColumn = 'updated_at';

    protected bool $idempotencyEnabled = true;

    protected bool $shortcutsEnabled = true;

    protected ?string $shortcutsSubmit = 'Mod+Enter';

    protected ?string $shortcutsSaveDraft = 'Mod+S';

    /** @var 'auto'|'cancel'|false */
    protected string|false $shortcutsEscape = 'auto';

    /** @var class-string|null */
    protected ?string $dtoClass = null;

    /** @var array<string, string> */
    protected array $computedVariables = [];

    private function __construct(
        protected readonly string $formId,
        protected readonly string $routePrefix,
    ) {}

    public static function fromDefaults(string $formId): self
    {
        $configRepo = self::resolveConfigRepository();
        $routePrefix = trim(self::readString($configRepo, 'form-builder.route_prefix', '_form-builder'), '/');
        if ($routePrefix === '') {
            $routePrefix = '_form-builder';
        }

        $instance = new self($formId, $routePrefix);

        $mode = FormMode::tryFrom(self::readString($configRepo, 'form-builder.defaults.mode', 'single_page'));
        $instance->mode = $mode ?? FormMode::SinglePage;

        $instance->columns = max(1, min(12, self::readInt($configRepo, 'form-builder.defaults.columns', 12)));
        $instance->gap = max(0, self::readInt($configRepo, 'form-builder.defaults.gap', 4));

        $density = Density::tryFrom(self::readString($configRepo, 'form-builder.defaults.density', 'comfortable'));
        $instance->density = $density ?? Density::Comfortable;

        $theme = ThemePreset::tryFrom(self::readString($configRepo, 'form-builder.defaults.theme', 'default'));
        $instance->theme = $theme ?? ThemePreset::Default;

        $labelPosition = LabelPosition::tryFrom(self::readString($configRepo, 'form-builder.defaults.label_position', 'top'));
        $instance->labelPosition = $labelPosition ?? LabelPosition::Top;

        $clearWhenHidden = ClearWhenHidden::tryFrom(self::readString($configRepo, 'form-builder.defaults.clear_when_hidden', 'on_submit'));
        $instance->clearWhenHidden = $clearWhenHidden ?? ClearWhenHidden::OnSubmit;

        $rawTimezone = $configRepo?->get('form-builder.defaults.timezone');
        $instance->timezone = is_string($rawTimezone) && $rawTimezone !== '' ? $rawTimezone : null;
        $instance->fallbackTimezone = self::readString($configRepo, 'app.timezone', 'UTC');

        $wizardNav = WizardNavigation::tryFrom(self::readString($configRepo, 'form-builder.defaults.wizard_navigation', 'linear'));
        $instance->wizardNavigation = $wizardNav ?? WizardNavigation::Linear;

        $strategy = ErrorDisplayStrategy::tryFrom(self::readString($configRepo, 'form-builder.defaults.error_display.strategy', 'first'));
        $instance->errorDisplayStrategy = $strategy ?? ErrorDisplayStrategy::First;

        $placement = ErrorPlacement::tryFrom(self::readString($configRepo, 'form-builder.defaults.error_display.placement', 'inline'));
        $instance->errorPlacement = $placement ?? ErrorPlacement::Inline;

        $validationMode = ValidationMode::tryFrom(self::readString($configRepo, 'form-builder.validation.mode', 'on_submit'));
        $instance->validationMode = $validationMode ?? ValidationMode::OnSubmit;

        $instance->usePrecognition = self::readBool($configRepo, 'form-builder.validation.use_precognition', true);
        $instance->validationDebounceMs = max(0, self::readInt($configRepo, 'form-builder.validation.debounce_ms', 350));
        $instance->bailByDefault = self::readBool($configRepo, 'form-builder.validation.bail_by_default', false);

        $softValidationMode = SoftValidationMode::tryFrom(self::readString($configRepo, 'form-builder.validation.soft_mode', 'informational'));
        $instance->softValidationMode = $softValidationMode ?? SoftValidationMode::Informational;

        $instance->draftsEnabled = self::readBool($configRepo, 'form-builder.drafts.enabled', false);
        $instance->draftDriver = self::readString($configRepo, 'form-builder.drafts.driver', 'database');
        $instance->draftTtlDays = max(1, self::readInt($configRepo, 'form-builder.drafts.ttl_days', 30));
        $instance->purgeDraftsOnSubmit = self::readBool($configRepo, 'form-builder.drafts.purge_on_submit', true);

        $instance->autosaveEnabled = self::readBool($configRepo, 'form-builder.autosave.enabled', false);
        $instance->autosaveDriver = self::readString($configRepo, 'form-builder.autosave.driver', 'local_storage');
        $instance->autosaveDebounceMs = max(0, self::readInt($configRepo, 'form-builder.autosave.debounce_ms', 1500));
        $instance->autosaveTtlHours = max(1, self::readInt($configRepo, 'form-builder.autosave.ttl_hours', 72));
        $instance->purgeAutosaveOnSubmit = self::readBool($configRepo, 'form-builder.autosave.purge_on_submit', true);
        $instance->autosaveOfflineQueue = self::readBool($configRepo, 'form-builder.autosave.offline_queue', false);
        $instance->autosaveCrossTabSync = self::readBool($configRepo, 'form-builder.autosave.cross_tab_sync', false);

        $instance->revisionsEnabled = self::readBool($configRepo, 'form-builder.revisions.enabled', false);
        $instance->revisionsMaxPerSubject = max(1, self::readInt($configRepo, 'form-builder.revisions.max_per_subject', 100));

        $instance->templatesEnabled = self::readBool($configRepo, 'form-builder.templates.enabled', false);
        $instance->templatesAllowShared = self::readBool($configRepo, 'form-builder.templates.allow_shared', false);
        $instance->templatesMaxPerOwner = max(1, self::readInt($configRepo, 'form-builder.templates.max_per_owner', 50));

        $rawQueueConnection = $configRepo?->get('form-builder.deferred_submissions.queue_connection');
        $instance->deferredConnection = is_string($rawQueueConnection) && $rawQueueConnection !== '' ? $rawQueueConnection : null;

        $rawQueue = $configRepo?->get('form-builder.deferred_submissions.queue');
        $instance->deferredQueue = is_string($rawQueue) && $rawQueue !== '' ? $rawQueue : null;

        $instance->deferredMaxAttempts = max(1, self::readInt($configRepo, 'form-builder.deferred_submissions.max_attempts', 3));
        $instance->deferredBackoff = self::normalizeBackoff($configRepo?->get('form-builder.deferred_submissions.backoff'));
        $instance->deferredTimeoutSeconds = max(1, self::readInt($configRepo, 'form-builder.deferred_submissions.job_timeout_seconds', 120));

        $instance->idempotencyEnabled = self::readBool($configRepo, 'form-builder.security.idempotency', true);

        $instance->shortcutsEnabled = self::readBool($configRepo, 'form-builder.shortcuts.enabled', true);

        $rawSubmitShortcut = $configRepo?->get('form-builder.shortcuts.submit', 'Mod+Enter');
        $instance->shortcutsSubmit = is_string($rawSubmitShortcut) && $rawSubmitShortcut !== ''
            ? ShortcutValidator::normalize($rawSubmitShortcut)
            : null;

        $rawSaveDraftShortcut = $configRepo?->get('form-builder.shortcuts.save_draft', 'Mod+S');
        $instance->shortcutsSaveDraft = is_string($rawSaveDraftShortcut) && $rawSaveDraftShortcut !== ''
            ? ShortcutValidator::normalize($rawSaveDraftShortcut)
            : null;

        $rawEscapeShortcut = $configRepo?->get('form-builder.shortcuts.escape', 'auto');
        $instance->shortcutsEscape = $rawEscapeShortcut === null
            ? 'auto'
            : self::normalizeShortcutEscape($rawEscapeShortcut);

        return $instance;
    }

    public function applyProfile(?FormProfile $profile): static
    {
        $profile?->applyTo($this);

        return $this;
    }

    public function endpoint(string $url, string $method = 'POST'): static
    {
        $normalizedMethod = strtoupper(trim($method));
        if (! in_array($normalizedMethod, self::ALLOWED_METHODS, true)) {
            throw new \InvalidArgumentException("Unsupported form HTTP method [{$method}].");
        }

        $this->endpointUrl = $url;
        $this->endpointMethod = $normalizedMethod;

        return $this;
    }

    public function validateEndpoint(?string $url): static
    {
        $this->validateEndpoint = $url !== '' ? $url : null;

        return $this;
    }

    public function drafts(
        bool $enabled = true,
        ?string $driver = null,
        ?int $ttlDays = null,
        ?bool $purgeOnSubmit = null,
    ): static {
        $this->draftsEnabled = $enabled;

        if ($driver !== null && $driver !== '') {
            $this->draftDriver = $driver;
        }

        if ($ttlDays !== null) {
            $this->draftTtlDays = max(1, $ttlDays);
        }

        if ($purgeOnSubmit !== null) {
            $this->purgeDraftsOnSubmit = $purgeOnSubmit;
        }

        return $this;
    }

    public function autosave(
        bool $enabled = true,
        ?string $driver = null,
        ?int $debounceMs = null,
        ?int $ttlHours = null,
        ?bool $purgeOnSubmit = null,
        ?bool $offlineQueue = null,
        ?bool $crossTabSync = null,
    ): static {
        $this->autosaveEnabled = $enabled;

        if ($driver !== null && $driver !== '') {
            $this->autosaveDriver = $driver;
        }

        if ($debounceMs !== null) {
            $this->autosaveDebounceMs = max(0, $debounceMs);
        }

        if ($ttlHours !== null) {
            $this->autosaveTtlHours = max(1, $ttlHours);
        }

        if ($purgeOnSubmit !== null) {
            $this->purgeAutosaveOnSubmit = $purgeOnSubmit;
        }

        if ($offlineQueue !== null) {
            $this->autosaveOfflineQueue = $offlineQueue;
        }

        if ($crossTabSync !== null) {
            $this->autosaveCrossTabSync = $crossTabSync;
        }

        return $this;
    }

    public function offlineQueue(bool $enabled = true): static
    {
        $this->autosaveOfflineQueue = $enabled;

        return $this;
    }

    public function crossTabSync(bool $enabled = true): static
    {
        $this->autosaveCrossTabSync = $enabled;

        return $this;
    }

    /**
     * @param  list<int>|null  $backoff
     */
    public function queued(
        bool $enabled = true,
        ?string $queue = null,
        ?string $connection = null,
        ?int $maxAttempts = null,
        ?array $backoff = null,
    ): static {
        $this->queuedEnabled = $enabled;

        if ($queue !== null && $queue !== '') {
            $this->deferredQueue = $queue;
        }

        if ($connection !== null && $connection !== '') {
            $this->deferredConnection = $connection;
        }

        if ($maxAttempts !== null) {
            $this->deferredMaxAttempts = max(1, $maxAttempts);
        }

        if ($backoff !== null) {
            $this->deferredBackoff = self::normalizeBackoff($backoff);
        }

        return $this;
    }

    /**
     * @param  list<int>|null  $backoff
     */
    public function deferred(
        bool $enabled = true,
        ?string $scheduledForField = null,
        ?string $queue = null,
        ?string $connection = null,
        ?int $maxAttempts = null,
        ?array $backoff = null,
    ): static {
        $this->deferredEnabled = $enabled;

        if ($scheduledForField !== null) {
            $this->deferredScheduledForField = $scheduledForField !== '' ? $scheduledForField : null;
        }

        if ($queue !== null && $queue !== '') {
            $this->deferredQueue = $queue;
        }

        if ($connection !== null && $connection !== '') {
            $this->deferredConnection = $connection;
        }

        if ($maxAttempts !== null) {
            $this->deferredMaxAttempts = max(1, $maxAttempts);
        }

        if ($backoff !== null) {
            $this->deferredBackoff = self::normalizeBackoff($backoff);
        }

        return $this;
    }

    /**
     * @param  list<class-string<SubmissionStepContract>|SubmissionStepContract|Closure(SubmissionContext, Closure): mixed|callable(SubmissionContext, Closure): mixed>  $steps
     */
    public function pipeline(array $steps, bool $transactional = true): static
    {
        $this->pipelineSteps = $steps;
        $this->pipelineTransactional = $transactional;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function destination(string $driver, array $config = []): static
    {
        $normalized = trim($driver);
        if ($normalized === '') {
            throw new \InvalidArgumentException('Destination driver name cannot be empty.');
        }

        $this->destinations[] = [
            'driver' => $normalized,
            'config' => $config,
        ];

        return $this;
    }

    /**
     * @param  array<int|string, mixed>  $destinations
     */
    public function destinations(array $destinations): static
    {
        $this->destinations = [];
        $this->outboundDestinations = [];

        foreach ($destinations as $key => $value) {
            if ($value instanceof Destination) {
                $this->outboundDestinations[] = $value;

                continue;
            }

            if (is_string($key) && is_array($value)) {
                /** @var array<string, mixed> $config */
                $config = $value;
                $this->destination($key, $config);

                continue;
            }

            if (is_array($value) && isset($value['driver']) && is_string($value['driver'])) {
                /** @var array<string, mixed> $config */
                $config = isset($value['config']) && is_array($value['config']) ? $value['config'] : [];
                $this->destination($value['driver'], $config);

                continue;
            }

            if (is_string($value) && trim($value) !== '') {
                $this->destination($value);

                continue;
            }

            throw new \InvalidArgumentException('Invalid destination configuration entry.');
        }

        return $this;
    }

    /**
     * @return list<Destination>
     */
    public function getOutboundDestinations(): array
    {
        return $this->outboundDestinations;
    }

    public function revisions(bool $enabled = true, ?int $maxPerSubject = null): static
    {
        $this->revisionsEnabled = $enabled;

        if ($maxPerSubject !== null) {
            $this->revisionsMaxPerSubject = max(1, $maxPerSubject);
        }

        return $this;
    }

    public function templates(bool $enabled = true, ?bool $allowShared = null, ?int $maxPerOwner = null): static
    {
        $this->templatesEnabled = $enabled;

        if ($allowShared !== null) {
            $this->templatesAllowShared = $allowShared;
        }

        if ($maxPerOwner !== null) {
            $this->templatesMaxPerOwner = max(1, $maxPerOwner);
        }

        return $this;
    }

    public function history(bool $enabled = true, int $maxEntries = 50, int $debounceMs = 300): static
    {
        $this->historyEnabled = $enabled;
        $this->historyMaxEntries = max(1, min(200, $maxEntries));
        $this->historyDebounceMs = max(0, min(5000, $debounceMs));

        return $this;
    }

    public function modal(string $size = 'lg', string $side = 'right', bool $hideTitle = false): static
    {
        $normalizedSize = strtolower(trim($size));
        if (! in_array($normalizedSize, self::ALLOWED_MODAL_SIZES, true)) {
            throw new \InvalidArgumentException("Invalid modal size [{$size}].");
        }

        $normalizedSide = strtolower(trim($side));
        if (! in_array($normalizedSide, self::ALLOWED_MODAL_SIDES, true)) {
            throw new \InvalidArgumentException("Invalid modal side [{$side}].");
        }

        $this->modalSize = $normalizedSize;
        $this->modalSide = $normalizedSide;
        $this->hideModalTitle = $hideTitle;

        return $this;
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
        self::assertValidBulkKey($recordIdsKey, 'recordIdsKey');
        self::assertValidBulkKey($modesKey, 'modesKey');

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

    /**
     * @param  list<NodeContract>  $nodes
     */
    public function mergeSchema(array $nodes, ?string $into = null): static
    {
        $this->mergedSchemas[] = [
            'nodes' => $nodes,
            'into' => $into,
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

    public function wizardNavigation(WizardNavigation $navigation): static
    {
        $this->wizardNavigation = $navigation;

        return $this;
    }

    public function errorDisplay(
        ErrorDisplayStrategy $strategy,
        ErrorPlacement $placement = ErrorPlacement::Inline,
    ): static {
        $this->errorDisplayStrategy = $strategy;
        $this->errorPlacement = $placement;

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

    public function actionPosition(?ActionPosition $position): static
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

    public function validationDebounce(int $ms): static
    {
        $this->validationDebounceMs = max(0, $ms);

        return $this;
    }

    public function bailByDefault(bool $bail = true): static
    {
        $this->bailByDefault = $bail;

        return $this;
    }

    public function timezone(string|Closure|null $timezone): static
    {
        $this->timezone = is_string($timezone) ? ($timezone !== '' ? $timezone : null) : $timezone;

        return $this;
    }

    public function optimisticLock(bool $enabled = true, string $column = 'updated_at'): static
    {
        $this->optimisticLockEnabled = $enabled;
        $this->optimisticLockColumn = $column !== '' ? $column : 'updated_at';

        return $this;
    }

    public function idempotency(bool $enabled = true): static
    {
        $this->idempotencyEnabled = $enabled;

        return $this;
    }

    /**
     * Configure keyboard shortcuts for this form.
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
        if ($enabled !== null) {
            $this->shortcutsEnabled = $enabled;
        }

        if ($submit !== null) {
            $this->shortcutsSubmit = ($submit === false || $submit === '')
                ? null
                : ShortcutValidator::normalize($submit);
        }

        if ($saveDraft !== null) {
            $this->shortcutsSaveDraft = ($saveDraft === false || $saveDraft === '')
                ? null
                : ShortcutValidator::normalize($saveDraft);
        }

        if ($escape !== null) {
            $this->shortcutsEscape = self::normalizeShortcutEscape($escape);
        }

        return $this;
    }

    public function withoutShortcuts(): static
    {
        return $this->shortcuts(enabled: false);
    }

    /**
     * @param  class-string|null  $dtoClass
     */
    public function dto(?string $dtoClass): static
    {
        if ($dtoClass !== null && ! class_exists($dtoClass)) {
            throw new \InvalidArgumentException("DTO class [{$dtoClass}] does not exist.");
        }

        $this->dtoClass = $dtoClass;

        return $this;
    }

    public function getRoutePrefix(): string
    {
        return $this->routePrefix;
    }

    public function getEndpointUrl(): string
    {
        return $this->endpointUrl;
    }

    public function getEndpointMethod(): string
    {
        return $this->endpointMethod;
    }

    public function getValidateEndpoint(): string
    {
        return $this->validateEndpoint ?? "/{$this->routePrefix}/{$this->formId}/validate";
    }

    public function getMode(): FormMode
    {
        return $this->mode;
    }

    public function getLayout(): FormLayout
    {
        return $this->layout;
    }

    /**
     * @return array{ratio: '40/60'|'50/50'|'60/40'|'65/35', previewPosition: 'left'|'right', sticky: bool}
     */
    public function getSplitPreview(): array
    {
        return $this->splitPreview;
    }

    /**
     * @return array{enabled: bool, position: 'left'|'right'}
     */
    public function getOutlineSidebar(): array
    {
        return $this->outlineSidebar;
    }

    /**
     * @return array{debounceMs: int, syncQuery: bool, only: list<string>, preserveScroll: bool, autoSubmit: bool}
     */
    public function getFilter(): array
    {
        return $this->filter;
    }

    /**
     * @return array{recordIdsKey: string, modesKey: string}
     */
    public function getBulkEdit(): array
    {
        return $this->bulkEdit;
    }

    /**
     * @return array{showQuestionNumbers: bool, allowKeyboardEnter: bool, groupByStep: bool}
     */
    public function getConversational(): array
    {
        return $this->conversational;
    }

    /**
     * @return list<array{nodes: list<NodeContract>, into: ?string}>
     */
    public function getMergedSchemas(): array
    {
        return $this->mergedSchemas;
    }

    public function getDensity(): Density
    {
        return $this->density;
    }

    public function getTheme(): ThemePreset
    {
        return $this->theme;
    }

    public function getColumns(): int
    {
        return $this->columns;
    }

    public function getGap(): int
    {
        return $this->gap;
    }

    public function getLabelPosition(): LabelPosition
    {
        return $this->labelPosition;
    }

    public function getClearWhenHidden(): ClearWhenHidden
    {
        return $this->clearWhenHidden;
    }

    public function getTimezone(): string
    {
        if ($this->timezone instanceof Closure) {
            $resolved = ($this->timezone)();

            return is_string($resolved) && trim($resolved) !== '' ? trim($resolved) : $this->fallbackTimezone;
        }

        return $this->timezone ?? $this->fallbackTimezone;
    }

    public function getWizardNavigation(): WizardNavigation
    {
        return $this->wizardNavigation;
    }

    /**
     * @return array{strategy: string, placement: string}
     */
    public function getErrorDisplay(): array
    {
        return [
            'strategy' => $this->errorDisplayStrategy->value,
            'placement' => $this->errorPlacement->value,
        ];
    }

    public function hasDirtyGuard(): bool
    {
        return $this->dirtyGuard;
    }

    public function showsProgress(): bool
    {
        return $this->showProgress;
    }

    /**
     * @return array{size: string, side: string, hideTitle: bool}
     */
    public function getModal(): array
    {
        return [
            'size' => $this->modalSize,
            'side' => $this->modalSide,
            'hideTitle' => $this->hideModalTitle,
        ];
    }

    public function getActionPosition(): ?ActionPosition
    {
        return $this->actionPosition;
    }

    /**
     * @return list<string>
     */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    public function getValidationMode(): ValidationMode
    {
        return $this->validationMode;
    }

    public function usesPrecognition(): bool
    {
        return $this->usePrecognition;
    }

    public function getValidationDebounceMs(): int
    {
        return $this->validationDebounceMs;
    }

    public function bailsByDefault(): bool
    {
        return $this->bailByDefault;
    }

    public function getSoftValidationMode(): SoftValidationMode
    {
        return $this->softValidationMode;
    }

    public function draftsEnabled(): bool
    {
        return $this->draftsEnabled;
    }

    public function getDraftDriver(): string
    {
        return $this->draftDriver;
    }

    public function getDraftTtlDays(): int
    {
        return $this->draftTtlDays;
    }

    public function purgesDraftsOnSubmit(): bool
    {
        return $this->purgeDraftsOnSubmit;
    }

    public function autosaveEnabled(): bool
    {
        return $this->autosaveEnabled;
    }

    public function getAutosaveDriver(): string
    {
        return $this->autosaveDriver;
    }

    public function getAutosaveDebounceMs(): int
    {
        return $this->autosaveDebounceMs;
    }

    public function getAutosaveTtlHours(): int
    {
        return $this->autosaveTtlHours;
    }

    public function purgesAutosaveOnSubmit(): bool
    {
        return $this->purgeAutosaveOnSubmit;
    }

    public function hasOfflineQueue(): bool
    {
        return $this->autosaveOfflineQueue;
    }

    public function hasCrossTabSync(): bool
    {
        return $this->autosaveCrossTabSync;
    }

    public function isQueued(): bool
    {
        return $this->queuedEnabled;
    }

    public function isDeferred(): bool
    {
        return $this->deferredEnabled;
    }

    public function getDeferredScheduledForField(): ?string
    {
        return $this->deferredScheduledForField;
    }

    public function getDeferredQueue(): ?string
    {
        return $this->deferredQueue;
    }

    public function getDeferredConnection(): ?string
    {
        return $this->deferredConnection;
    }

    public function getDeferredMaxAttempts(): int
    {
        return $this->deferredMaxAttempts;
    }

    /**
     * @return list<int>
     */
    public function getDeferredBackoff(): array
    {
        return $this->deferredBackoff;
    }

    public function getDeferredTimeoutSeconds(): int
    {
        return $this->deferredTimeoutSeconds;
    }

    /**
     * @return list<class-string<SubmissionStepContract>|SubmissionStepContract|Closure(SubmissionContext, Closure): mixed|callable(SubmissionContext, Closure): mixed>
     */
    public function getPipelineSteps(): array
    {
        return $this->pipelineSteps;
    }

    public function isPipelineTransactional(): bool
    {
        return $this->pipelineTransactional;
    }

    /**
     * @return list<array{driver: string, config: array<string, mixed>}>
     */
    public function getDestinations(): array
    {
        return $this->destinations;
    }

    public function revisionsEnabled(): bool
    {
        return $this->revisionsEnabled;
    }

    public function getMaxRevisionsPerSubject(): int
    {
        return $this->revisionsMaxPerSubject;
    }

    public function templatesEnabled(): bool
    {
        return $this->templatesEnabled;
    }

    public function templatesAllowShared(): bool
    {
        return $this->templatesAllowShared;
    }

    public function getMaxTemplatesPerOwner(): int
    {
        return $this->templatesMaxPerOwner;
    }

    /**
     * @return array{enabled: bool, maxEntries: int, debounceMs: int}
     */
    public function getHistoryConfig(): array
    {
        return [
            'enabled' => $this->historyEnabled,
            'maxEntries' => $this->historyMaxEntries,
            'debounceMs' => $this->historyDebounceMs,
        ];
    }

    public function usesOptimisticLock(): bool
    {
        return $this->optimisticLockEnabled;
    }

    public function getOptimisticLockColumn(): string
    {
        return $this->optimisticLockColumn;
    }

    public function usesIdempotency(): bool
    {
        return $this->idempotencyEnabled;
    }

    /**
     * @return array{enabled: bool, submit: string|null, saveDraft: string|null, escape: 'auto'|'cancel'|false}
     */
    public function getShortcuts(): array
    {
        return [
            'enabled' => $this->shortcutsEnabled,
            'submit' => $this->shortcutsSubmit,
            'saveDraft' => $this->shortcutsSaveDraft,
            'escape' => $this->shortcutsEscape,
        ];
    }

    public function computedVariable(string $name, string $formula): static
    {
        $normalized = str_starts_with($name, '$') ? substr($name, 1) : $name;
        $namespaceRoot = strtolower(explode('.', $normalized, 2)[0]);

        if (
            in_array($namespaceRoot, self::RESERVED_VARIABLE_PREFIXES, true)
            || preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $normalized) !== 1
            || in_array($normalized, FormulaAst::FORBIDDEN_PATH_SEGMENTS, true)
        ) {
            throw new \InvalidArgumentException("Invalid or reserved computed variable name [{$name}].");
        }

        $this->computedVariables[$normalized] = $formula;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getComputedVariables(): array
    {
        return $this->computedVariables;
    }

    /**
     * @return class-string|null
     */
    public function getDtoClass(): ?string
    {
        return $this->dtoClass;
    }

    private static function resolveConfigRepository(): ?ConfigRepository
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return null;
        }

        return $container->make('config');
    }

    private static function readString(?ConfigRepository $repo, string $key, string $default): string
    {
        $value = $repo?->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private static function readInt(?ConfigRepository $repo, string $key, int $default): int
    {
        $value = $repo?->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private static function readBool(?ConfigRepository $repo, string $key, bool $default): bool
    {
        $value = $repo?->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private static function assertValidBulkKey(string $key, string $label): void
    {
        if (
            in_array($key, self::FORBIDDEN_BULK_KEYS, true)
            || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $key) !== 1
        ) {
            throw new \InvalidArgumentException("Invalid bulkEdit {$label} [{$key}].");
        }
    }

    /**
     * @return list<int>
     */
    private static function normalizeBackoff(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [10, 60, 300];
        }

        $normalized = [];
        foreach ($raw as $entry) {
            if (is_int($entry)) {
                $normalized[] = max(0, $entry);
            } elseif (is_numeric($entry)) {
                $normalized[] = max(0, (int) $entry);
            }
        }

        return $normalized !== [] ? $normalized : [10, 60, 300];
    }

    /**
     * @return 'auto'|'cancel'|false
     */
    private static function normalizeShortcutEscape(mixed $escape): string|false
    {
        return match ($escape) {
            'auto', 'cancel', false => $escape,
            default => throw new \InvalidArgumentException(
                sprintf(
                    "Invalid escape shortcut policy [%s]. Expected 'auto', 'cancel', or false.",
                    is_string($escape) ? $escape : get_debug_type($escape),
                ),
            ),
        };
    }
}
