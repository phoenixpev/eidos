<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Concerns;

use Carbon\CarbonInterval;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Branding\FormBranding;
use Eidos\Forms\Contracts\FormAccessGateContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\QuizAnswerKeyProviderContract;
use Eidos\Forms\Contracts\ServerConditionContract;
use Eidos\Forms\Documents\DocumentTemplate;
use Eidos\Forms\Duplicates\DuplicateCheck;
use Eidos\Forms\Enums\OversizePolicy;
use Eidos\Forms\Enums\ScanMode;
use Eidos\Forms\Experiments\ExperimentDefinition;
use Eidos\Forms\FilterPresets\FilterPresetDefinition;
use Eidos\Forms\Forms\Config\AvailabilityConfig;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Forms\Config\McpConfig;
use Eidos\Forms\Forms\Config\PartialCaptureConfig;
use Eidos\Forms\Forms\Config\SpamConfig;
use Eidos\Forms\Forms\Config\SubmissionConfig;
use Eidos\Forms\Headless\HeadlessConfig;
use Eidos\Forms\Logic\ContextVariable;
use Eidos\Forms\Logic\LookupTable;
use Eidos\Forms\Logic\NativeConstraintMode;
use Eidos\Forms\Logic\ServerConditionDefinition;
use Eidos\Forms\Logic\ServerConditionPending;
use Eidos\Forms\Notifications\NotificationRule;
use Eidos\Forms\Notifications\Receipt;
use Eidos\Forms\Offline\OfflineSchemaConfig;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\LawfulBasis;
use Eidos\Forms\Privacy\PrivacyConfig;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\SpecialCategoryCondition;
use Eidos\Forms\Quiz\AnswerReveal;
use Eidos\Forms\Quiz\AttemptScope;
use Eidos\Forms\Quiz\QuizConfig;
use Eidos\Forms\Quiz\QuizFeedback;
use Eidos\Forms\Quiz\QuizResultView;
use Eidos\Forms\Randomization\RandomizationConfig;
use Eidos\Forms\Randomization\SeedSource;
use Eidos\Forms\Reminders\DraftReminders;
use Eidos\Forms\Resume\GuestResumeConfig;
use Eidos\Forms\Signing\SigningEnvelope;
use Eidos\Forms\TaskList\TaskCompletion;
use Eidos\Forms\Timers\TimerAdjust;
use Eidos\Forms\Timers\TimerConfig;
use Eidos\Forms\Timers\TimerExpiry;
use Eidos\Forms\Timers\TimerExtension;
use Eidos\Forms\Timers\TimerPause;
use Eidos\Forms\Timers\TimerStart;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Illuminate\Container\Container as IlluminateContainer;
use InvalidArgumentException;

trait HasEnterpriseConfig
{
    protected ?SpamConfig $spamConfig = null;

    protected ?BotDetectionStack $botDetectionStack = null;

    protected bool $botDetectionDisabled = false;

    /** @var list<FormAccessGateContract> */
    protected array $accessGates = [];

    /** @var array<string, mixed> */
    protected array $moderationDefaults = [];

    /** @var list<DuplicateCheck> */
    protected array $duplicateChecks = [];

    protected ?PrivacyConfig $privacyConfig = null;

    /** @var list<RetentionPolicy> */
    protected array $retentionPolicies = [];

    /** @var array<string, mixed> */
    protected array $privacyDefaults = [];

    protected bool $pdfExportEnabled = false;

    protected ?string $pdfDriver = null;

    /** @var array<string, mixed> */
    protected array $pdfOptions = [];

    protected ?bool $telemetryEnabled = null;

    protected ?string $telemetryDriver = null;

    protected ?bool $cacheable = null;

    protected ?string $schemaDriver = null;

    protected ?AvailabilityConfig $availabilityConfig = null;

    protected bool $allowGuestLinks = false;

    protected bool $captureConsentSnapshot = false;

    protected bool $handoffEnabled = false;

    protected bool $allowAnonymousHandoffs = false;

    /** @var list<string> */
    protected array $handoffStages = [];

    protected bool $reviewsEnabled = false;

    protected ?Closure $canReviewResolver = null;

    protected bool $lockApprovedOnChangesRequested = true;

    protected bool $presenceEnabled = false;

    protected bool $presenceSoftLock = true;

    protected ?PartialCaptureConfig $partialCaptureConfig = null;

    protected ?McpConfig $mcpConfig = null;

    protected ?SubmissionConfig $submissionConfig = null;

    protected ?FileScanningConfig $fileScanningConfig = null;

    protected ?GuestResumeConfig $guestResumeConfig = null;

    /** @var list<NotificationRule> */
    protected array $notificationRules = [];

    protected ?Receipt $receiptConfig = null;

    /** @var array<string, ContextVariable|Closure|string|int|float|bool|array<int|string, mixed>|null> */
    protected array $contextVariables = [];

    /** @var array<int|string, string|Closure> */
    protected array $exposeUser = [];

    /** @var array<string, ServerConditionDefinition> */
    protected array $formServerConditions = [];

    /** @var array<string, LookupTable> */
    protected array $lookupTables = [];

    protected ?NativeConstraintMode $nativeConstraintsMode = null;

    protected ?bool $autocompleteHeuristics = null;

    protected ?QuizConfig $quizConfig = null;

    protected ?TimerConfig $timerConfig = null;

    protected ?RandomizationConfig $randomizationConfig = null;

    protected ?SubmissionWorkflow $workflow = null;

    /** @var list<DocumentTemplate> */
    protected array $documents = [];

    protected ?DraftReminders $draftReminders = null;

    /** @var list<SigningEnvelope> */
    protected array $signingEnvelopes = [];

    protected ?OfflineSchemaConfig $offlineConfig = null;

    protected ?string $inboxLabel = null;

    protected ?string $inboxAbility = null;

    /** @var list<string> */
    protected array $editWindowStatuses = [];

    protected ?string $editPage = null;

    protected bool $submissionLookupEnabled = false;

    protected ?TaskCompletion $taskListCompletion = null;

    /** @var list<string> */
    protected array $taskListHiddenTasks = [];

    protected bool $checkAnswersPerTask = false;

    protected bool $blankPrintable = false;

    protected bool $blankPrintablePublic = false;

    protected bool $embeddable = false;

    /** @var array<string, mixed> */
    protected array $embedConfig = [];

    protected ?FormBranding $branding = null;

    /** @var list<string> */
    protected array $availableLocales = [];

    /** @var list<FilterPresetDefinition|array<string, mixed>> */
    protected array $systemFilterPresets = [];

    protected ?bool $allowSharedFilterPresets = null;

    protected ?HeadlessConfig $headlessConfig = null;

    protected bool $analyticsEnabled = true;

    /** @var list<string> */
    protected array $analyticsExcludeFields = [];

    /** @var array<string, ExperimentDefinition> */
    protected array $experiments = [];

    protected ?bool $aiEnabled = null;

    /** @var list<PiiCategoryContract|string> */
    protected array $aiAllowCategories = [];

    /**
     * @deprecated Use {@see self::botDetection()} (E04) instead.
     *
     * @param  string|array<array-key, string>  $drivers
     * @param  array<string, mixed>  $overrides
     */
    public function spamProtection(string|array $drivers, ?string $failureMode = null, array $overrides = []): static
    {
        $this->spamConfig = SpamConfig::make($drivers, $failureMode, $overrides);

        return $this;
    }

    public function getSpamConfig(): ?SpamConfig
    {
        return $this->spamConfig;
    }

    /**
     * @return list<string>
     */
    public function getSpamDrivers(): array
    {
        return $this->spamConfig !== null ? $this->spamConfig->drivers : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSpamOverrides(): array
    {
        return $this->spamConfig !== null ? $this->spamConfig->effectiveOverrides() : [];
    }

    public function hasSpamProtection(): bool
    {
        return $this->spamConfig !== null && $this->spamConfig->hasActiveDrivers();
    }

    /**
     * @param  BotDetectionStack|Closure(BotDetectionStack): void  $stack
     */
    public function botDetection(BotDetectionStack|Closure $stack): static
    {
        if ($stack instanceof Closure) {
            $instance = BotDetectionStack::make();
            $stack($instance);
            $this->botDetectionStack = $instance;
        } else {
            $this->botDetectionStack = $stack;
        }

        $this->botDetectionDisabled = false;

        return $this;
    }

    public function withoutBotDetection(bool $disabled = true): static
    {
        $this->botDetectionDisabled = $disabled;
        if ($disabled) {
            $this->botDetectionStack = null;
        }

        return $this;
    }

    public function isBotDetectionDisabled(): bool
    {
        return $this->botDetectionDisabled;
    }

    public function getBotDetectionStack(): ?BotDetectionStack
    {
        return $this->botDetectionStack;
    }

    /**
     * @param  FormAccessGateContract|array<array-key, FormAccessGateContract>  ...$gates
     */
    public function access(FormAccessGateContract|array ...$gates): static
    {
        $normalized = [];
        foreach ($gates as $entry) {
            if (is_array($entry)) {
                foreach ($entry as $gate) {
                    $normalized[] = $gate;
                }

                continue;
            }

            $normalized[] = $entry;
        }

        $this->accessGates = $normalized;

        return $this;
    }

    /**
     * @return list<FormAccessGateContract>
     */
    public function getAccessGates(): array
    {
        return $this->accessGates;
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function moderation(array $defaults): static
    {
        $this->moderationDefaults = $defaults;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getModerationDefaults(): array
    {
        return $this->moderationDefaults;
    }

    /**
     * @param  DuplicateCheck|array<array-key, DuplicateCheck>  ...$checks
     */
    public function duplicateCheck(DuplicateCheck|array ...$checks): static
    {
        foreach ($checks as $entry) {
            if (is_array($entry)) {
                foreach ($entry as $check) {
                    $this->duplicateChecks[] = $check;
                }

                continue;
            }

            $this->duplicateChecks[] = $entry;
        }

        return $this;
    }

    /**
     * @return list<DuplicateCheck>
     */
    public function getDuplicateChecks(): array
    {
        return $this->duplicateChecks;
    }

    public function privacy(
        PrivacyConfig|string|null $purpose = null,
        LawfulBasis|string|null $lawfulBasis = null,
        SpecialCategoryCondition|string|null $specialCategoryCondition = null,
        ErasureStrategy|string $erasure = ErasureStrategy::Delete,
        ?string $controller = null,
    ): static {
        $this->privacyConfig = $purpose instanceof PrivacyConfig
            ? $purpose
            : PrivacyConfig::make(
                purpose: $purpose,
                lawfulBasis: $lawfulBasis,
                specialCategoryCondition: $specialCategoryCondition,
                erasure: $erasure,
                controller: $controller,
            );

        return $this;
    }

    public function getPrivacyConfig(): ?PrivacyConfig
    {
        return $this->privacyConfig;
    }

    /**
     * @param  RetentionPolicy|array<array-key, RetentionPolicy>  ...$policies
     */
    public function retention(RetentionPolicy|array ...$policies): static
    {
        $normalized = [];
        foreach ($policies as $entry) {
            if (is_array($entry)) {
                foreach ($entry as $policy) {
                    $normalized[] = $policy;
                }

                continue;
            }

            $normalized[] = $entry;
        }

        $this->retentionPolicies = $normalized;

        return $this;
    }

    /**
     * @return list<RetentionPolicy>
     */
    public function getRetentionPolicies(): array
    {
        return $this->retentionPolicies;
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function privacyDefaults(array $defaults): static
    {
        $this->privacyDefaults = $defaults;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPrivacyDefaults(): array
    {
        return $this->privacyDefaults;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function pdfExport(bool $enabled = true, ?string $driver = null, array $options = []): static
    {
        if ($driver !== null && trim($driver) === '') {
            throw new InvalidArgumentException('PDF driver name cannot be empty.');
        }

        $this->pdfExportEnabled = $enabled;
        $this->pdfDriver = $driver !== null ? trim($driver) : null;
        $this->pdfOptions = $options;

        return $this;
    }

    public function isPdfExportEnabled(): bool
    {
        return $this->pdfExportEnabled;
    }

    public function getPdfDriver(): ?string
    {
        return $this->pdfDriver;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPdfOptions(): array
    {
        return $this->pdfOptions;
    }

    public function telemetry(bool $enabled = true, ?string $driver = null): static
    {
        if ($driver !== null && trim($driver) === '') {
            throw new InvalidArgumentException('Telemetry driver name cannot be empty.');
        }

        $this->telemetryEnabled = $enabled;
        $this->telemetryDriver = $driver !== null ? trim($driver) : null;

        return $this;
    }

    public function isTelemetryEnabled(): bool
    {
        return $this->telemetryEnabled === true;
    }

    public function getTelemetryEnabledOverride(): ?bool
    {
        return $this->telemetryEnabled;
    }

    public function getTelemetryDriver(): ?string
    {
        return $this->telemetryDriver;
    }

    public function cacheable(bool $enabled = true): static
    {
        $this->cacheable = $enabled;

        return $this;
    }

    public function isCacheable(): bool
    {
        return $this->cacheable === true;
    }

    public function getCacheableOverride(): ?bool
    {
        return $this->cacheable;
    }

    public function schemaDriver(?string $driver): static
    {
        if ($driver !== null && trim($driver) === '') {
            throw new InvalidArgumentException('Schema driver name cannot be empty.');
        }

        $this->schemaDriver = $driver !== null ? trim($driver) : null;

        return $this;
    }

    public function getSchemaDriver(): ?string
    {
        return $this->schemaDriver;
    }

    public function availableBetween(?DateTimeInterface $opensAt, ?DateTimeInterface $closesAt): static
    {
        $opens = $opensAt !== null ? DateTimeImmutable::createFromInterface($opensAt) : null;
        $closes = $closesAt !== null ? DateTimeImmutable::createFromInterface($closesAt) : null;
        $this->availabilityConfig = ($this->availabilityConfig ?? new AvailabilityConfig)->withWindow($opens, $closes);

        return $this;
    }

    public function maxSubmissions(?int $max, string $scope = AvailabilityConfig::SCOPE_GLOBAL): static
    {
        $this->availabilityConfig = ($this->availabilityConfig ?? new AvailabilityConfig)->withMaxSubmissions($max, $scope);

        return $this;
    }

    public function closedView(string $title, string $message): static
    {
        $this->availabilityConfig = ($this->availabilityConfig ?? new AvailabilityConfig)->withClosedView($title, $message);

        return $this;
    }

    public function getAvailabilityConfig(): ?AvailabilityConfig
    {
        return $this->availabilityConfig;
    }

    public function allowGuestLinks(bool $allow = true): static
    {
        $this->allowGuestLinks = $allow;

        return $this;
    }

    public function allowsGuestLinks(): bool
    {
        return $this->allowGuestLinks;
    }

    public function captureConsentSnapshot(bool $enabled = true): static
    {
        $this->captureConsentSnapshot = $enabled;

        return $this;
    }

    public function capturesConsentSnapshot(): bool
    {
        return $this->captureConsentSnapshot;
    }

    /**
     * @param  list<string>  $stages
     */
    public function handoff(bool $enabled = true, array $stages = [], bool $allowAnonymous = false): static
    {
        $this->handoffEnabled = $enabled;
        $this->allowAnonymousHandoffs = $allowAnonymous;

        $normalized = [];
        foreach ($stages as $stage) {
            $trimmed = trim($stage);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }
        $this->handoffStages = $normalized;

        return $this;
    }

    public function handoffEnabled(): bool
    {
        return $this->handoffEnabled;
    }

    public function allowsAnonymousHandoffs(): bool
    {
        return $this->allowAnonymousHandoffs;
    }

    /**
     * @return list<string>
     */
    public function getHandoffStages(): array
    {
        return $this->handoffStages;
    }

    public function reviews(
        bool $enabled = true,
        ?Closure $canReview = null,
        ?bool $lockApprovedOnChangesRequested = null,
    ): static {
        $this->reviewsEnabled = $enabled;
        $this->canReviewResolver = $canReview;
        $this->lockApprovedOnChangesRequested = $lockApprovedOnChangesRequested
            ?? $this->readEnterpriseConfigBool('form-builder.reviews.lock_approved_on_changes_requested', true);

        return $this;
    }

    public function reviewsEnabled(): bool
    {
        return $this->reviewsEnabled;
    }

    /**
     * @param  array<string, mixed>  $authContext
     */
    public function canReview(array $authContext): bool
    {
        if (! $this->reviewsEnabled || $this->canReviewResolver === null) {
            return false;
        }

        return (bool) ($this->canReviewResolver)($authContext);
    }

    public function locksApprovedOnChangesRequested(): bool
    {
        return $this->lockApprovedOnChangesRequested;
    }

    public function presence(bool $enabled = true, bool $softLock = true): static
    {
        $this->presenceEnabled = $enabled;
        $this->presenceSoftLock = $softLock;

        return $this;
    }

    public function presenceEnabled(): bool
    {
        return $this->presenceEnabled;
    }

    public function presenceSoftLockEnabled(): bool
    {
        return $this->presenceSoftLock;
    }

    /**
     * @param  list<string>  $fields
     */
    public function partialCapture(
        bool $enabled = true,
        ?int $ttlDays = null,
        array $fields = [],
        bool $onStepChange = true,
        bool $onBlur = false,
    ): static {
        $resolvedTtlDays = $ttlDays
            ?? $this->readEnterpriseConfigInt('form-builder.partial_capture.ttl_days', 14);

        $this->partialCaptureConfig = new PartialCaptureConfig(
            enabled: $enabled,
            ttlDays: $resolvedTtlDays,
            fields: $fields,
            onStepChange: $onStepChange,
            onBlur: $onBlur,
        );

        return $this;
    }

    public function getPartialCaptureConfig(): ?PartialCaptureConfig
    {
        return $this->partialCaptureConfig;
    }

    public function exposeToMcp(bool $enabled = true, ?string $description = null): static
    {
        $this->mcpConfig = new McpConfig(
            enabled: $enabled,
            description: $description,
        );

        return $this;
    }

    public function isExposedToMcp(): bool
    {
        return $this->mcpConfig !== null && $this->mcpConfig->enabled;
    }

    public function getMcpDescription(): ?string
    {
        return $this->mcpConfig?->description;
    }

    public function getMcpConfig(): McpConfig
    {
        return $this->mcpConfig ?? new McpConfig;
    }

    public function storeSubmissions(
        bool|SubmissionConfig $enabled = true,
        ?string $referencePrefix = null,
        bool $storePayload = true,
        ?string $guestEmailField = null,
    ): static {
        $this->submissionConfig = $enabled instanceof SubmissionConfig
            ? $enabled
            : new SubmissionConfig(
                enabled: $enabled,
                referencePrefix: $referencePrefix,
                storePayload: $storePayload,
                guestEmailField: $guestEmailField,
            );

        return $this;
    }

    public function getSubmissionConfig(): ?SubmissionConfig
    {
        return $this->submissionConfig;
    }

    public function fileScanning(
        bool|FileScanningConfig $enabled = true,
        ?string $driver = null,
        ScanMode|string|null $mode = null,
        ?int $syncMaxBytes = null,
        ?int $timeoutSeconds = null,
        ?string $queue = null,
        ?int $maxAttempts = null,
        ?bool $requireClean = null,
        ?string $onError = null,
        OversizePolicy|string|null $onOversize = null,
        ?string $scanOn = null,
        ?int $rescanAfterMinutes = null,
        ?int $promotionWaitSeconds = null,
    ): static {
        $this->fileScanningConfig = $enabled instanceof FileScanningConfig
            ? $enabled
            : FileScanningConfig::make(
                enabled: $enabled,
                driver: $driver,
                mode: $mode,
                syncMaxBytes: $syncMaxBytes,
                timeoutSeconds: $timeoutSeconds,
                queue: $queue,
                maxAttempts: $maxAttempts,
                requireClean: $requireClean,
                onError: $onError,
                onOversize: $onOversize,
                scanOn: $scanOn,
                rescanAfterMinutes: $rescanAfterMinutes,
                promotionWaitSeconds: $promotionWaitSeconds,
            );

        return $this;
    }

    public function getFileScanningConfig(): ?FileScanningConfig
    {
        return $this->fileScanningConfig;
    }

    public function guestResume(
        GuestResumeConfig|bool $enabled = true,
        string|int|null $ttl = null,
        ?string $returnUrl = null,
        bool $askReminderConsent = true,
        ?string $prefillEmailField = null,
    ): static {
        $this->guestResumeConfig = $enabled instanceof GuestResumeConfig
            ? $enabled
            : GuestResumeConfig::make(
                enabled: $enabled,
                ttl: $ttl,
                returnUrl: $returnUrl,
                askReminderConsent: $askReminderConsent,
                prefillEmailField: $prefillEmailField,
            );

        return $this;
    }

    public function getGuestResumeConfig(): ?GuestResumeConfig
    {
        return $this->guestResumeConfig;
    }

    /**
     * @param  list<NotificationRule>  $rules
     */
    public function notifications(array $rules): static
    {
        $this->notificationRules = $rules;

        return $this;
    }

    public function notification(NotificationRule $rule): static
    {
        $this->notificationRules[] = $rule;

        return $this;
    }

    /**
     * @return list<NotificationRule>
     */
    public function getNotificationRules(): array
    {
        return $this->notificationRules;
    }

    public function receipt(Receipt|bool|null $receipt): static
    {
        if ($receipt === false || $receipt === null) {
            $this->receiptConfig = null;
        } elseif ($receipt === true) {
            $this->receiptConfig = Receipt::make();
        } else {
            $this->receiptConfig = $receipt;
        }

        return $this;
    }

    public function getReceipt(): ?Receipt
    {
        return $this->receiptConfig;
    }

    /**
     * @param  array<string, ContextVariable|Closure|string|int|float|bool|array<int|string, mixed>|null>  $variables
     */
    public function contextVariables(array $variables): static
    {
        foreach ($variables as $key => $definition) {
            $this->contextVariables[$key] = $definition;
        }

        return $this;
    }

    /**
     * @return array<string, ContextVariable|Closure|string|int|float|bool|array<int|string, mixed>|null>
     */
    public function getContextVariables(): array
    {
        return $this->contextVariables;
    }

    /**
     * @param  array<int|string, string|Closure>  $fields
     */
    public function exposeUser(array $fields): static
    {
        $this->exposeUser = $fields;

        return $this;
    }

    /**
     * @return array<int|string, string|Closure>
     */
    public function getExposeUser(): array
    {
        return $this->exposeUser;
    }

    /**
     * @param  Closure|class-string<ServerConditionContract>|ServerConditionContract  $handler
     * @param  list<string>  $dependsOn
     */
    public function serverCondition(
        string $key,
        Closure|string|ServerConditionContract $handler,
        array $dependsOn = [],
        int $debounceMs = 300,
        ServerConditionPending|string $pending = ServerConditionPending::KeepLast,
        ?int $cacheFor = null,
        ?string $scope = null,
    ): static {
        $resolvedPending = $pending instanceof ServerConditionPending
            ? $pending
            : ServerConditionPending::from($pending);

        $this->formServerConditions[$key] = new ServerConditionDefinition(
            key: $key,
            handler: $handler,
            dependsOn: $dependsOn,
            debounceMs: max(0, $debounceMs),
            pending: $resolvedPending,
            cacheFor: $cacheFor,
            scope: $scope,
        );

        return $this;
    }

    /**
     * @return array<string, ServerConditionDefinition>
     */
    public function getServerConditions(): array
    {
        return $this->formServerConditions;
    }

    public function lookupTable(string $name, LookupTable $table): static
    {
        $this->lookupTables[$name] = $table;

        return $this;
    }

    /**
     * @return array<string, LookupTable>
     */
    public function getLookupTables(): array
    {
        return $this->lookupTables;
    }

    public function nativeConstraints(
        NativeConstraintMode|string $mode = NativeConstraintMode::Hints,
        ?bool $autocompleteHeuristics = null,
    ): static {
        $this->nativeConstraintsMode = $mode instanceof NativeConstraintMode
            ? $mode
            : NativeConstraintMode::from($mode);

        if ($autocompleteHeuristics !== null) {
            $this->autocompleteHeuristics = $autocompleteHeuristics;
        }

        return $this;
    }

    public function getNativeConstraintsMode(): NativeConstraintMode
    {
        if ($this->nativeConstraintsMode !== null) {
            return $this->nativeConstraintsMode;
        }

        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.logic.native_constraints.mode', 'hints');
            if (is_string($raw)) {
                $parsed = NativeConstraintMode::tryFrom($raw);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }

        return NativeConstraintMode::Hints;
    }

    public function usesAutocompleteHeuristics(): bool
    {
        if ($this->autocompleteHeuristics !== null) {
            return $this->autocompleteHeuristics;
        }

        return $this->readEnterpriseConfigBool('form-builder.logic.native_constraints.autocomplete_heuristics', true);
    }

    /**
     * @param  class-string<QuizAnswerKeyProviderContract>|QuizAnswerKeyProviderContract|null  $answerKey
     */
    public function quiz(
        QuizConfig|bool $enabled = true,
        ?float $passMark = null,
        QuizFeedback|string $feedback = QuizFeedback::AfterSubmit,
        AnswerReveal|string $reveal = AnswerReveal::Never,
        ?int $attempts = null,
        AttemptScope|string $attemptScope = AttemptScope::Session,
        ?CarbonInterval $retryAfter = null,
        ?string $scoreFormula = null,
        QuizResultView|string $resultView = QuizResultView::Detailed,
        bool $showPoints = true,
        bool $allowNegative = false,
        string|QuizAnswerKeyProviderContract|null $answerKey = null,
        bool $formClosed = false,
    ): static {
        if ($enabled === false) {
            $this->quizConfig = null;

            return $this;
        }

        $this->quizConfig = $enabled instanceof QuizConfig
            ? $enabled
            : new QuizConfig(
                passMark: $passMark,
                feedback: is_string($feedback) ? QuizFeedback::from($feedback) : $feedback,
                reveal: is_string($reveal) ? AnswerReveal::from($reveal) : $reveal,
                attempts: $attempts,
                attemptScope: is_string($attemptScope) ? AttemptScope::from($attemptScope) : $attemptScope,
                retryAfter: $retryAfter,
                scoreFormula: $scoreFormula,
                resultView: is_string($resultView) ? QuizResultView::from($resultView) : $resultView,
                showPoints: $showPoints,
                allowNegative: $allowNegative,
                answerKey: $answerKey,
                formClosed: $formClosed,
            );

        return $this;
    }

    public function getQuizConfig(): ?QuizConfig
    {
        return $this->quizConfig;
    }

    /**
     * @param  list<int>|null  $warnAt
     */
    public function timeLimit(
        TimerConfig|int $minutes,
        TimerStart|string $startOn = TimerStart::StartButton,
        TimerExpiry|string $onExpire = TimerExpiry::AutoSubmit,
        ?int $grace = null,
        ?array $warnAt = null,
        bool $essential = false,
        ?TimerExtension $extendable = null,
        ?TimerAdjust $adjustable = null,
        ?TimerPause $pausable = null,
        ?Closure $multiplierUsing = null,
        ?int $lockSubmitWindowSeconds = null,
    ): static {
        $this->timerConfig = $minutes instanceof TimerConfig
            ? $minutes
            : new TimerConfig(
                minutes: $minutes,
                startOn: is_string($startOn) ? TimerStart::from($startOn) : $startOn,
                onExpire: is_string($onExpire) ? TimerExpiry::from($onExpire) : $onExpire,
                grace: $grace,
                warnAt: $warnAt,
                essential: $essential,
                extendable: $extendable,
                adjustable: $adjustable,
                pausable: $pausable,
                multiplierUsing: $multiplierUsing,
                lockSubmitWindowSeconds: $lockSubmitWindowSeconds,
            );

        return $this;
    }

    public function getTimerConfig(): ?TimerConfig
    {
        return $this->timerConfig;
    }

    public function randomization(
        RandomizationConfig|SeedSource|string $seedSource = SeedSource::PerRespondent,
        ?int $fixedSeed = null,
        int $seedVersion = 1,
    ): static {
        $this->randomizationConfig = $seedSource instanceof RandomizationConfig
            ? $seedSource
            : new RandomizationConfig(
                seedSource: is_string($seedSource) ? SeedSource::from($seedSource) : $seedSource,
                fixedSeed: $fixedSeed,
                seedVersion: $seedVersion,
            );

        return $this;
    }

    public function getRandomizationConfig(): ?RandomizationConfig
    {
        return $this->randomizationConfig;
    }

    public function workflow(SubmissionWorkflow $workflow): static
    {
        $this->workflow = $workflow;

        return $this;
    }

    public function getWorkflow(): ?SubmissionWorkflow
    {
        return $this->workflow;
    }

    /**
     * @param  list<DocumentTemplate>  $templates
     */
    public function documents(array $templates): static
    {
        $this->documents = $templates;

        return $this;
    }

    /**
     * @return list<DocumentTemplate>
     */
    public function getDocuments(): array
    {
        return $this->documents;
    }

    public function draftReminders(?DraftReminders $reminders): static
    {
        $this->draftReminders = $reminders;

        return $this;
    }

    public function getDraftReminders(): ?DraftReminders
    {
        return $this->draftReminders;
    }

    /**
     * @param  list<SigningEnvelope>  $envelopes
     */
    public function signingEnvelopes(array $envelopes): static
    {
        $this->signingEnvelopes = $envelopes;

        return $this;
    }

    /**
     * @return list<SigningEnvelope>
     */
    public function getSigningEnvelopes(): array
    {
        return $this->signingEnvelopes;
    }

    /**
     * @param  OfflineSchemaConfig|array<string, mixed>|bool  $config
     */
    public function offline(OfflineSchemaConfig|array|bool $config): static
    {
        if ($config === false) {
            $this->offlineConfig = null;

            return $this;
        }

        if ($config instanceof OfflineSchemaConfig) {
            $this->offlineConfig = $config;

            return $this;
        }

        $options = is_array($config) ? $config : [];
        $options['enabled'] = array_key_exists('enabled', $options) ? ($options['enabled'] === true) : true;

        $this->offlineConfig = OfflineSchemaConfig::fromConfig(
            formKey: $this->formId,
            options: $options,
            routePrefix: $this->routePrefix,
            formEndpointUrl: $this->endpointUrl !== '' ? $this->endpointUrl : null,
        );

        return $this;
    }

    public function getOfflineConfig(): ?OfflineSchemaConfig
    {
        return $this->offlineConfig;
    }

    public function inboxLabel(?string $label): static
    {
        $this->inboxLabel = $label !== null && trim($label) !== '' ? trim($label) : null;

        return $this;
    }

    public function getInboxLabel(): ?string
    {
        return $this->inboxLabel;
    }

    public function inboxAbility(?string $ability): static
    {
        $this->inboxAbility = $ability !== null && trim($ability) !== '' ? trim($ability) : null;

        return $this;
    }

    public function getInboxAbility(): ?string
    {
        return $this->inboxAbility;
    }

    /**
     * @param  list<string>  $statuses
     */
    public function editWindowStatuses(array $statuses): static
    {
        $normalized = [];
        foreach ($statuses as $status) {
            $trimmed = trim($status);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }
        $this->editWindowStatuses = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getEditWindowStatuses(): array
    {
        return $this->editWindowStatuses;
    }

    public function editPage(?string $page): static
    {
        $this->editPage = $page !== null && trim($page) !== '' ? trim($page) : null;

        return $this;
    }

    public function getEditPage(): ?string
    {
        return $this->editPage;
    }

    public function submissionLookup(bool $enabled = true): static
    {
        $this->submissionLookupEnabled = $enabled;

        return $this;
    }

    public function isSubmissionLookupEnabled(): bool
    {
        return $this->submissionLookupEnabled;
    }

    public function taskListCompletion(TaskCompletion|string $completion): static
    {
        $this->taskListCompletion = $completion instanceof TaskCompletion
            ? $completion
            : TaskCompletion::from(strtolower(trim($completion)));

        return $this;
    }

    public function getTaskListCompletion(): ?TaskCompletion
    {
        return $this->taskListCompletion;
    }

    /**
     * @param  list<string>  $tasks
     */
    public function taskListHiddenTasks(array $tasks): static
    {
        $this->taskListHiddenTasks = array_values(array_filter(array_map('trim', $tasks), static fn (string $t): bool => $t !== ''));

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getTaskListHiddenTasks(): array
    {
        return $this->taskListHiddenTasks;
    }

    public function checkAnswersPerTask(bool $enabled = true): static
    {
        $this->checkAnswersPerTask = $enabled;

        return $this;
    }

    public function shouldCheckAnswersPerTask(): bool
    {
        return $this->checkAnswersPerTask;
    }

    public function blankPrintable(bool $enabled = true, bool $public = false): static
    {
        $this->blankPrintable = $enabled;
        $this->blankPrintablePublic = $enabled && $public;

        return $this;
    }

    public function isBlankPrintable(): bool
    {
        return $this->blankPrintable;
    }

    public function isBlankPrintablePublic(): bool
    {
        return $this->blankPrintablePublic;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function embeddable(bool $enabled = true, array $config = []): static
    {
        $this->embeddable = $enabled;
        $this->embedConfig = $enabled ? $config : [];

        return $this;
    }

    public function isEmbeddable(): bool
    {
        return $this->embeddable;
    }

    /**
     * @return array<string, mixed>
     */
    public function getEmbedConfig(): array
    {
        return $this->embedConfig;
    }

    public function branding(?FormBranding $branding): static
    {
        $this->branding = $branding;

        return $this;
    }

    public function getBranding(): ?FormBranding
    {
        return $this->branding;
    }

    /**
     * @param  list<string>  $locales
     */
    public function availableLocales(array $locales): static
    {
        $normalized = [];
        foreach ($locales as $locale) {
            $trimmed = trim($locale);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }
        $this->availableLocales = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAvailableLocales(): array
    {
        return $this->availableLocales;
    }

    /**
     * @param  list<FilterPresetDefinition|array<string, mixed>>  $presets
     */
    public function systemFilterPresets(array $presets): static
    {
        $this->systemFilterPresets = $presets;

        return $this;
    }

    /**
     * @return list<FilterPresetDefinition|array<string, mixed>>
     */
    public function getSystemFilterPresets(): array
    {
        return $this->systemFilterPresets;
    }

    public function allowSharedFilterPresets(?bool $allow): static
    {
        $this->allowSharedFilterPresets = $allow;

        return $this;
    }

    public function allowsSharedFilterPresets(): ?bool
    {
        return $this->allowSharedFilterPresets;
    }

    /**
     * @param  list<string>  $abilities
     */
    public function headless(
        HeadlessConfig|bool $enabled = true,
        ?string $guard = null,
        array $abilities = [],
        bool $guest = false,
        ?Closure $subjectResolver = null,
    ): static {
        if ($enabled instanceof HeadlessConfig) {
            $this->headlessConfig = $enabled;

            return $this;
        }

        $resolvedGuard = $guard !== null && trim($guard) !== '' ? trim($guard) : 'sanctum';
        $this->headlessConfig = new HeadlessConfig(
            enabled: $enabled,
            guard: $resolvedGuard,
            abilities: $abilities,
            guest: $guest,
            subjectResolver: $subjectResolver,
        );

        return $this;
    }

    public function getHeadlessConfig(): ?HeadlessConfig
    {
        return $this->headlessConfig;
    }

    public function isHeadlessEnabled(): bool
    {
        return $this->headlessConfig !== null && $this->headlessConfig->enabled;
    }

    /**
     * @param  list<string>  $excludeFields
     */
    public function analytics(bool $enabled = true, array $excludeFields = []): static
    {
        $this->analyticsEnabled = $enabled;
        $this->analyticsExcludeFields = array_values(array_filter(array_map('trim', $excludeFields), static fn (string $f): bool => $f !== ''));

        return $this;
    }

    public function isAnalyticsEnabled(): bool
    {
        return $this->analyticsEnabled;
    }

    /**
     * @return list<string>
     */
    public function getAnalyticsExcludeFields(): array
    {
        return $this->analyticsExcludeFields;
    }

    public function experiment(ExperimentDefinition $definition): static
    {
        $this->experiments[$definition->key] = $definition;

        return $this;
    }

    /**
     * @return array<string, ExperimentDefinition>
     */
    public function getExperiments(): array
    {
        return $this->experiments;
    }

    /**
     * @param  list<PiiCategoryContract|string>  $allowCategories
     */
    public function ai(bool $enabled = true, array $allowCategories = []): static
    {
        $this->aiEnabled = $enabled;
        $this->aiAllowCategories = $allowCategories;

        return $this;
    }

    public function isAiEnabled(): ?bool
    {
        return $this->aiEnabled;
    }

    /**
     * @return list<PiiCategoryContract|string>
     */
    public function getAiAllowCategories(): array
    {
        return $this->aiAllowCategories;
    }

    private function readEnterpriseConfigBool(string $key, bool $default): bool
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function readEnterpriseConfigInt(string $key, int $default): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }
}
