<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Closure;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use JsonException;
use ReflectionClass;
use Throwable;

final class ProcessDeferredSubmissionJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  list<int>  $backoffSeconds
     */
    public function __construct(
        public readonly string $deferredSubmissionId,
        public readonly int|string|null $tenantId = null,
        public int $tries = 3,
        public array $backoffSeconds = [10, 60, 300],
        public int $timeout = 120,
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
        $store = $container->make(DeferredSubmissionStore::class);

        $row = $store->findByIdAndTenant($this->deferredSubmissionId, $this->tenantId);
        if ($row === null) {
            return;
        }

        if (! $store->claimForProcessing($this->deferredSubmissionId, $this->tenantId)) {
            return;
        }

        $claimed = $store->findByIdAndTenant($this->deferredSubmissionId, $this->tenantId);
        if ($claimed === null) {
            return;
        }

        $rowTenantId = DeferredSubmissionStore::stringProperty($claimed, 'tenant_id');
        $registry = $container->bound(FormBuilderRegistry::class)
            ? $container->make(FormBuilderRegistry::class)
            : null;
        $previousResolver = $registry?->getTenantResolverCallback();
        $teardown = null;

        try {
            if ($registry !== null) {
                $registry->resolveTenantUsing(static fn (): ?string => $rowTenantId);
                $initializer = $registry->getJobTenantInitializer();
                if ($initializer !== null) {
                    $maybeTeardown = $initializer($rowTenantId);
                    if ($maybeTeardown instanceof Closure) {
                        $teardown = $maybeTeardown;
                    }
                }
            }

            $formClass = DeferredSubmissionStore::stringProperty($claimed, 'form_class') ?? '';
            if (
                $formClass === ''
                || ! class_exists($formClass)
                || ! is_subclass_of($formClass, AbstractForm::class)
                || ! (new ReflectionClass($formClass))->isInstantiable()
            ) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'Invalid form class for deferred submission.');

                return;
            }

            try {
                $decoded = $store->decryptPayload($claimed);
            } catch (DecryptException|JsonException) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'Failed to verify encrypted deferred submission payload.');

                return;
            }

            $form = $container->make($formClass);
            if (! $form instanceof AbstractForm) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'Unable to resolve form class for deferred submission.');

                return;
            }

            $subjectType = DeferredSubmissionStore::stringProperty($claimed, 'subject_type');
            $subjectId = DeferredSubmissionStore::stringProperty($claimed, 'subject_id');
            if ($subjectType !== null && $subjectId !== null) {
                if (! class_exists($subjectType) || ! is_subclass_of($subjectType, Model::class)) {
                    $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'Invalid subject model class for deferred submission.');

                    return;
                }

                /** @var class-string<Model> $subjectClass */
                $subjectClass = $subjectType;
                $record = $subjectClass::query()->find($subjectId);
                if (! $record instanceof Model) {
                    $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'The target record could not be found.');

                    return;
                }

                $form->forRecord($record);
            }

            try {
                $result = $form->processDeferredSubmission($container, $claimed, $decoded);
            } catch (OptimisticLockException|InvalidContextTokenException|DecryptException|JsonException|FormValidationException $exception) {
                $store->markFailed(
                    $this->deferredSubmissionId,
                    $this->tenantId,
                    $exception->getMessage(),
                );

                return;
            } catch (Throwable $exception) {
                $rawAttempts = property_exists($claimed, 'attempts') ? $claimed->attempts : 1;
                $rawMaxAttempts = property_exists($claimed, 'max_attempts') ? $claimed->max_attempts : $this->tries;
                $attempts = is_int($rawAttempts) ? $rawAttempts : (is_numeric($rawAttempts) ? (int) $rawAttempts : 1);
                $maxAttempts = is_int($rawMaxAttempts) ? $rawMaxAttempts : (is_numeric($rawMaxAttempts) ? (int) $rawMaxAttempts : $this->tries);

                if ($attempts >= max(1, $maxAttempts)) {
                    $store->markFailed(
                        $this->deferredSubmissionId,
                        $this->tenantId,
                        $exception->getMessage(),
                    );

                    return;
                }

                $store->markRequeued(
                    $this->deferredSubmissionId,
                    $this->tenantId,
                    $exception->getMessage(),
                );

                throw $exception;
            }

            $store->markCompleted($this->deferredSubmissionId, $this->tenantId, $result);
        } finally {
            if ($teardown instanceof Closure) {
                try {
                    $teardown();
                } catch (Throwable) {
                    // Teardown errors must not mask tenant resolver restoration or job outcome.
                }
            }

            $registry?->resolveTenantUsing($previousResolver);
        }
    }

    public function failed(Throwable $exception): void
    {
        try {
            $container = IlluminateContainer::getInstance();
            if (! $container->bound(DeferredSubmissionStore::class)) {
                return;
            }

            $store = $container->make(DeferredSubmissionStore::class);
            $store->markFailed(
                $this->deferredSubmissionId,
                $this->tenantId,
                $exception->getMessage(),
            );
        } catch (Throwable) {
            // Never throw from failed() safety net.
        }
    }
}
