<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Closure;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Privacy\Retention\RetentionRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;

final class RunRetentionJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly bool $dryRun = false,
        public readonly ?string $onlyResource = null,
        public readonly ?string $onlyForm = null,
        public readonly ?string $tenantId = null,
        public readonly bool $singleTenantOnly = false,
        public readonly ?int $chunkSize = null,
        public readonly ?int $maxSeconds = null,
        public readonly string $triggeredBy = 'schedule',
        public readonly ?string $actorType = null,
        public readonly ?string $actorId = null,
        public int $timeout = 1860,
    ) {}

    public function handle(): void
    {
        $container = IlluminateContainer::getInstance();

        if ($this->triggeredBy === 'schedule') {
            $enabled = $container->bound('config')
                && $container->make('config')->get('form-builder.privacy.retention.enabled', false) === true;
            if (! $enabled) {
                return;
            }
        }

        $registry = $container->bound(FormBuilderRegistry::class)
            ? $container->make(FormBuilderRegistry::class)
            : null;
        $previousResolver = $registry?->getTenantResolverCallback();
        $teardown = null;

        try {
            if ($registry !== null && ($this->tenantId !== null || $this->singleTenantOnly)) {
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

            $actor = $this->resolveActor($this->actorType, $this->actorId);

            $container->make(RetentionRunner::class)->run(
                dryRun: $this->dryRun,
                onlyResource: $this->onlyResource,
                onlyForm: $this->onlyForm,
                tenantId: $this->tenantId,
                singleTenantOnly: $this->singleTenantOnly,
                chunkSize: $this->chunkSize,
                maxSeconds: $this->maxSeconds,
                triggeredBy: $this->triggeredBy,
                actor: $actor,
                throwOnLock: false,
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
