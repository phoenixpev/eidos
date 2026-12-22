<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Concerns;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Contracts\FormAccessGateContract;
use Eidos\Forms\Duplicates\DuplicateCheck;
use Eidos\Forms\Enums\OversizePolicy;
use Eidos\Forms\Enums\ScanMode;
use Eidos\Forms\Forms\Config\AvailabilityConfig;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Forms\Config\McpConfig;
use Eidos\Forms\Forms\Config\PartialCaptureConfig;
use Eidos\Forms\Forms\Config\SpamConfig;
use Eidos\Forms\Forms\Config\SubmissionConfig;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\LawfulBasis;
use Eidos\Forms\Privacy\PrivacyConfig;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Privacy\SpecialCategoryCondition;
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
