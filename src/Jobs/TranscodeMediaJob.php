<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Closure;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\MediaTranscoded;
use Eidos\Forms\Events\MediaTranscodeFailed;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Media\TranscodeProfile;
use Eidos\Forms\Media\TranscoderManager;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

final class TranscodeMediaJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /** @var list<int> */
    public array $backoff = [15, 60];

    private bool $failedEventEmitted = false;

    /**
     * @param  list<string>  $profileArgs
     */
    public function __construct(
        public readonly string $sourceUploadId,
        public readonly string $targetMime,
        public readonly string $variant = 'transcoded',
        public readonly array $profileArgs = [],
        public readonly ?float $posterFrameSeconds = null,
        public readonly int|string|null $tenantId = null,
        public readonly ?string $driver = null,
        public int $tries = 2,
        public int $timeout = 720,
    ) {}

    public function handle(): void
    {
        $container = IlluminateContainer::getInstance();
        $manager = $container->make(TranscoderManager::class);

        $this->runWithTenantContext($container, function (?string $normalizedTenantId) use ($container, $manager): void {
            $source = $this->findSource($normalizedTenantId);
            // Security invariant: transcoding runs ONLY on status === 'clean' rows.
            if ($source === null || $source->status !== TempUploadStatus::Clean) {
                return;
            }

            $profile = $this->profileArgs !== [] || $this->posterFrameSeconds !== null
                ? new TranscodeProfile(
                    targetMime: $this->targetMime,
                    variant: $this->variant,
                    args: $this->profileArgs,
                    posterFrameSeconds: $this->posterFrameSeconds,
                )
                : $manager->resolveProfile($this->targetMime);

            try {
                $derived = $manager->transcode($source, $profile, $this->driver);
            } catch (Throwable $exception) {
                // On queued runs ($this->job !== null), emit MediaTranscodeFailed once in failed() instead of on retries.
                if ($this->job === null) {
                    $this->emitFailedEvent($container, $source, $normalizedTenantId, $exception);
                }

                throw $exception;
            }

            if ($derived->id !== $source->id) {
                $this->dispatchEvent($container, new MediaTranscoded(
                    sourceUploadId: $source->id,
                    derivedUploadId: $derived->id,
                    formKey: $source->form_key,
                    fieldPath: $source->field_path,
                    tenantId: $source->tenant_id,
                    variant: $derived->variant,
                    targetMime: $derived->detected_mime ?? $this->targetMime,
                    size: $derived->size,
                ));
            }
        });
    }

    public function failed(Throwable $exception): void
    {
        $container = IlluminateContainer::getInstance();
        $normalizedTenantId = TenantContext::normalize($this->tenantId);

        $this->logError($container, 'Media transcode job failed.', [
            'source_upload_id' => $this->sourceUploadId,
            'tenant_id' => $normalizedTenantId,
            'target_mime' => $this->targetMime,
            'driver' => $this->driver,
            'exception_class' => $exception::class,
        ]);

        /** @var TempUpload|null $source */
        $source = null;

        try {
            $this->runWithTenantContext($container, function (?string $tenantId) use (&$source): void {
                $source = $this->findSource($tenantId);
            });
        } catch (Throwable $hookException) {
            $this->logError($container, 'Media transcode job failed() lookup threw an error.', [
                'source_upload_id' => $this->sourceUploadId,
                'tenant_id' => $normalizedTenantId,
                'exception_class' => $hookException::class,
            ]);
        }

        $this->emitFailedEvent($container, $source, $normalizedTenantId, $exception);
    }

    private function emitFailedEvent(
        IlluminateContainer $container,
        ?TempUpload $source,
        ?string $normalizedTenantId,
        Throwable $exception,
    ): void {
        if ($this->failedEventEmitted) {
            return;
        }

        $this->failedEventEmitted = true;

        $this->dispatchEvent($container, new MediaTranscodeFailed(
            sourceUploadId: $source?->id ?? $this->sourceUploadId,
            formKey: $source?->form_key ?? '',
            fieldPath: $source?->field_path ?? '',
            tenantId: $source?->tenant_id ?? $normalizedTenantId,
            targetMime: $this->targetMime,
            reason: $this->safeFailureReason($exception),
        ));
    }

    /**
     * @param  Closure(?string): void  $callback
     */
    private function runWithTenantContext(IlluminateContainer $container, Closure $callback): void
    {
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

            $callback($normalizedTenantId);
        } finally {
            if ($teardown instanceof Closure) {
                try {
                    $teardown();
                } catch (Throwable $teardownException) {
                    $this->logError($container, 'Media transcode job tenant teardown failed.', [
                        'source_upload_id' => $this->sourceUploadId,
                        'tenant_id' => $normalizedTenantId,
                        'exception_class' => $teardownException::class,
                    ]);
                }
            }

            $registry?->resolveTenantUsing($previousResolver);
        }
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

    private function findSource(?string $normalizedTenantId): ?TempUpload
    {
        $query = TempUpload::query()->where('id', $this->sourceUploadId);
        if ($normalizedTenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenantId);
        }

        $record = $query->first();

        return $record instanceof TempUpload ? $record : null;
    }

    private function safeFailureReason(Throwable $exception): string
    {
        $message = strtolower(trim($exception->getMessage()));
        if (preg_match('/^[a-z0-9_]{1,64}$/', $message) === 1) {
            return $message;
        }

        return 'transcode_failed';
    }

    private function dispatchEvent(IlluminateContainer $container, object $event): void
    {
        if (! $container->bound('events')) {
            return;
        }

        $container->make('events')->dispatch($event);
    }
}
