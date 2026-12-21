<?php

declare(strict_types=1);

namespace Eidos\Forms\Scanning;

use Carbon\CarbonImmutable;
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

        $scanner = $this->scanners->driver($settings['driver']);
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
            $quarantined = $this->quarantineUpload(
                upload: $current,
                result: ScanResult::infected(
                    signatures: $current->scan_signatures ?? [],
                    engine: $current->scan_driver,
                    engineVersion: $current->scan_engine_version,
                ),
                driver: $current->scan_driver ?? $settings['driver'],
                attempt: $this->clampAttempts($current->scan_attempts),
                scannedAt: $current->scanned_at ?? CarbonImmutable::now('UTC'),
            );

            return ['upload' => $quarantined, 'retry' => false];
        }

        if ($current->status === TempUploadStatus::Uploaded || $current->status === TempUploadStatus::ScanFailed) {
            try {
                $current = $this->ledger->transition($current, TempUploadStatus::Scanning, [
                    'scan_driver' => $this->truncate($this->scanners->driver($settings['driver'])->name(), self::MAX_DRIVER_LENGTH),
                    'scan_status' => 'pending',
                ]);
            } catch (InvalidUploadTransitionException) {
                return ['upload' => $this->findByIdAndTenant($upload->id, $upload->tenant_id), 'retry' => false];
            }
        }

        return $this->executeAndApply(
            upload: $current,
            settings: $settings,
            attempt: $this->clampAttempts($attempt),
            canReleaseForRetry: $canReleaseForRetry,
        );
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

        $this->logWarning('Queued upload scan job entered failed() handler.', [
            'upload_id' => $failed->id,
            'form_key' => $failed->form_key,
            'field_path' => $failed->field_path,
            'driver' => $effectiveDriver,
            'reason' => 'max_attempts_exceeded',
            'attempts' => $attempts,
            'exception' => $exception::class,
        ]);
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
        $settings = $this->resolveSettings($config, $overrides);
        $current = $this->findByIdAndTenant($upload->id, $upload->tenant_id);
        if ($current === null) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        if (! $settings['enabled']) {
            return $this->guardDisabledPromotionStatus($current, $fieldPath);
        }

        if ($current->status === TempUploadStatus::Uploaded) {
            if ($settings['scan_on'] === 'promotion') {
                $current = $this->scanInlineForPromotion($current, $settings);
            } elseif ($current->scan_status === ScanStatus::Skipped->value && ! $settings['require_clean']) {
                return $current;
            } elseif ($settings['promotion_wait_seconds'] > 0) {
                $current = $this->waitForScanCompletion($current, $settings['promotion_wait_seconds']);
            }
        } elseif ($current->status === TempUploadStatus::Scanning && $settings['promotion_wait_seconds'] > 0) {
            $current = $this->waitForScanCompletion($current, $settings['promotion_wait_seconds']);
        }

        if ($current->status === TempUploadStatus::Clean) {
            if ($settings['scan_on'] === 'both' && $this->isRescanStale($current, $settings['rescan_after_minutes'])) {
                $current = $this->scanInlineForPromotion($current, $settings);
            } else {
                return $current;
            }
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
        if ($current === null) {
            throw new InvalidUploadTokenException('The requested upload could not be found.');
        }

        if ($current->status !== TempUploadStatus::ScanFailed) {
            throw new FormBuilderException(
                message: 'This upload cannot be rescanned in its current state.',
                errorCode: self::RESCAN_NOT_ALLOWED_ERROR,
                statusCode: 409,
                context: [
                    'upload_id' => $current->id,
                    'status' => $current->status->value,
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
                'scan_driver' => $this->truncate($this->scanners->driver($settings['driver'])->name(), self::MAX_DRIVER_LENGTH),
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
            $this->resetConnectionRefusedCounter($health->driver, $tenantId);
        }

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
        $scanner = $this->scanners->driver($settings['driver']);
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
            ScanStatus::Infected => [
                'upload' => $this->applyInfectedResult($upload, $result, $effectiveDriver, $engineVersion, $attempt, $now),
                'retry' => false,
            ],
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
            ScanStatus::Unscannable => [
                'upload' => $this->applyUnscannableResult($upload, $result, $effectiveDriver, $engineVersion, $attempt, $now, $settings),
                'retry' => false,
            ],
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
        $this->resetConnectionRefusedCounter($driver, $upload->tenant_id);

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

    private function applyInfectedResult(
        TempUpload $upload,
        ScanResult $result,
        string $driver,
        ?string $engineVersion,
        int $attempt,
        CarbonImmutable $scannedAt,
    ): TempUpload {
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

        if ($reason === 'connection_refused') {
            $this->recordConnectionRefusedFailure($driver, $upload->tenant_id, $engineVersion);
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
            $this->newTempUploadModel()->newQuery()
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

            $this->logWarning('Upload scan encountered a transient error and will retry.', [
                'upload_id' => $upload->id,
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
     */
    private function applyUnscannableResult(
        TempUpload $upload,
        ScanResult $result,
        string $driver,
        ?string $engineVersion,
        int $attempt,
        CarbonImmutable $scannedAt,
        array $settings,
    ): TempUpload {
        $reason = $result->reason ?? 'size_limit';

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

            return $clean;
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
            );
        }

        if ($upload->disk !== $quarantineDisk || $this->normalizePath($upload->path) !== $quarantinePath) {
            $this->deleteTempArtifacts($upload);
        }

        $rejected = $this->ledger->transition($upload, TempUploadStatus::Rejected, [
            'scan_driver' => $driver,
            'scan_status' => ScanStatus::Unscannable->value,
            'scan_engine_version' => $engineVersion,
            'scan_attempts' => $attempt,
            'scanned_at' => $scannedAt,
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

        return $rejected;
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

        return $failed;
    }

    private function quarantineUpload(
        TempUpload $upload,
        ScanResult $result,
        string $driver,
        int $attempt,
        CarbonImmutable $scannedAt,
    ): TempUpload {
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
        $copied = $this->copyObject($sourceStorage, $upload->path, $quarantineStorage, $quarantinePath);

        if (! $copied) {
            $this->logError('Failed to copy upload into private quarantine storage.', [
                'upload_id' => $upload->id,
                'form_key' => $upload->form_key,
                'field_path' => $upload->field_path,
                'driver' => $driver,
                'status' => $upload->status->value,
                'reason' => 'quarantine_move_failed',
            ]);

            return $upload;
        }

        if ($upload->disk !== $quarantineDisk || $this->normalizePath($upload->path) !== $quarantinePath) {
            $this->deleteTempArtifacts($upload);
        }

        $engineVersion = $result->engineVersion !== null
            ? $this->truncate($result->engineVersion, self::MAX_ENGINE_VERSION_LENGTH)
            : null;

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

        return $quarantined;
    }

    private function copyObject(
        Filesystem $sourceStorage,
        string $sourcePath,
        Filesystem $targetStorage,
        string $targetPath,
    ): bool {
        try {
            if (! $sourceStorage->exists($sourcePath)) {
                return false;
            }

            $stream = $sourceStorage->readStream($sourcePath);
            if (is_resource($stream)) {
                try {
                    return $targetStorage->writeStream($targetPath, $stream);
                } finally {
                    fclose($stream);
                }
            }

            $contents = $sourceStorage->get($sourcePath);
            if (! is_string($contents)) {
                return false;
            }

            return $targetStorage->put($targetPath, $contents);
        } catch (Throwable) {
            return false;
        }
    }

    private function deleteTempArtifacts(TempUpload $upload): void
    {
        $sourceStorage = Storage::disk($upload->disk);
        $normalizedPath = $this->normalizePath($upload->path);

        self::safeDelete($sourceStorage, $normalizedPath, $upload->form_key, 'temp_object');

        $baseName = pathinfo($normalizedPath, PATHINFO_FILENAME);
        if (preg_match(self::UUID_PATTERN, $baseName) === 1) {
            $dir = dirname($normalizedPath);
            $sidecarPath = ($dir !== '' && $dir !== '.' ? $dir.'/' : '').strtolower($baseName).'.meta.json';
            self::safeDelete($sourceStorage, $sidecarPath, $upload->form_key, 'temp_sidecar');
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
        $scanner = $this->scanners->driver($settings['driver']);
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
    }

    private function waitForScanCompletion(TempUpload $upload, int $waitSeconds): TempUpload
    {
        $cappedSeconds = min(self::MAX_PROMOTION_WAIT_SECONDS, max(0, $waitSeconds));
        $deadline = hrtime(true) + ($cappedSeconds * 1_000_000_000);
        $current = $upload;

        while (
            in_array($current->status, [TempUploadStatus::Scanning, TempUploadStatus::Uploaded, TempUploadStatus::Processing], true)
            && hrtime(true) < $deadline
        ) {
            usleep(self::PROMOTION_POLL_INTERVAL_MICROSECONDS);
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
            TempUploadStatus::ScanFailed, TempUploadStatus::Rejected => throw UploadScanBlockedException::failed($fieldPath, $upload->id, $upload->scan_status ?? $upload->status->value),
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
            TempUploadStatus::ScanFailed, TempUploadStatus::Rejected => throw UploadScanBlockedException::failed($fieldPath, $upload->id, $upload->scan_status ?? $upload->status->value),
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
        $job = new ScanTempUploadJob(
            uploadId: $upload->id,
            tenantId: $upload->tenant_id,
            driver: $settings['driver'],
            scanOverrides: $overrides ?? [],
            tries: $settings['max_attempts'],
            backoffSeconds: [10, 30, 90],
            timeout: max(1, $settings['timeout_seconds']),
        );

        if ($settings['queue'] !== null) {
            $job->onQueue($settings['queue']);
        }

        if ($this->container->bound(BusDispatcher::class)) {
            $dispatcher = $this->container->make(BusDispatcher::class);
            if ($dispatcher instanceof BusDispatcher) {
                $dispatcher->dispatch($job);

                return;
            }
        }

        dispatch($job);
    }

    private function recordConnectionRefusedFailure(string $driver, ?string $tenantId, ?string $engineVersion): void
    {
        $cache = $this->resolveCache();
        if ($cache === null) {
            return;
        }

        $key = $this->connectionRefusedCacheKey($driver, $tenantId);

        try {
            $current = $cache->get($key);
            $count = is_int($current) ? $current + 1 : 1;
            $cache->put($key, $count, self::UNHEALTHY_WINDOW_SECONDS);
        } catch (Throwable) {
            return;
        }

        if ($count === self::UNHEALTHY_THRESHOLD) {
            $this->dispatchEvent(new ScannerUnhealthy(
                driver: $driver,
                reason: 'connection_refused',
                consecutiveFailures: $count,
                engineVersion: $engineVersion,
                tenantId: $tenantId,
            ));
        }
    }

    private function resetConnectionRefusedCounter(string $driver, int|string|null $tenantId): void
    {
        $cache = $this->resolveCache();
        if ($cache === null) {
            return;
        }

        try {
            $normalizedTenant = TenantContext::normalize($tenantId);
            $cache->forget($this->connectionRefusedCacheKey($driver, $normalizedTenant));
        } catch (Throwable) {
            // Cache failures must never break scanning or health checks.
        }
    }

    private function connectionRefusedCacheKey(string $driver, ?string $tenantId): string
    {
        $safeDriver = preg_replace('/[^a-zA-Z0-9_-]/', '_', $driver) ?? 'default';
        $tenantScope = $tenantId !== null ? hash('sha256', $tenantId) : 'global';

        return "fb:scanner:conn_refused:{$safeDriver}:{$tenantScope}";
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

        $cache = $this->container->make('cache.store');

        return $cache instanceof CacheRepository ? $cache : null;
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

    private static function safeDelete(Filesystem $storage, string $path, string $formKey, string $kind): void
    {
        if ($path === '') {
            return;
        }

        try {
            if (! $storage->exists($path)) {
                return;
            }

            if (! $storage->delete($path)) {
                self::staticLogWarning('Failed to delete temporary upload artifact.', [
                    'form_key' => $formKey,
                    'artifact' => $kind,
                ]);
            }
        } catch (Throwable $exception) {
            self::staticLogWarning('Exception while deleting temporary upload artifact.', [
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
