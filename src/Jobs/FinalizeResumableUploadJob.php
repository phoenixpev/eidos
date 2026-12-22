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
use Throwable;

final class FinalizeResumableUploadJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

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
        } finally {
            if ($teardown instanceof Closure) {
                try {
                    $teardown();
                } catch (Throwable) {
                    // Teardown failure must never mask primary exception.
                }
            }

            $registry?->resolveTenantUsing($previousResolver);
        }
    }

    public function failed(Throwable $exception): void
    {
        $normalizedTenantId = TenantContext::normalize($this->tenantId);
        $query = FormUploadSession::query()
            ->where('id', $this->sessionId)
            ->whereIn('status', [UploadSessionStatus::Active->value, UploadSessionStatus::Completing->value]);

        if ($normalizedTenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenantId);
        }

        $query->toBase()->update([
            'status' => UploadSessionStatus::Failed->value,
            'error' => 'finalize_failed',
            'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ]);
    }
}
