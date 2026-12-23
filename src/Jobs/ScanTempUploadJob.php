<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Closure;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Scanning\ScanCoordinator;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class ScanTempUploadJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  array<string, mixed>  $scanOverrides
     * @param  list<int>  $backoffSeconds
     */
    public function __construct(
        public readonly string $uploadId,
        public readonly int|string|null $tenantId = null,
        public readonly ?string $driver = null,
        public readonly array $scanOverrides = [],
        public int $tries = 3,
        public array $backoffSeconds = [10, 30, 90],
        public int $timeout = 60,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return $this->backoffSeconds;
    }

    public function handle(): void
    {
        $container = IlluminateContainer::getInstance();
        $coordinator = $container->make(ScanCoordinator::class);

        $registry = $container->bound(FormBuilderRegistry::class)
            ? $container->make(FormBuilderRegistry::class)
            : null;
        $previousResolver = $registry?->getTenantResolverCallback();
        $normalizedTenantId = TenantContext::normalize($this->tenantId);
        $teardown = null;

        try {
            if ($registry !== null) {
                $registry->resolveTenantUsing(static fn (): ?string => $normalizedTenantId);
                $initializer = $registry->getJobTenantInitializer();
                if ($initializer !== null) {
                    $maybeTeardown = $initializer($normalizedTenantId);
                    if ($maybeTeardown instanceof Closure) {
                        $teardown = $maybeTeardown;
                    }
                }
            }

            $upload = $coordinator->findByIdAndTenant($this->uploadId, $normalizedTenantId);
            if ($upload === null) {
                return;
            }

            $overrides = $this->effectiveOverrides();
            $jobAttempt = $this->attempts();
            $attempt = max($jobAttempt > 0 ? $jobAttempt : 1, $upload->scan_attempts + 1);
            $isAsyncJob = $this->job !== null && ! ($this->job instanceof SyncJob);
            $canReleaseForRetry = $isAsyncJob && $attempt < max(1, $this->tries);

            $outcome = $coordinator->runScanAttempt(
                upload: $upload,
                overrides: $overrides,
                attempt: $attempt,
                canReleaseForRetry: $canReleaseForRetry,
            );

            if ($outcome['retry'] && $isAsyncJob) {
                $delayIndex = max(0, $attempt - 1);
                $delay = $this->backoffSeconds[$delayIndex]
                    ?? ($this->backoffSeconds !== [] ? $this->backoffSeconds[count($this->backoffSeconds) - 1] : 90);

                $this->release(max(1, $delay));

                return;
            }

            if (
                $isAsyncJob
                && $outcome['upload'] !== null
                && $outcome['upload']->status === TempUploadStatus::ScanFailed
            ) {
                $this->logError($container, 'Upload scan job exhausted attempts and ended in scan_failed.', [
                    'upload_id' => $this->uploadId,
                    'tenant_id' => $normalizedTenantId,
                    'driver' => $outcome['upload']->scan_driver ?? $this->driver,
                    'attempts' => $attempt,
                ]);

                $this->fail(new RuntimeException(
                    "Upload scan failed after {$attempt} attempt(s) for upload [{$this->uploadId}].",
                ));
            }
        } finally {
            if ($teardown instanceof Closure) {
                try {
                    $teardown();
                } catch (Throwable $teardownException) {
                    $this->logError($container, 'Upload scan job tenant teardown failed.', [
                        'upload_id' => $this->uploadId,
                        'tenant_id' => $normalizedTenantId,
                        'driver' => $this->driver,
                        'attempts' => $this->attempts(),
                        'exception' => $teardownException::class,
                    ]);
                }
            }

            $registry?->resolveTenantUsing($previousResolver);
        }
    }

    public function failed(Throwable $exception): void
    {
        $container = IlluminateContainer::getInstance();
        $registry = $container->bound(FormBuilderRegistry::class)
            ? $container->make(FormBuilderRegistry::class)
            : null;
        $previousResolver = $registry?->getTenantResolverCallback();
        $normalizedTenantId = TenantContext::normalize($this->tenantId);
        $attempts = $this->attempts();
        $teardown = null;

        $this->logError($container, 'Upload scan job failed.', [
            'upload_id' => $this->uploadId,
            'tenant_id' => $normalizedTenantId,
            'driver' => $this->driver,
            'attempts' => $attempts,
            'exception' => $exception::class,
        ]);

        try {
            if (! $container->bound(ScanCoordinator::class)) {
                return;
            }

            if ($registry !== null) {
                $registry->resolveTenantUsing(static fn (): ?string => $normalizedTenantId);
                $initializer = $registry->getJobTenantInitializer();
                if ($initializer !== null) {
                    $maybeTeardown = $initializer($normalizedTenantId);
                    if ($maybeTeardown instanceof Closure) {
                        $teardown = $maybeTeardown;
                    }
                }
            }

            $coordinator = $container->make(ScanCoordinator::class);
            $coordinator->markJobFailed(
                uploadId: $this->uploadId,
                tenantId: $normalizedTenantId,
                driver: $this->driver,
                overrides: $this->effectiveOverrides(),
                exception: $exception,
            );
        } catch (Throwable $hookException) {
            $this->logError($container, 'Upload scan job failed() handler threw an error.', [
                'upload_id' => $this->uploadId,
                'tenant_id' => $normalizedTenantId,
                'driver' => $this->driver,
                'attempts' => $attempts,
                'exception' => $hookException::class,
            ]);
        } finally {
            if ($teardown instanceof Closure) {
                try {
                    $teardown();
                } catch (Throwable $teardownException) {
                    $this->logError($container, 'Upload scan job failed() tenant teardown failed.', [
                        'upload_id' => $this->uploadId,
                        'tenant_id' => $normalizedTenantId,
                        'driver' => $this->driver,
                        'attempts' => $attempts,
                        'exception' => $teardownException::class,
                    ]);
                }
            }

            $registry?->resolveTenantUsing($previousResolver);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function effectiveOverrides(): array
    {
        $overrides = $this->scanOverrides;
        if ($this->driver !== null && trim($this->driver) !== '') {
            $overrides['driver'] = trim($this->driver);
        }

        return $overrides;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logError(IlluminateContainer $container, string $message, array $context): void
    {
        try {
            if ($container->bound('log')) {
                Log::error($message, $context);
            }
        } catch (Throwable) {
            // Logging failure must never disrupt job cleanup.
        }
    }
}
