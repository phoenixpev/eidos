<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Enums\UploadSessionStatus;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Uploads\CompleteUploadRequest;
use Eidos\Forms\Uploads\FinalizeResumableUpload;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

final class FinalizeResumableUploadJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    /**
     * @param  list<array{partNumber: int, etag: string}>  $parts
     * @param  list<string>  $acceptedTypes
     * @param  array<string, mixed>  $scanOverrides
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly int|string|null $tenantId = null,
        public readonly array $parts = [],
        public readonly ?string $clientSha256 = null,
        public readonly array $acceptedTypes = [],
        public readonly ?int $maxFileSizeBytes = null,
        public readonly ?string $checksumAlgorithm = null,
        public readonly array $scanOverrides = [],
        public int $tries = 3,
        public int $timeout = 300,
    ) {}

    public function handle(): void
    {
        $container = IlluminateContainer::getInstance();
        $finalizer = $container->make(FinalizeResumableUpload::class);

        $this->runWithTenantContext($container, function (?string $normalizedTenantId) use ($finalizer): void {
            $query = FormUploadSession::query()->where('id', $this->sessionId);
            if ($normalizedTenantId === null) {
                $query->whereNull('tenant_id');
            } else {
                $query->where('tenant_id', $normalizedTenantId);
            }

            $session = $query->first();
            if (! $session instanceof FormUploadSession || $session->status->isTerminal()) {
                return;
            }

            $finalizer->runFinalization(
                session: $session,
                request: new CompleteUploadRequest(
                    parts: $this->parts,
                    clientSha256: $this->clientSha256,
                    acceptedTypes: $this->acceptedTypes,
                    maxFileSizeBytes: $this->maxFileSizeBytes,
                    checksumAlgorithm: $this->checksumAlgorithm,
                ),
                scanOverrides: $this->scanOverrides !== [] ? $this->scanOverrides : null,
                alreadyClaimed: true,
            );
        });
    }

    public function failed(Throwable $exception): void
    {
        $container = IlluminateContainer::getInstance();
        $normalizedTenantId = TenantContext::normalize($this->tenantId);

        $this->logError($container, 'Resumable upload finalization job failed.', [
            'session_id' => $this->sessionId,
            'tenant_id' => $normalizedTenantId,
            'exception_class' => $exception::class,
        ]);

        try {
            $this->runWithTenantContext($container, function (?string $tenantId): void {
                $query = FormUploadSession::query()
                    ->where('id', $this->sessionId)
                    ->whereIn('status', [UploadSessionStatus::Active->value, UploadSessionStatus::Completing->value]);

                if ($tenantId === null) {
                    $query->whereNull('tenant_id');
                } else {
                    $query->where('tenant_id', $tenantId);
                }

                $query->toBase()->update([
                    'status' => UploadSessionStatus::Failed->value,
                    'error' => 'finalize_failed',
                    'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
                ]);
            });
        } catch (Throwable $hookException) {
            $this->logError($container, 'Resumable upload finalization job failed() handler threw an error.', [
                'session_id' => $this->sessionId,
                'tenant_id' => $normalizedTenantId,
                'exception_class' => $hookException::class,
            ]);
        }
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
                    $this->logError($container, 'Resumable upload finalization job tenant teardown failed.', [
                        'session_id' => $this->sessionId,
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
}
