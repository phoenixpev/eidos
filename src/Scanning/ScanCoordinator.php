<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\FileScannerContract;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Enums\OversizePolicy;
use Eidos\Forms\Enums\ScanMode;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\ScannerUnhealthy;
use Eidos\Forms\Events\UploadQuarantined;
use Eidos\Forms\Events\UploadScanBypassed;
use Eidos\Forms\Events\UploadScanFailed;
use Eidos\Forms\Events\UploadScanned;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Exceptions\InvalidUploadTransitionException;
use Eidos\Forms\Exceptions\UploadScanBlockedException;
use Eidos\Forms\Forms\Config\FileScanningConfig;
use Eidos\Forms\Jobs\ScanTempUploadJob;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

final class ScanCoordinator
{
    public const string RESCAN_NOT_ALLOWED_ERROR = 'rescan_not_allowed';

    private const int DEFAULT_SYNC_MAX_BYTES = 10_485_760;

    private const int DEFAULT_TIMEOUT_SECONDS = 30;

    private const int DEFAULT_MAX_ATTEMPTS = 3;

    private const int DEFAULT_RESCAN_AFTER_MINUTES = 1440;

    private const int DEFAULT_PROMOTION_WAIT_SECONDS = 5;

    private const int MAX_PROMOTION_WAIT_SECONDS = 10;

    private const int PROMOTION_POLL_INTERVAL_MICROSECONDS = 200_000;

    private const int UNHEALTHY_THRESHOLD = 3;

    private const int UNHEALTHY_WINDOW_SECONDS = 60;

    /**
     * @var list<string>
     */
    private const array DAEMON_FAILURE_REASONS = [
        'connection_refused',
        'timeout',
        'connection_error',
    ];

    private const int MAX_SCAN_ATTEMPTS_COLUMN = 255;

    private const int MAX_DRIVER_LENGTH = 64;

    private const int MAX_ENGINE_VERSION_LENGTH = 128;

    private const string DEFAULT_QUARANTINE_DISK = 'local';

    private const string DEFAULT_QUARANTINE_DIRECTORY = 'form-builder/quarantine';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private readonly Container $container;

    public function __construct(
        private readonly FileScannerManager $scanners,
        private readonly TempUploadRepositoryContract $ledger,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Determine whether file scanning is enabled under the effective configuration.
     *
     * @param  array<string, mixed>|null  $overrides
     */
    public function isEnabled(?FileScanningConfig $config = null, ?array $overrides = null): bool
    {
        return $this->resolveSettings($config, $overrides)['enabled'];
    }

    /**
     * Orchestrate scanning immediately after a temporary upload ledger row is created.
     *
     * @param  array<string, mixed>|null  $overrides
     */
    public function handleUploaded(
        TempUpload $upload,
        ?FileScanningConfig $config = null,
        ?array $overrides = null,
    ): TempUpload {
        $settings = $this->resolveSettings($config, $overrides);
        if (! $settings['enabled']) {
            return $upload;
        }

        if ($settings['scan_on'] === 'promotion') {
            return $upload;
        }

        if ($upload->status !== TempUploadStatus::Uploaded) {
            return $upload;
        }

        $scanner = $this->resolveScanner($settings);
        if ($scanner->name() === 'null') {
            return $this->handleNullScanner($upload, $settings);
        }

        $shouldScanSync = $settings['mode'] === ScanMode::Sync
            || ($settings['mode'] === ScanMode::Auto && $upload->size <= $settings['sync_max_bytes']);

        $scanning = $this->ledger->transition($upload, TempUploadStatus::Scanning, [
            'scan_driver' => $this->truncate($scanner->name(), self::MAX_DRIVER_LENGTH),
            'scan_status' => 'pending',
        ]);

        if (! $shouldScanSync) {
            $this->dispatchScanJob($scanning, $settings, $overrides);

            return $scanning;
        }

        $attempt = $this->clampAttempts($scanning->scan_attempts + 1);
        $outcome = $this->executeAndApply(
            upload: $scanning,
            settings: $settings,
            attempt: $attempt,
            canReleaseForRetry: false,
        );

        return $outcome['upload'] ?? $scanning;
    }

    /**
     * Execute a single scan attempt for a queued job, signaling whether the job should retry.
     *
     * @param  array<string, mixed>|null  $overrides
     * @return array{upload: TempUpload|null, retry: bool}
     */
    public function runScanAttempt(
        TempUpload $upload,
        ?array $overrides,
        int $attempt,
        bool $canReleaseForRetry,
        ?FileScanningConfig $config = null,
    ): array {
        $settings = $this->resolveSettings($config, $overrides);
        $current = $this->findByIdAndTenant($upload->id, $upload->tenant_id);
        if ($current === null) {
            return ['upload' => null, 'retry' => false];
        }

        if (in_array($current->status, [
            TempUploadStatus::Deleted,
            TempUploadStatus::Expired,
            TempUploadStatus::Promoted,
            TempUploadStatus::Quarantined,
            TempUploadStatus::Rejected,
            TempUploadStatus::Clean,
        ], true)) {
            return ['upload' => $current, 'retry' => false];
        }

        if ($current->status === TempUploadStatus::Infected) {
            try {
                return $this->quarantineUpload(
                    upload: $current,
                    result: ScanResult::infected(
                        signatures: $current->scan_signatures ?? [],
                        engine: $current->scan_driver,
                        engineVersion: $current->scan_engine_version,
                    ),
                    driver: $current->scan_driver ?? $settings['driver'],
                    attempt: $this->clampAttempts(max($attempt, $current->scan_attempts)),
                    scannedAt: $current->scanned_at ?? CarbonImmutable::now('UTC'),
                    canReleaseForRetry: $canReleaseForRetry,
                    maxAttempts: $settings['max_attempts'],
                );
            } catch (InvalidUploadTransitionException) {
                return [
                    'upload' => $this->findByIdAndTenant($upload->id, $upload->tenant_id),
                    'retry' => false,
                ];
            }
        }

        if ($current->status === TempUploadStatus::Uploaded || $current->status === TempUploadStatus::ScanFailed) {
            try {
                $current = $this->ledger->transition($current, TempUploadStatus::Scanning, [
                    'scan_driver' => $this->truncate($this->resolveScanner($settings)->name(), self::MAX_DRIVER_LENGTH),
                    'scan_status' => 'pending',
                ]);
            } catch (InvalidUploadTransitionException) {
                return ['upload' => $this->findByIdAndTenant($upload->id, $upload->tenant_id), 'retry' => false];
            }
        }

        try {
            return $this->executeAndApply(
                upload: $current,
                settings: $settings,
                attempt: $this->clampAttempts($attempt),
                canReleaseForRetry: $canReleaseForRetry,
            );
        } catch (InvalidUploadTransitionException) {
            return [
                'upload' => $this->findByIdAndTenant($upload->id, $upload->tenant_id),
                'retry' => false,
            ];
        }
    }

    /**
     * Mark a scanning upload as scan_failed when its queued job hits failed().
     *
     * @param  array<string, mixed>|null  $overrides
     */
    public function markJobFailed(
        string $uploadId,
        int|string|null $tenantId,
        ?string $driver,
        ?array $overrides,
        Throwable $exception,
    ): void {
        $current = $this->findByIdAndTenant($uploadId, $tenantId);
        if ($current === null) {
            return;
        }

        if (! in_array($current->status, [TempUploadStatus::Scanning, TempUploadStatus::Uploaded], true)) {
            return;
        }

        $effectiveDriver = $this->truncate(
            $driver !== null && $driver !== '' ? $driver : ($current->scan_driver ?? $this->resolveSettings(overrides: $overrides)['driver']),
            self::MAX_DRIVER_LENGTH,
        );
        $attempts = $this->clampAttempts(max(1, $current->scan_attempts));
        $now = CarbonImmutable::now('UTC');

        try {
            if ($current->status === TempUploadStatus::Uploaded) {
                $current = $this->ledger->transition($current, TempUploadStatus::Scanning, [
                    'scan_driver' => $effectiveDriver,
                    'scan_status' => 'pending',
                ]);
            }

            $failed = $this->ledger->transition($current, TempUploadStatus::ScanFailed, [
                'scan_driver' => $effectiveDriver,
                'scan_status' => ScanStatus::Error->value,
                'scan_attempts' => $attempts,
                'scanned_at' => $now,
            ]);
        } catch (InvalidUploadTransitionException) {
            return;
        }

        $this->dispatchEvent(new UploadScanFailed(
            uploadId: $failed->id,
            formKey: $failed->form_key,
            fieldPath: $failed->field_path,
            tenantId: $failed->tenant_id,
            driver: $effectiveDriver,
            status: ScanStatus::Error,
            reason: 'max_attempts_exceeded',
            attempts: $attempts,
            sha256: $failed->checksum_sha256,
        ));

        $this->logError('Queued upload scan job entered failed() handler.', [
            'upload_id' => $failed->id,
            'tenant_id' => $failed->tenant_id,
            'form_key' => $failed->form_key,
            'field_path' => $failed->field_path,
            'driver' => $effectiveDriver,
            'reason' => 'max_attempts_exceeded',
            'attempts' => $attempts,
            'exception' => $exception::class,
        ]);
    }

    /**
     * Validate and optionally await scan completion for multiple uploads before entering a DB transaction,
     * sharing a single aggregate monotonic wait deadline across all items.
     *
     * @param  array<int|string, array{
     *     upload: TempUpload,
     *     fieldPath: string,
     *     config?: ?FileScanningConfig,
     *     overrides?: ?array<string, mixed>,
     * }>  $items
     *
     * @throws InvalidUploadTokenException
     * @throws UploadScanBlockedException
     */
    public function preflightPromotable(array $items, ?int $waitSecondsOverride = null): void
    {
        if ($items === []) {
            return;
        }

        if ($waitSecondsOverride !== null) {
            $budgetSeconds = min(self::MAX_PROMOTION_WAIT_SECONDS, max(0, $waitSecondsOverride));
            $enforceItemCap = false;
        } else {
            $maxConfiguredWait = 0;
            foreach ($items as $item) {
                $settings = $this->resolveSettings($item['config'] ?? null, $item['overrides'] ?? null);
                if ($settings['enabled'] && $settings['promotion_wait_seconds'] > $maxConfiguredWait) {
                    $maxConfiguredWait = $settings['promotion_wait_seconds'];
                }
            }

            $budgetSeconds = min(self::MAX_PROMOTION_WAIT_SECONDS, max(0, $maxConfiguredWait));
            $enforceItemCap = true;
        }

        $sharedDeadline = hrtime(true) + ($budgetSeconds * 1_000_000_000);

        foreach ($items as $item) {
            $this->assertPromotableWithDeadline(
                upload: $item['upload'],
                fieldPath: $item['fieldPath'],
                config: $item['config'] ?? null,
                overrides: $item['overrides'] ?? null,
                sharedDeadline: $sharedDeadline,
                enforceItemCap: $enforceItemCap,
            );
        }
    }

    /**
     * Enforce the fail-closed promotion gate before moving a temporary upload to permanent storage.
     *
     * @param  array<string, mixed>|null  $overrides
     *
     * @throws InvalidUploadTokenException
     * @throws UploadScanBlockedException
     */
    public function assertPromotable(
        TempUpload $upload,
        string $fieldPath,
        ?FileScanningConfig $config = null,
        ?array $overrides = null,
    ): TempUpload {
        return $this->assertPromotableWithDeadline(
            upload: $upload,
            fieldPath: $fieldPath,
            config: $config,
            overrides: $overrides,
            sharedDeadline: null,
            enforceItemCap: true,
        );
    }

    /**
     * @param  array<string, mixed>|null  $overrides
     *
     * @throws InvalidUploadTokenException
     * @throws UploadScanBlockedException
     */
    private function assertPromotableWithDeadline(
        TempUpload $upload,
        string $fieldPath,
        ?FileScanningConfig $config,
        ?array $overrides,
        int|float|null $sharedDeadline,
        bool $enforceItemCap,
    ): TempUpload {
        $settings = $this->resolveSettings($config, $overrides);
        $current = $this->findByIdAndTenant($upload->id, $upload->tenant_id);
        if ($current === null || $current->expires_at->isPast()) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        if (! $settings['enabled']) {
            return $this->guardDisabledPromotionStatus($current, $fieldPath);
        }

        $itemWaitSeconds = min(self::MAX_PROMOTION_WAIT_SECONDS, max(0, $settings['promotion_wait_seconds']));
        if ($sharedDeadline === null) {
            $waitDeadline = $itemWaitSeconds > 0
                ? hrtime(true) + ($itemWaitSeconds * 1_000_000_000)
                : null;
        } elseif ($enforceItemCap) {
            $waitDeadline = $itemWaitSeconds > 0
                ? min($sharedDeadline, hrtime(true) + ($itemWaitSeconds * 1_000_000_000))
                : null;
        } else {
            $waitDeadline = $sharedDeadline;
        }

        if ($current->status === TempUploadStatus::Uploaded) {
            if ($settings['scan_on'] === 'promotion') {
                $current = $this->scanInlineForPromotion($current, $settings);
            } elseif ($current->scan_status === ScanStatus::Skipped->value && ! $settings['require_clean']) {
                return $current;
            } elseif ($waitDeadline !== null) {
                $current = $this->waitForScanCompletionUntil($current, $waitDeadline);
            }
        } elseif ($current->status === TempUploadStatus::Scanning && $waitDeadline !== null) {
            $current = $this->waitForScanCompletionUntil($current, $waitDeadline);
        }

        if ($current->expires_at->isPast()) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        if ($current->status === TempUploadStatus::Clean) {
            if ($settings['scan_on'] === 'both' && $this->isRescanStale($current, $settings['rescan_after_minutes'])) {
                $current = $this->scanInlineForPromotion($current, $settings);
            } else {
                return $current;
            }
        }

        if ($current->expires_at->isPast()) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        return $this->evaluatePromotableStatus($current, $fieldPath, $settings['require_clean']);
    }

    /**
     * Validate rescan eligibility for a failed upload, transition it to scanning, and enqueue a scan job.
     *
     * @param  array<string, mixed>|null  $overrides
     *
     * @throws FormBuilderException
     */
    public function requestRescan(
        TempUpload $upload,
        ?FileScanningConfig $config = null,
        ?array $overrides = null,
    ): TempUpload {
        $settings = $this->resolveSettings($config, $overrides);
        $current = $this->findByIdAndTenant($upload->id, $upload->tenant_id);
        if ($current === null || $current->expires_at->isPast()) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        if ($current->status !== TempUploadStatus::ScanFailed || $current->scan_status === ScanStatus::Infected->value) {
            throw new FormBuilderException(
                message: 'This upload cannot be rescanned in its current state.',
                errorCode: self::RESCAN_NOT_ALLOWED_ERROR,
                statusCode: 409,
                context: [
                    'upload_id' => $current->id,
                    'status' => $current->status->value,
                    'reason' => $current->scan_status === ScanStatus::Infected->value ? 'infected' : 'invalid_status',
                ],
            );
        }

        if ($current->scan_attempts >= $settings['max_attempts']) {
            throw new FormBuilderException(
                message: 'Maximum scan attempts have been reached for this upload.',
                errorCode: self::RESCAN_NOT_ALLOWED_ERROR,
                statusCode: 409,
                context: [
                    'upload_id' => $current->id,
                    'reason' => 'attempts_exhausted',
                    'attempts' => $current->scan_attempts,
                    'max_attempts' => $settings['max_attempts'],
                ],
            );
        }

        try {
            $scanning = $this->ledger->transition($current, TempUploadStatus::Scanning, [
                'scan_driver' => $this->truncate($this->resolveScanner($settings)->name(), self::MAX_DRIVER_LENGTH),
                'scan_status' => 'pending',
            ]);
        } catch (InvalidUploadTransitionException $exception) {
            throw new FormBuilderException(
                message: 'This upload cannot be rescanned in its current state.',
                errorCode: self::RESCAN_NOT_ALLOWED_ERROR,
                statusCode: 409,
                context: [
                    'upload_id' => $current->id,
                    'status' => $current->status->value,
                ],
                previous: $exception,
            );
        }

        $this->dispatchScanJob($scanning, $settings, $overrides);

        return $scanning;
    }

    /**
     * Check health of the configured or requested scanner driver and clear failure counters on recovery.
     */
    public function health(?string $driver = null, int|string|null $tenantId = null): ScannerHealth
    {
        $health = $this->scanners->driver($driver)->health();

        if ($health->healthy) {
            $this->resetConnectionRefusedCounter($health->driver);

            return $health;
        }

        $reason = $health->reason !== null && $health->reason !== '' ? $health->reason : 'scanner_error';
        $normalizedTenant = TenantContext::normalize($tenantId);
        $failures = in_array($reason, self::DAEMON_FAILURE_REASONS, true)
            ? ($this->incrementDaemonFailureCounter($health->driver) ?? 1)
            : 1;

        $this->logError('File scanner health probe failed.', [
            'driver' => $health->driver,
            'reason' => $reason,
            'consecutive_failures' => $failures,
            'tenant_id' => $normalizedTenant,
        ]);

        $this->dispatchEvent(new ScannerUnhealthy(
            driver: $health->driver,
            reason: $reason,
            consecutiveFailures: $failures,
            engineVersion: $health->engineVersion,
            tenantId: $normalizedTenant,
        ));

        return $health;
    }

    /**
     * Reload a temporary upload record strictly scoped by ID and tenant.
     */
    public function findByIdAndTenant(string $uploadId, int|string|null $tenantId): ?TempUpload
    {
        if ($uploadId === '' || ! $this->ledger->isAvailable()) {
            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $model = $this->newTempUploadModel();
        $query = $model->newQuery()->where('id', $uploadId);

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        $found = $query->first();

        return $found instanceof TempUpload ? $found : null;
    }

    /**
     * Resolve effective scanning settings merged from global config, form config, and per-field overrides.
     *
     * @param  array<string, mixed>|null  $overrides
     * @return array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }
     */
    public function resolveSettings(?FileScanningConfig $config = null, ?array $overrides = null): array
    {
        $rawGlobal = $this->readConfig('form-builder.file_scanning', []);
        /** @var array<string, mixed> $merged */
        $merged = is_array($rawGlobal) ? $rawGlobal : [];

        if ($config !== null) {
            foreach ($config->toOverrides() as $key => $value) {
                $merged[$key] = $value;
            }
        }

        if ($overrides !== null) {
            foreach ($overrides as $key => $value) {
                if ($value !== null) {
                    $merged[$key] = $value;
                }
            }
        }

        $rawDriver = $merged['driver'] ?? 'clamav';
        $driver = is_string($rawDriver) && trim($rawDriver) !== '' ? trim($rawDriver) : 'clamav';

        $rawMode = $merged['mode'] ?? ScanMode::Auto->value;
        $mode = match (true) {
            $rawMode instanceof ScanMode => $rawMode,
            is_string($rawMode) => ScanMode::tryFrom(trim($rawMode)) ?? ScanMode::Auto,
            default => ScanMode::Auto,
        };

        $rawOversize = $merged['on_oversize'] ?? OversizePolicy::Reject->value;
        $oversize = match (true) {
            $rawOversize instanceof OversizePolicy => $rawOversize,
            is_string($rawOversize) => OversizePolicy::tryFrom(trim($rawOversize)) ?? OversizePolicy::Reject,
            default => OversizePolicy::Reject,
        };

        $rawOnError = $merged['on_error'] ?? 'reject';
        $onError = is_string($rawOnError) && trim($rawOnError) === 'allow' ? 'allow' : 'reject';

        $rawScanOn = $merged['scan_on'] ?? 'temp';
        $scanOn = match (is_string($rawScanOn) ? trim($rawScanOn) : 'temp') {
            'promotion' => 'promotion',
            'both' => 'both',
            default => 'temp',
        };

        $rawQueue = $merged['queue'] ?? null;
        $queue = is_string($rawQueue) && trim($rawQueue) !== '' ? trim($rawQueue) : null;

        return [
            'enabled' => (bool) ($merged['enabled'] ?? false),
            'driver' => $driver,
            'mode' => $mode,
            'sync_max_bytes' => $this->nonNegativeInt($merged['sync_max_bytes'] ?? null, self::DEFAULT_SYNC_MAX_BYTES),
            'timeout_seconds' => max(1, $this->nonNegativeInt($merged['timeout_seconds'] ?? null, self::DEFAULT_TIMEOUT_SECONDS)),
            'queue' => $queue,
            'max_attempts' => max(1, $this->nonNegativeInt($merged['max_attempts'] ?? null, self::DEFAULT_MAX_ATTEMPTS)),
            'require_clean' => array_key_exists('require_clean', $merged) ? (bool) $merged['require_clean'] : true,
            'on_error' => $onError,
            'on_oversize' => $oversize,
            'scan_on' => $scanOn,
            'rescan_after_minutes' => $this->nonNegativeInt($merged['rescan_after_minutes'] ?? null, self::DEFAULT_RESCAN_AFTER_MINUTES),
            'promotion_wait_seconds' => $this->nonNegativeInt($merged['promotion_wait_seconds'] ?? null, self::DEFAULT_PROMOTION_WAIT_SECONDS),
        ];
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     */
    private function handleNullScanner(TempUpload $upload, array $settings): TempUpload
    {
        $now = CarbonImmutable::now('UTC');

        if (! $settings['require_clean']) {
            $this->newTempUploadModel()->newQuery()
                ->where('id', $upload->id)
                ->where('status', TempUploadStatus::Uploaded->value)
                ->toBase()
                ->update([
                    'scan_driver' => 'null',
                    'scan_status' => ScanStatus::Skipped->value,
                    'scanned_at' => $now->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);

            $fresh = $this->findByIdAndTenant($upload->id, $upload->tenant_id) ?? $upload;

            $this->dispatchEvent(new UploadScanned(
                uploadId: $fresh->id,
                formKey: $fresh->form_key,
                fieldPath: $fresh->field_path,
                tenantId: $fresh->tenant_id,
                driver: 'null',
                status: ScanStatus::Skipped,
                sha256: $fresh->checksum_sha256,
                engineVersion: 'null',
                reason: 'null_driver',
            ));

            return $fresh;
        }

        $scanning = $this->ledger->transition($upload, TempUploadStatus::Scanning, [
            'scan_driver' => 'null',
            'scan_status' => 'pending',
        ]);

        $attempts = $this->clampAttempts($scanning->scan_attempts + 1);
        $failed = $this->ledger->transition($scanning, TempUploadStatus::ScanFailed, [
            'scan_driver' => 'null',
            'scan_status' => ScanStatus::Skipped->value,
            'scan_engine_version' => 'null',
            'scan_attempts' => $attempts,
            'scanned_at' => $now,
        ]);

        $this->dispatchEvent(new UploadScanned(
            uploadId: $failed->id,
            formKey: $failed->form_key,
            fieldPath: $failed->field_path,
            tenantId: $failed->tenant_id,
            driver: 'null',
            status: ScanStatus::Skipped,
            sha256: $failed->checksum_sha256,
            engineVersion: 'null',
            reason: 'scan_skipped',
        ));

        $this->dispatchEvent(new UploadScanFailed(
            uploadId: $failed->id,
            formKey: $failed->form_key,
            fieldPath: $failed->field_path,
            tenantId: $failed->tenant_id,
            driver: 'null',
            status: ScanStatus::Skipped,
            reason: 'scan_skipped',
            attempts: $attempts,
            sha256: $failed->checksum_sha256,
        ));

        $this->logError('Upload scan ended in scan_failed because null driver is disallowed with require_clean.', [
            'upload_id' => $failed->id,
            'tenant_id' => $failed->tenant_id,
            'form_key' => $failed->form_key,
            'field_path' => $failed->field_path,
            'driver' => 'null',
            'reason' => 'scan_skipped',
            'attempts' => $attempts,
        ]);

        return $failed;
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     * @return array{upload: TempUpload|null, retry: bool}
     */
    private function executeAndApply(
        TempUpload $upload,
        array $settings,
        int $attempt,
        bool $canReleaseForRetry,
    ): array {
        $scanner = $this->resolveScanner($settings);
        $driverName = $this->truncate($scanner->name(), self::MAX_DRIVER_LENGTH);
        $maxScanBytes = $scanner->maxScanBytes();

        if ($maxScanBytes !== null && $upload->size > $maxScanBytes) {
            $result = ScanResult::unscannable('size_limit', engine: $driverName);
        } else {
            $target = new ScanTarget(
                disk: $upload->disk,
                path: $upload->path,
                size: $upload->size,
                sha256: $upload->checksum_sha256,
                mime: $upload->detected_mime,
                uploadId: $upload->id,
            );

            try {
                $result = $scanner->scan($target);
            } catch (Throwable $exception) {
                $this->logWarning('File scanner driver threw an unexpected exception.', [
                    'upload_id' => $upload->id,
                    'tenant_id' => $upload->tenant_id,
                    'form_key' => $upload->form_key,
                    'field_path' => $upload->field_path,
                    'driver' => $driverName,
                    'attempts' => $attempt,
                    'exception' => $exception::class,
                ]);
                $result = ScanResult::error('scanner_error', engine: $driverName);
            }
        }

        $effectiveDriver = $this->truncate(
            $result->engine !== null && $result->engine !== '' ? $result->engine : $driverName,
            self::MAX_DRIVER_LENGTH,
        );
        $engineVersion = $result->engineVersion !== null
            ? $this->truncate($result->engineVersion, self::MAX_ENGINE_VERSION_LENGTH)
            : null;
        $now = CarbonImmutable::now('UTC');

        return match ($result->status) {
            ScanStatus::Clean => [
                'upload' => $this->applyCleanResult($upload, $effectiveDriver, $engineVersion, $attempt, $now),
                'retry' => false,
            ],
            ScanStatus::Infected => $this->applyInfectedResult(
                upload: $upload,
                result: $result,
                driver: $effectiveDriver,
                engineVersion: $engineVersion,
                attempt: $attempt,
                scannedAt: $now,
                settings: $settings,
                canReleaseForRetry: $canReleaseForRetry,
            ),
            ScanStatus::Error => $this->applyErrorResult(
                upload: $upload,
                result: $result,
                driver: $effectiveDriver,
                engineVersion: $engineVersion,
                attempt: $attempt,
                scannedAt: $now,
                settings: $settings,
                canReleaseForRetry: $canReleaseForRetry,
            ),
            ScanStatus::Unscannable => $this->applyUnscannableResult(
                upload: $upload,
                result: $result,
                driver: $effectiveDriver,
                engineVersion: $engineVersion,
                attempt: $attempt,
                scannedAt: $now,
                settings: $settings,
                canReleaseForRetry: $canReleaseForRetry,
            ),
            ScanStatus::Skipped => [
                'upload' => $this->applySkippedResult($upload, $effectiveDriver, $engineVersion, $attempt, $now, $settings),
                'retry' => false,
            ],
        };
    }

    private function applyCleanResult(
        TempUpload $upload,
        string $driver,
        ?string $engineVersion,
        int $attempt,
        CarbonImmutable $scannedAt,
    ): TempUpload {
        $this->resetConnectionRefusedCounter($driver);

        $clean = $this->ledger->transition($upload, TempUploadStatus::Clean, [
            'scan_driver' => $driver,
            'scan_status' => ScanStatus::Clean->value,
            'scan_signatures' => null,
            'scan_engine_version' => $engineVersion,
            'scan_attempts' => $attempt,
            'scanned_at' => $scannedAt,
        ]);

        $this->dispatchEvent(new UploadScanned(
            uploadId: $clean->id,
            formKey: $clean->form_key,
            fieldPath: $clean->field_path,
            tenantId: $clean->tenant_id,
            driver: $driver,
            status: ScanStatus::Clean,
            sha256: $clean->checksum_sha256,
            engineVersion: $engineVersion,
        ));

        return $clean;
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     * @return array{upload: TempUpload|null, retry: bool}
     */
    private function applyInfectedResult(
        TempUpload $upload,
        ScanResult $result,
        string $driver,
        ?string $engineVersion,
        int $attempt,
        CarbonImmutable $scannedAt,
        array $settings,
        bool $canReleaseForRetry,
    ): array {
        $this->resetConnectionRefusedCounter($driver);

        $infected = $this->ledger->transition($upload, TempUploadStatus::Infected, [
            'scan_driver' => $driver,
            'scan_status' => ScanStatus::Infected->value,
            'scan_signatures' => $result->signatures,
            'scan_engine_version' => $engineVersion,
            'scan_attempts' => $attempt,
            'scanned_at' => $scannedAt,
        ]);

        $this->dispatchEvent(new UploadScanned(
            uploadId: $infected->id,
            formKey: $infected->form_key,
            fieldPath: $infected->field_path,
            tenantId: $infected->tenant_id,
            driver: $driver,
            status: ScanStatus::Infected,
            signatures: $result->signatures,
            sha256: $infected->checksum_sha256,
            engineVersion: $engineVersion,
        ));

        return $this->quarantineUpload(
            upload: $infected,
            result: $result,
            driver: $driver,
            attempt: $attempt,
            scannedAt: $scannedAt,
            canReleaseForRetry: $canReleaseForRetry,
            maxAttempts: $settings['max_attempts'],
        );
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     * @return array{upload: TempUpload|null, retry: bool}
     */
    private function applyErrorResult(
        TempUpload $upload,
        ScanResult $result,
        string $driver,
        ?string $engineVersion,
        int $attempt,
        CarbonImmutable $scannedAt,
        array $settings,
        bool $canReleaseForRetry,
    ): array {
        $reason = $result->reason ?? 'scanner_error';

        if (in_array($reason, self::DAEMON_FAILURE_REASONS, true)) {
            $this->recordDaemonFailure($driver, $reason, $upload->tenant_id, $engineVersion, $upload->id);
        }

        if ($settings['on_error'] === 'allow') {
            $bypassedMeta = is_array($upload->meta) ? $upload->meta : [];
            $bypassedMeta['scan_bypass_reason'] = $reason;

            $clean = $this->ledger->transition($upload, TempUploadStatus::Clean, [
                'scan_driver' => $driver,
                'scan_status' => ScanStatus::Error->value,
                'scan_engine_version' => $engineVersion,
                'scan_attempts' => $attempt,
                'scanned_at' => $scannedAt,
                'meta' => $bypassedMeta,
            ]);

            $this->logWarning('Upload scan failed and was bypassed under on_error=allow policy.', [
                'upload_id' => $clean->id,
                'tenant_id' => $clean->tenant_id,
                'form_key' => $clean->form_key,
                'field_path' => $clean->field_path,
                'driver' => $driver,
                'reason' => $reason,
                'attempts' => $attempt,
            ]);

            $this->dispatchEvent(new UploadScanned(
                uploadId: $clean->id,
                formKey: $clean->form_key,
                fieldPath: $clean->field_path,
                tenantId: $clean->tenant_id,
                driver: $driver,
                status: ScanStatus::Error,
                sha256: $clean->checksum_sha256,
                engineVersion: $engineVersion,
                reason: $reason,
            ));

            $this->dispatchEvent(new UploadScanBypassed(
                uploadId: $clean->id,
                formKey: $clean->form_key,
                fieldPath: $clean->field_path,
                tenantId: $clean->tenant_id,
                driver: $driver,
                status: ScanStatus::Error,
                reason: $reason,
                sha256: $clean->checksum_sha256,
            ));

            return ['upload' => $clean, 'retry' => false];
        }

        if ($canReleaseForRetry && $attempt < $settings['max_attempts']) {
            $affected = $this->newTempUploadModel()->newQuery()
                ->where('id', $upload->id)
                ->where('status', TempUploadStatus::Scanning->value)
                ->toBase()
                ->update([
                    'scan_driver' => $driver,
                    'scan_status' => ScanStatus::Error->value,
                    'scan_engine_version' => $engineVersion,
                    'scan_attempts' => $attempt,
                    'scanned_at' => $scannedAt->toDateTimeString(),
                    'updated_at' => $scannedAt->toDateTimeString(),
                ]);

            if ($affected !== 1) {
                return [
                    'upload' => $this->findByIdAndTenant($upload->id, $upload->tenant_id),
                    'retry' => false,
                ];
            }

            $this->logWarning('Upload scan encountered a transient error and will retry.', [
                'upload_id' => $upload->id,
                'tenant_id' => $upload->tenant_id,
                'form_key' => $upload->form_key,
                'field_path' => $upload->field_path,
                'driver' => $driver,
                'reason' => $reason,
                'attempts' => $attempt,
                'max_attempts' => $settings['max_attempts'],
            ]);

            return [
                'upload' => $this->findByIdAndTenant($upload->id, $upload->tenant_id),
                'retry' => true,
            ];
        }

        $failed = $this->ledger->transition($upload, TempUploadStatus::ScanFailed, [
            'scan_driver' => $driver,
            'scan_status' => ScanStatus::Error->value,
            'scan_engine_version' => $engineVersion,
            'scan_attempts' => $attempt,
            'scanned_at' => $scannedAt,
        ]);

        $this->logError('Upload scan ended in terminal scan_failed state.', [
            'upload_id' => $failed->id,
            'tenant_id' => $failed->tenant_id,
            'form_key' => $failed->form_key,
            'field_path' => $failed->field_path,
            'driver' => $driver,
            'reason' => $reason,
            'attempts' => $attempt,
        ]);

        $this->dispatchEvent(new UploadScanned(
            uploadId: $failed->id,
            formKey: $failed->form_key,
            fieldPath: $failed->field_path,
            tenantId: $failed->tenant_id,
            driver: $driver,
            status: ScanStatus::Error,
            sha256: $failed->checksum_sha256,
            engineVersion: $engineVersion,
            reason: $reason,
        ));

        $this->dispatchEvent(new UploadScanFailed(
            uploadId: $failed->id,
            formKey: $failed->form_key,
            fieldPath: $failed->field_path,
            tenantId: $failed->tenant_id,
            driver: $driver,
            status: ScanStatus::Error,
            reason: $reason,
            attempts: $attempt,
            sha256: $failed->checksum_sha256,
        ));

        return ['upload' => $failed, 'retry' => false];
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     * @return array{upload: TempUpload|null, retry: bool}
     */
    private function applyUnscannableResult(
        TempUpload $upload,
        ScanResult $result,
        string $driver,
        ?string $engineVersion,
        int $attempt,
        CarbonImmutable $scannedAt,
        array $settings,
        bool $canReleaseForRetry,
    ): array {
        $reason = $result->reason ?? 'size_limit';
        if ($reason !== 'size_limit') {
            $this->resetConnectionRefusedCounter($driver);
        }

        if ($settings['on_oversize'] === OversizePolicy::Allow) {
            $bypassedMeta = is_array($upload->meta) ? $upload->meta : [];
            $bypassedMeta['scan_bypass_reason'] = $reason;

            $clean = $this->ledger->transition($upload, TempUploadStatus::Clean, [
                'scan_driver' => $driver,
                'scan_status' => ScanStatus::Unscannable->value,
                'scan_engine_version' => $engineVersion,
                'scan_attempts' => $attempt,
                'scanned_at' => $scannedAt,
                'meta' => $bypassedMeta,
            ]);

            $this->logWarning('Unscannable upload bypassed under on_oversize=allow policy.', [
                'upload_id' => $clean->id,
                'tenant_id' => $clean->tenant_id,
                'form_key' => $clean->form_key,
                'field_path' => $clean->field_path,
                'driver' => $driver,
                'reason' => $reason,
                'size' => $clean->size,
                'attempts' => $attempt,
            ]);

            $this->dispatchEvent(new UploadScanned(
                uploadId: $clean->id,
                formKey: $clean->form_key,
                fieldPath: $clean->field_path,
                tenantId: $clean->tenant_id,
                driver: $driver,
                status: ScanStatus::Unscannable,
                sha256: $clean->checksum_sha256,
                engineVersion: $engineVersion,
                reason: $reason,
            ));

            $this->dispatchEvent(new UploadScanBypassed(
                uploadId: $clean->id,
                formKey: $clean->form_key,
                fieldPath: $clean->field_path,
                tenantId: $clean->tenant_id,
                driver: $driver,
                status: ScanStatus::Unscannable,
                reason: $reason,
                sha256: $clean->checksum_sha256,
            ));

            return ['upload' => $clean, 'retry' => false];
        }

        if ($settings['on_oversize'] === OversizePolicy::Quarantine) {
            $this->dispatchEvent(new UploadScanned(
                uploadId: $upload->id,
                formKey: $upload->form_key,
                fieldPath: $upload->field_path,
                tenantId: $upload->tenant_id,
                driver: $driver,
                status: ScanStatus::Unscannable,
                sha256: $upload->checksum_sha256,
                engineVersion: $engineVersion,
                reason: $reason,
            ));

            return $this->quarantineUpload(
                upload: $upload,
                result: $result,
                driver: $driver,
                attempt: $attempt,
                scannedAt: $scannedAt,
                canReleaseForRetry: $canReleaseForRetry,
                maxAttempts: $settings['max_attempts'],
            );
        }

        $this->deleteTempArtifacts($upload);

        $rejectedMeta = is_array($upload->meta) ? $upload->meta : [];
        $rejectedMeta['reject_reason'] = $reason;

        $rejected = $this->ledger->transition($upload, TempUploadStatus::Rejected, [
            'scan_driver' => $driver,
            'scan_status' => ScanStatus::Unscannable->value,
            'scan_engine_version' => $engineVersion,
            'scan_attempts' => $attempt,
            'scanned_at' => $scannedAt,
            'meta' => $rejectedMeta,
        ]);

        $this->dispatchEvent(new UploadScanned(
            uploadId: $rejected->id,
            formKey: $rejected->form_key,
            fieldPath: $rejected->field_path,
            tenantId: $rejected->tenant_id,
            driver: $driver,
            status: ScanStatus::Unscannable,
            sha256: $rejected->checksum_sha256,
            engineVersion: $engineVersion,
            reason: $reason,
        ));

        return ['upload' => $rejected, 'retry' => false];
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     */
    private function applySkippedResult(
        TempUpload $upload,
        string $driver,
        ?string $engineVersion,
        int $attempt,
        CarbonImmutable $scannedAt,
        array $settings,
    ): TempUpload {
        if (! $settings['require_clean']) {
            $clean = $this->ledger->transition($upload, TempUploadStatus::Clean, [
                'scan_driver' => $driver,
                'scan_status' => ScanStatus::Skipped->value,
                'scan_engine_version' => $engineVersion,
                'scan_attempts' => $attempt,
                'scanned_at' => $scannedAt,
            ]);

            $this->dispatchEvent(new UploadScanned(
                uploadId: $clean->id,
                formKey: $clean->form_key,
                fieldPath: $clean->field_path,
                tenantId: $clean->tenant_id,
                driver: $driver,
                status: ScanStatus::Skipped,
                sha256: $clean->checksum_sha256,
                engineVersion: $engineVersion,
                reason: 'scan_skipped',
            ));

            return $clean;
        }

        $failed = $this->ledger->transition($upload, TempUploadStatus::ScanFailed, [
            'scan_driver' => $driver,
            'scan_status' => ScanStatus::Skipped->value,
            'scan_engine_version' => $engineVersion,
            'scan_attempts' => $attempt,
            'scanned_at' => $scannedAt,
        ]);

        $this->dispatchEvent(new UploadScanned(
            uploadId: $failed->id,
            formKey: $failed->form_key,
            fieldPath: $failed->field_path,
            tenantId: $failed->tenant_id,
            driver: $driver,
            status: ScanStatus::Skipped,
            sha256: $failed->checksum_sha256,
            engineVersion: $engineVersion,
            reason: 'scan_skipped',
        ));

        $this->dispatchEvent(new UploadScanFailed(
            uploadId: $failed->id,
            formKey: $failed->form_key,
            fieldPath: $failed->field_path,
            tenantId: $failed->tenant_id,
            driver: $driver,
            status: ScanStatus::Skipped,
            reason: 'scan_skipped',
            attempts: $attempt,
            sha256: $failed->checksum_sha256,
        ));

        $this->logError('Upload scan ended in scan_failed because driver skipped scan with require_clean.', [
            'upload_id' => $failed->id,
            'tenant_id' => $failed->tenant_id,
            'form_key' => $failed->form_key,
            'field_path' => $failed->field_path,
            'driver' => $driver,
            'reason' => 'scan_skipped',
            'attempts' => $attempt,
        ]);

        return $failed;
    }

    /**
     * @return array{upload: TempUpload|null, retry: bool}
     */
    private function quarantineUpload(
        TempUpload $upload,
        ScanResult $result,
        string $driver,
        int $attempt,
        CarbonImmutable $scannedAt,
        bool $canReleaseForRetry,
        int $maxAttempts,
    ): array {
        $quarantineDisk = $this->resolveQuarantineDisk();
        $quarantineDirectory = $this->resolveQuarantineDirectory();
        $tenantSegment = TenantContext::pathSegment($upload->tenant_id);
        $dateSegment = $scannedAt->utc()->format('Y/m');
        $pathParts = [$quarantineDirectory];
        if ($tenantSegment !== null) {
            $pathParts[] = $tenantSegment;
        }
        $pathParts[] = $dateSegment;
        $pathParts[] = $upload->id.'.quarantine';
        $quarantinePath = $this->normalizePath(implode('/', $pathParts));

        $sourceStorage = Storage::disk($upload->disk);
        $quarantineStorage = Storage::disk($quarantineDisk);
        $copyResult = $this->copyObject($sourceStorage, $upload->path, $quarantineStorage, $quarantinePath);

        $engineVersion = $result->engineVersion !== null
            ? $this->truncate($result->engineVersion, self::MAX_ENGINE_VERSION_LENGTH)
            : null;

        if (! $copyResult['copied']) {
            $logContext = [
                'upload_id' => $upload->id,
                'tenant_id' => $upload->tenant_id,
                'form_key' => $upload->form_key,
                'field_path' => $upload->field_path,
                'driver' => $driver,
                'source_disk' => $upload->disk,
                'quarantine_disk' => $quarantineDisk,
                'status' => $upload->status->value,
                'reason' => 'quarantine_move_failed',
                'attempts' => $attempt,
            ];
            if ($copyResult['exception'] !== null) {
                $logContext['exception'] = $copyResult['exception'];
            }

            if ($canReleaseForRetry && $attempt < $maxAttempts) {
                $affected = $this->newTempUploadModel()->newQuery()
                    ->where('id', $upload->id)
                    ->where('status', $upload->status->value)
                    ->toBase()
                    ->update([
                        'scan_driver' => $driver,
                        'scan_status' => $result->status->value,
                        'scan_engine_version' => $engineVersion,
                        'scan_attempts' => $attempt,
                        'scanned_at' => $scannedAt->toDateTimeString(),
                        'updated_at' => $scannedAt->toDateTimeString(),
                    ]);

                if ($affected !== 1) {
                    return [
                        'upload' => $this->findByIdAndTenant($upload->id, $upload->tenant_id),
                        'retry' => false,
                    ];
                }

                $this->logError('Failed to copy upload into private quarantine storage; will retry.', $logContext);

                return [
                    'upload' => $this->findByIdAndTenant($upload->id, $upload->tenant_id),
                    'retry' => true,
                ];
            }

            $this->deleteTempArtifacts($upload);
            $this->logCritical('Failed to copy upload into private quarantine storage; temp artifacts deleted.', $logContext);

            if ($upload->status === TempUploadStatus::Scanning) {
                $rejectedMeta = is_array($upload->meta) ? $upload->meta : [];
                $rejectedMeta['reject_reason'] = 'quarantine_move_failed';

                $rejected = $this->ledger->transition($upload, TempUploadStatus::Rejected, [
                    'scan_driver' => $driver,
                    'scan_status' => $result->status->value,
                    'scan_engine_version' => $engineVersion,
                    'scan_attempts' => $attempt,
                    'scanned_at' => $scannedAt,
                    'meta' => $rejectedMeta,
                ]);

                return ['upload' => $rejected, 'retry' => false];
            }

            $failed = $this->ledger->transition($upload, TempUploadStatus::ScanFailed, [
                'scan_driver' => $driver,
                'scan_status' => $result->status->value,
                'scan_engine_version' => $engineVersion,
                'scan_attempts' => $attempt,
                'scanned_at' => $scannedAt,
            ]);

            $this->dispatchEvent(new UploadScanFailed(
                uploadId: $failed->id,
                formKey: $failed->form_key,
                fieldPath: $failed->field_path,
                tenantId: $failed->tenant_id,
                driver: $driver,
                status: $result->status,
                reason: 'quarantine_move_failed',
                attempts: $attempt,
                sha256: $failed->checksum_sha256,
            ));

            return ['upload' => $failed, 'retry' => false];
        }

        $this->deleteTempArtifacts($upload);

        try {
            $quarantined = $this->ledger->transition($upload, TempUploadStatus::Quarantined, [
                'scan_driver' => $driver,
                'scan_status' => $result->status->value,
                'scan_signatures' => $result->signatures !== [] ? $result->signatures : null,
                'scan_engine_version' => $engineVersion,
                'scan_attempts' => $attempt,
                'scanned_at' => $scannedAt,
                'quarantine_disk' => $quarantineDisk,
                'quarantine_path' => $quarantinePath,
            ]);
        } catch (InvalidUploadTransitionException $exception) {
            $refreshed = $this->findByIdAndTenant($upload->id, $upload->tenant_id);
            if (
                $refreshed === null
                || $refreshed->status !== TempUploadStatus::Quarantined
                || $refreshed->quarantine_path !== $quarantinePath
            ) {
                self::safeDelete(
                    $quarantineStorage,
                    $quarantinePath,
                    $upload->form_key,
                    'quarantine_orphan',
                    $upload->tenant_id,
                    $upload->id,
                );
            }

            throw $exception;
        }

        $this->dispatchEvent(new UploadQuarantined(
            uploadId: $quarantined->id,
            formKey: $quarantined->form_key,
            fieldPath: $quarantined->field_path,
            tenantId: $quarantined->tenant_id,
            driver: $driver,
            status: $result->status,
            signatures: $result->signatures,
            sha256: $quarantined->checksum_sha256,
            engineVersion: $engineVersion,
            reason: $result->reason,
        ));

        return ['upload' => $quarantined, 'retry' => false];
    }

    /**
     * @return array{copied: bool, exception: string|null}
     */
    private function copyObject(
        Filesystem $sourceStorage,
        string $sourcePath,
        Filesystem $targetStorage,
        string $targetPath,
    ): array {
        try {
            if (! $sourceStorage->exists($sourcePath)) {
                return ['copied' => false, 'exception' => null];
            }

            $stream = $sourceStorage->readStream($sourcePath);
            if (is_resource($stream)) {
                try {
                    return ['copied' => $targetStorage->writeStream($targetPath, $stream), 'exception' => null];
                } finally {
                    fclose($stream);
                }
            }

            $contents = $sourceStorage->get($sourcePath);
            if (! is_string($contents)) {
                return ['copied' => false, 'exception' => null];
            }

            return ['copied' => $targetStorage->put($targetPath, $contents), 'exception' => null];
        } catch (Throwable $exception) {
            return ['copied' => false, 'exception' => $exception::class];
        }
    }

    private function deleteTempArtifacts(TempUpload $upload): void
    {
        $sourceStorage = Storage::disk($upload->disk);
        $normalizedPath = $this->normalizePath($upload->path);

        self::safeDelete($sourceStorage, $normalizedPath, $upload->form_key, 'temp_object', $upload->tenant_id, $upload->id);

        $baseName = pathinfo($normalizedPath, PATHINFO_FILENAME);
        if (preg_match(self::UUID_PATTERN, $baseName) === 1) {
            $dir = dirname($normalizedPath);
            $sidecarPath = ($dir !== '' && $dir !== '.' ? $dir.'/' : '').strtolower($baseName).'.meta.json';
            self::safeDelete($sourceStorage, $sidecarPath, $upload->form_key, 'temp_sidecar', $upload->tenant_id, $upload->id);
        }
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     */
    private function scanInlineForPromotion(TempUpload $upload, array $settings): TempUpload
    {
        $scanner = $this->resolveScanner($settings);

        try {
            if ($scanner->name() === 'null' && $upload->status === TempUploadStatus::Uploaded) {
                return $this->handleNullScanner($upload, $settings);
            }

            $scanning = $this->ledger->transition($upload, TempUploadStatus::Scanning, [
                'scan_driver' => $this->truncate($scanner->name(), self::MAX_DRIVER_LENGTH),
                'scan_status' => 'pending',
            ]);

            $attempt = $this->clampAttempts($scanning->scan_attempts + 1);
            $outcome = $this->executeAndApply(
                upload: $scanning,
                settings: $settings,
                attempt: $attempt,
                canReleaseForRetry: false,
            );

            return $outcome['upload'] ?? $scanning;
        } catch (InvalidUploadTransitionException) {
            $reloaded = $this->findByIdAndTenant($upload->id, $upload->tenant_id);
            if ($reloaded === null || in_array($reloaded->status, [TempUploadStatus::Deleted, TempUploadStatus::Expired], true)) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }

            return $reloaded;
        }
    }

    private function waitForScanCompletionUntil(TempUpload $upload, int|float $deadline): TempUpload
    {
        $current = $upload;

        while (in_array($current->status, [TempUploadStatus::Scanning, TempUploadStatus::Uploaded, TempUploadStatus::Processing], true)) {
            $remainingNs = $deadline - hrtime(true);
            if ($remainingNs <= 0) {
                break;
            }

            $sleepUs = (int) min(
                self::PROMOTION_POLL_INTERVAL_MICROSECONDS,
                max(1_000, intdiv((int) $remainingNs, 1_000)),
            );
            usleep($sleepUs);

            $refreshed = $this->findByIdAndTenant($current->id, $current->tenant_id);
            if ($refreshed === null) {
                throw new InvalidUploadTokenException('The requested upload could not be found.');
            }

            $current = $refreshed;
        }

        return $current;
    }

    private function guardDisabledPromotionStatus(TempUpload $upload, string $fieldPath): TempUpload
    {
        return match ($upload->status) {
            TempUploadStatus::Uploaded, TempUploadStatus::Clean => $upload,
            TempUploadStatus::Processing, TempUploadStatus::Scanning => throw UploadScanBlockedException::pending($fieldPath, $upload->id),
            TempUploadStatus::Infected, TempUploadStatus::Quarantined => throw UploadScanBlockedException::infected($fieldPath, $upload->id),
            TempUploadStatus::ScanFailed => $upload->scan_status === ScanStatus::Infected->value
                ? throw UploadScanBlockedException::infected($fieldPath, $upload->id)
                : throw UploadScanBlockedException::failed($fieldPath, $upload->id, $upload->scan_status ?? $upload->status->value),
            TempUploadStatus::Rejected => throw UploadScanBlockedException::failed($fieldPath, $upload->id, $upload->scan_status ?? $upload->status->value),
            TempUploadStatus::Promoted => throw UploadScanBlockedException::failed($fieldPath, $upload->id, 'already_promoted'),
            TempUploadStatus::Expired, TempUploadStatus::Deleted => throw new InvalidUploadTokenException('The requested upload could not be found.'),
        };
    }

    private function evaluatePromotableStatus(TempUpload $upload, string $fieldPath, bool $requireClean): TempUpload
    {
        if ($upload->status->isPromotable($requireClean)) {
            return $upload;
        }

        return match ($upload->status) {
            TempUploadStatus::Processing, TempUploadStatus::Uploaded, TempUploadStatus::Scanning => throw UploadScanBlockedException::pending($fieldPath, $upload->id),
            TempUploadStatus::Infected, TempUploadStatus::Quarantined => throw UploadScanBlockedException::infected($fieldPath, $upload->id),
            TempUploadStatus::ScanFailed => $upload->scan_status === ScanStatus::Infected->value
                ? throw UploadScanBlockedException::infected($fieldPath, $upload->id)
                : throw UploadScanBlockedException::failed($fieldPath, $upload->id, $upload->scan_status ?? $upload->status->value),
            TempUploadStatus::Rejected => throw UploadScanBlockedException::failed($fieldPath, $upload->id, $upload->scan_status ?? $upload->status->value),
            TempUploadStatus::Promoted => throw UploadScanBlockedException::failed($fieldPath, $upload->id, 'already_promoted'),
            TempUploadStatus::Expired, TempUploadStatus::Deleted => throw new InvalidUploadTokenException('The requested upload could not be found.'),
            TempUploadStatus::Clean => $upload,
        };
    }

    private function isRescanStale(TempUpload $upload, int $rescanAfterMinutes): bool
    {
        if ($upload->scanned_at === null) {
            return true;
        }

        return $upload->scanned_at->lt(CarbonImmutable::now('UTC')->subMinutes($rescanAfterMinutes));
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     * @param  array<string, mixed>|null  $overrides
     */
    private function dispatchScanJob(TempUpload $upload, array $settings, ?array $overrides): void
    {
        $effectiveOverrides = [
            ...($overrides ?? []),
            'enabled' => $settings['enabled'],
            'driver' => $settings['driver'],
            'mode' => $settings['mode']->value,
            'sync_max_bytes' => $settings['sync_max_bytes'],
            'timeout_seconds' => $settings['timeout_seconds'],
            'max_attempts' => $settings['max_attempts'],
            'require_clean' => $settings['require_clean'],
            'on_error' => $settings['on_error'],
            'on_oversize' => $settings['on_oversize']->value,
            'scan_on' => $settings['scan_on'],
            'rescan_after_minutes' => $settings['rescan_after_minutes'],
            'promotion_wait_seconds' => $settings['promotion_wait_seconds'],
        ];

        $effectiveReadTimeout = $this->effectiveReadTimeoutSeconds($settings);
        $connectTimeout = $this->scanners->clamavConnectTimeoutSeconds();
        $jobTimeout = max(1, $effectiveReadTimeout + $connectTimeout + 5);

        $job = new ScanTempUploadJob(
            uploadId: $upload->id,
            tenantId: $upload->tenant_id,
            driver: $settings['driver'],
            scanOverrides: $effectiveOverrides,
            tries: $settings['max_attempts'],
            backoffSeconds: [10, 30, 90],
            timeout: $jobTimeout,
        );

        if ($settings['queue'] !== null) {
            $job->onQueue($settings['queue']);
        }

        if ($this->container->bound(BusDispatcher::class)) {
            $this->container->make(BusDispatcher::class)->dispatch($job);

            return;
        }

        dispatch($job);
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     */
    private function resolveScanner(array $settings): FileScannerContract
    {
        return $this->scanners->driverWithTimeout(
            $settings['driver'],
            $this->effectiveReadTimeoutSeconds($settings),
        );
    }

    /**
     * @param  array{
     *     enabled: bool,
     *     driver: string,
     *     mode: ScanMode,
     *     sync_max_bytes: int,
     *     timeout_seconds: int,
     *     queue: string|null,
     *     max_attempts: int,
     *     require_clean: bool,
     *     on_error: 'reject'|'allow',
     *     on_oversize: OversizePolicy,
     *     scan_on: 'temp'|'promotion'|'both',
     *     rescan_after_minutes: int,
     *     promotion_wait_seconds: int,
     * }  $settings
     */
    private function effectiveReadTimeoutSeconds(array $settings): int
    {
        if (strtolower($settings['driver']) === 'clamav') {
            return $this->scanners->effectiveClamavReadTimeoutSeconds($settings['timeout_seconds']);
        }

        return max(1, $settings['timeout_seconds']);
    }

    private function recordDaemonFailure(
        string $driver,
        string $reason,
        ?string $tenantId,
        ?string $engineVersion,
        ?string $uploadId = null,
    ): void {
        $count = $this->incrementDaemonFailureCounter($driver);
        if ($count === null) {
            return;
        }

        if ($count === self::UNHEALTHY_THRESHOLD) {
            $normalizedTenant = TenantContext::normalize($tenantId);
            $logContext = [
                'driver' => $driver,
                'reason' => $reason,
                'consecutive_failures' => $count,
                'tenant_id' => $normalizedTenant,
            ];
            if ($uploadId !== null) {
                $logContext['upload_id'] = $uploadId;
            }

            $this->logError('File scanner reported repeated daemon failures and is marked unhealthy.', $logContext);

            $this->dispatchEvent(new ScannerUnhealthy(
                driver: $driver,
                reason: $reason,
                consecutiveFailures: $count,
                engineVersion: $engineVersion,
                tenantId: $normalizedTenant,
            ));
        }
    }

    private function incrementDaemonFailureCounter(string $driver): ?int
    {
        $cache = $this->resolveCache();
        if ($cache === null) {
            return null;
        }

        $key = $this->connectionRefusedCacheKey($driver);

        try {
            $cache->add($key, 0, self::UNHEALTHY_WINDOW_SECONDS);
            $incremented = $cache->increment($key);
            if (is_int($incremented)) {
                return $incremented;
            }

            $current = $cache->get($key);
            $count = is_int($current) ? $current + 1 : 1;
            $cache->put($key, $count, self::UNHEALTHY_WINDOW_SECONDS);

            return $count;
        } catch (Throwable) {
            return null;
        }
    }

    private function resetConnectionRefusedCounter(string $driver): void
    {
        $cache = $this->resolveCache();
        if ($cache === null) {
            return;
        }

        try {
            $cache->forget($this->connectionRefusedCacheKey($driver));
        } catch (Throwable) {
            // Cache failures must never break scanning or health checks.
        }
    }

    private function connectionRefusedCacheKey(string $driver): string
    {
        $safeDriver = preg_replace('/[^a-zA-Z0-9_-]/', '_', $driver) ?? 'default';

        return "fb:scanner:conn_refused:{$safeDriver}";
    }

    private function resolveQuarantineDisk(): string
    {
        $raw = $this->readConfig('form-builder.file_scanning.quarantine.disk', self::DEFAULT_QUARANTINE_DISK);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : self::DEFAULT_QUARANTINE_DISK;
    }

    private function resolveQuarantineDirectory(): string
    {
        $raw = $this->readConfig('form-builder.file_scanning.quarantine.directory', self::DEFAULT_QUARANTINE_DIRECTORY);
        $dir = is_string($raw) ? $raw : self::DEFAULT_QUARANTINE_DIRECTORY;
        $normalized = trim($this->normalizePath($dir), '/');

        if ($normalized === '') {
            return self::DEFAULT_QUARANTINE_DIRECTORY;
        }

        if (str_contains('/'.$normalized.'/', '/../') || str_contains($normalized, "\0")) {
            throw new InvalidArgumentException('Quarantine directory must not contain path traversal segments.');
        }

        return $normalized;
    }

    private function newTempUploadModel(): TempUpload
    {
        $model = new TempUpload;
        if ($this->ledger instanceof TempUploadLedger) {
            $model->setTable($this->ledger->tableName());
        }

        return $model;
    }

    private function resolveCache(): ?CacheRepository
    {
        if (! $this->container->bound('cache.store')) {
            return null;
        }

        return $this->container->make('cache.store');
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        return $this->container->make('config')->get($key, $default);
    }

    private function nonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        return $default;
    }

    private function clampAttempts(int $attempts): int
    {
        return min(self::MAX_SCAN_ATTEMPTS_COLUMN, max(0, $attempts));
    }

    private function truncate(string $value, int $maxLength): string
    {
        return strlen($value) > $maxLength ? substr($value, 0, $maxLength) : $value;
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $collapsed = preg_replace('#/+#', '/', $normalized);

        return is_string($collapsed) ? $collapsed : $normalized;
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch($event);
    }

    private static function safeDelete(
        Filesystem $storage,
        string $path,
        string $formKey,
        string $kind,
        ?string $tenantId,
        string $uploadId,
    ): void {
        if ($path === '') {
            return;
        }

        try {
            if (! $storage->exists($path)) {
                return;
            }

            if (! $storage->delete($path)) {
                self::staticLogWarning('Failed to delete temporary upload artifact.', [
                    'upload_id' => $uploadId,
                    'tenant_id' => $tenantId,
                    'form_key' => $formKey,
                    'artifact' => $kind,
                ]);
            }
        } catch (Throwable $exception) {
            self::staticLogWarning('Exception while deleting temporary upload artifact.', [
                'upload_id' => $uploadId,
                'tenant_id' => $tenantId,
                'form_key' => $formKey,
                'artifact' => $kind,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        self::staticLogWarning($message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logError(string $message, array $context): void
    {
        try {
            if ($this->container->bound('log')) {
                Log::error($message, $context);
            }
        } catch (Throwable) {
            // Logging failure must never mask the primary scan outcome.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logCritical(string $message, array $context): void
    {
        try {
            if ($this->container->bound('log')) {
                Log::critical($message, $context);
            }
        } catch (Throwable) {
            // Logging failure must never mask the primary scan outcome.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private static function staticLogWarning(string $message, array $context): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (Throwable) {
            // Logging failure must never mask the primary scan outcome.
        }
    }
}
