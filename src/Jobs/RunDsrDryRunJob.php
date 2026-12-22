<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Closure;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;

final class RunDsrDryRunJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    /**
     * @param  list<string>  $excludedRecordIds
     */
    public function __construct(
        public readonly string $requestId,
        public readonly ?string $tenantId = null,
        public readonly bool $scan = false,
        public readonly array $excludedRecordIds = [],
        public readonly ?string $actorType = null,
        public readonly ?string $actorId = null,
        public int $timeout = 600,
    ) {}

    public function handle(): void
    {
        $container = IlluminateContainer::getInstance();
        $registry = $container->bound(FormBuilderRegistry::class)
            ? $container->make(FormBuilderRegistry::class)
            : null;
        $previousResolver = $registry?->getTenantResolverCallback();
        $teardown = null;

        try {
            if ($registry !== null) {
                $tenantId = $this->tenantId;
                $registry->resolveTenantUsing(static fn (): ?string => $tenantId);
                $initializer = $registry->getJobTenantInitializer();
                if ($initializer !== null) {
                    $maybeTeardown = $initializer($tenantId);
                    if ($maybeTeardown instanceof Closure) {
                        $teardown = $maybeTeardown;
                    }
                }
            }

            /** @var FormDsrRequest|null $request */
            $request = FormDsrRequest::query()
                ->whereKey($this->requestId)
                ->forTenant($this->tenantId)
                ->first();

            if ($request === null) {
                return;
            }

            $actor = $this->resolveActor($this->actorType, $this->actorId);

            $container->make(DsrService::class)->dryRun(
                request: $request,
                by: $actor,
                scan: $this->scan,
                excludedRecordIds: $this->excludedRecordIds,
            );
        } finally {
            if ($teardown instanceof Closure) {
                $teardown();
            }

            $registry?->resolveTenantUsing($previousResolver);
        }
    }

    private function resolveActor(?string $actorType, ?string $actorId): ?Authenticatable
    {
        if (
            $actorType === null
            || $actorId === null
            || ! class_exists($actorType)
            || ! is_subclass_of($actorType, Model::class)
        ) {
            return null;
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $actorType;
        $found = $modelClass::query()->find($actorId);

        return $found instanceof Authenticatable ? $found : null;
    }
}
