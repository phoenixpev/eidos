<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Closure;
use Eidos\Forms\Exceptions\FormClosedException;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\Exceptions\QuotaExceededException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Submissions\UndoSendCoordinator;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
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
            $this->logEvent($container, 'warning', 'Deferred submission row not found.', [
                'submission_id' => $this->deferredSubmissionId,
                'tenant_id_hash' => self::hashCorrelation($this->tenantId !== null ? (string) $this->tenantId : null),
                'reason_code' => 'record_not_found',
            ]);

            return;
        }

        if (! $store->claimForProcessing($this->deferredSubmissionId, $this->tenantId)) {
            $this->logEvent($container, 'warning', 'Deferred submission claim skipped.', [
                ...$this->correlationContext($row),
                'status' => DeferredSubmissionStore::stringProperty($row, 'status'),
                'attempt' => $this->intProperty($row, 'attempts', 0),
                'max_attempts' => $this->intProperty($row, 'max_attempts', $this->tries),
                'started_at' => DeferredSubmissionStore::stringProperty($row, 'started_at'),
            ]);

            return;
        }

        $claimed = $store->findByIdAndTenant($this->deferredSubmissionId, $this->tenantId);
        if ($claimed === null) {
            $this->logEvent($container, 'warning', 'Claimed deferred submission row disappeared.', [
                ...$this->correlationContext($row),
                'reason_code' => 'record_not_found',
            ]);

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
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'invalid_form');
                $this->logEvent($container, 'error', 'Deferred submission references an invalid form class.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'invalid_form',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                ]);

                return;
            }

            try {
                $decoded = $store->decryptPayload($claimed);
            } catch (DecryptException|JsonException $exception) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'payload_verification_failed');
                $this->logEvent($container, 'error', 'Failed to verify encrypted deferred submission payload.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'payload_verification_failed',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                    'exception' => $exception::class,
                ]);

                return;
            }

            $form = $container->make($formClass);
            if (! $form instanceof AbstractForm) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'invalid_form');
                $this->logEvent($container, 'error', 'Unable to resolve form class for deferred submission.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'invalid_form',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                ]);

                return;
            }

            $subjectType = DeferredSubmissionStore::stringProperty($claimed, 'subject_type');
            $subjectId = DeferredSubmissionStore::stringProperty($claimed, 'subject_id');
            if ($subjectType !== null && $subjectId !== null) {
                if (! class_exists($subjectType) || ! is_subclass_of($subjectType, Model::class)) {
                    $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'invalid_form');
                    $this->logEvent($container, 'error', 'Deferred submission references an invalid subject model class.', [
                        ...$this->correlationContext($claimed),
                        'reason_code' => 'invalid_form',
                        'attempt' => $this->intProperty($claimed, 'attempts', 1),
                        'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                    ]);

                    return;
                }

                /** @var class-string<Model> $subjectClass */
                $subjectClass = $subjectType;
                $record = $subjectClass::query()->find($subjectId);
                if (! $record instanceof Model) {
                    $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'record_not_found');
                    $this->logEvent($container, 'warning', 'Deferred submission target record could not be found.', [
                        ...$this->correlationContext($claimed),
                        'reason_code' => 'record_not_found',
                        'attempt' => $this->intProperty($claimed, 'attempts', 1),
                        'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                    ]);

                    return;
                }

                $form->forRecord($record);
            }

            $undoSend = $container->bound(UndoSendCoordinator::class)
                ? $container->make(UndoSendCoordinator::class)
                : new UndoSendCoordinator($store, container: $container);

            if (! $undoSend->claimLinkedSubmissionForProcessing($claimed, $decoded)) {
                $this->logEvent($container, 'warning', 'Deferred submission aborted because linked form submission was cancelled.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'cancelled',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                ]);

                return;
            }

            try {
                $result = $form->processDeferredSubmission($container, $claimed, $decoded);
            } catch (FormClosedException $exception) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'form_closed');
                $this->logEvent($container, 'warning', 'Deferred submission rejected because the form is closed.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'form_closed',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                    'exception' => $exception::class,
                ]);

                return;
            } catch (QuotaExceededException $exception) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'quota_exceeded');
                $this->logEvent($container, 'warning', 'Deferred submission rejected because the form quota is exhausted.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'quota_exceeded',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                    'exception' => $exception::class,
                ]);

                return;
            } catch (OptimisticLockException $exception) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'optimistic_lock_conflict');
                $this->logEvent($container, 'warning', 'Deferred submission hit an optimistic lock conflict.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'optimistic_lock_conflict',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                    'exception' => $exception::class,
                ]);

                return;
            } catch (InvalidContextTokenException|DecryptException|JsonException $exception) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'payload_verification_failed');
                $this->logEvent($container, 'error', 'Deferred submission payload verification failed during execution.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'payload_verification_failed',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                    'exception' => $exception::class,
                ]);

                return;
            } catch (FormValidationException $exception) {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'validation_failed');
                $this->logEvent($container, 'warning', 'Deferred submission failed validation during execution.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'validation_failed',
                    'attempt' => $this->intProperty($claimed, 'attempts', 1),
                    'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
                    'exception' => $exception::class,
                ]);

                return;
            } catch (Throwable $exception) {
                $attempts = $this->intProperty($claimed, 'attempts', 1);
                $maxAttempts = max(1, $this->intProperty($claimed, 'max_attempts', $this->tries));

                if ($attempts >= $maxAttempts) {
                    $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'max_attempts_exceeded');
                    $this->logEvent($container, 'error', 'Deferred submission exhausted maximum retry attempts.', [
                        ...$this->correlationContext($claimed),
                        'reason_code' => 'max_attempts_exceeded',
                        'attempt' => $attempts,
                        'max_attempts' => $maxAttempts,
                        'exception' => $exception::class,
                    ]);
                    $this->fail($exception);

                    return;
                }

                $store->markRequeued($this->deferredSubmissionId, $this->tenantId, 'processing_failed');
                $this->logEvent($container, 'warning', 'Deferred submission failed transiently and was requeued.', [
                    ...$this->correlationContext($claimed),
                    'reason_code' => 'processing_failed',
                    'attempt' => $attempts,
                    'max_attempts' => $maxAttempts,
                    'exception' => $exception::class,
                ]);

                throw $exception;
            }

            $store->markCompleted($this->deferredSubmissionId, $this->tenantId, $result);
        } finally {
            if ($teardown instanceof Closure) {
                try {
                    $teardown();
                } catch (Throwable $teardownException) {
                    $this->logEvent($container, 'error', 'Deferred submission tenant teardown failed.', [
                        ...$this->correlationContext($claimed),
                        'reason_code' => 'processing_failed',
                        'attempt' => $this->intProperty($claimed, 'attempts', 1),
                        'max_attempts' => $this->intProperty($claimed, 'max_attempts', $this->tries),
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

        try {
            if (! $container->bound(DeferredSubmissionStore::class)) {
                return;
            }

            $store = $container->make(DeferredSubmissionStore::class);
            $row = $store->findByIdAndTenant($this->deferredSubmissionId, $this->tenantId);
            $currentStatus = $row !== null ? DeferredSubmissionStore::stringProperty($row, 'status') : null;

            if ($currentStatus !== 'failed' && $currentStatus !== 'completed' && $currentStatus !== 'cancelled') {
                $store->markFailed($this->deferredSubmissionId, $this->tenantId, 'max_attempts_exceeded');
            }

            $context = $row !== null
                ? $this->correlationContext($row)
                : [
                    'submission_id' => $this->deferredSubmissionId,
                    'tenant_id_hash' => self::hashCorrelation($this->tenantId !== null ? (string) $this->tenantId : null),
                ];

            $this->logEvent($container, 'error', 'Deferred submission job entered failed() handler.', [
                ...$context,
                'reason_code' => $row !== null && $currentStatus === 'failed'
                    ? DeferredSubmissionStore::sanitizeReasonCode(DeferredSubmissionStore::stringProperty($row, 'error_message') ?? 'max_attempts_exceeded')
                    : 'max_attempts_exceeded',
                'exception' => $exception::class,
            ]);
        } catch (Throwable $hookException) {
            $this->logEvent($container, 'error', 'Deferred submission failed() handler threw an error.', [
                'submission_id' => $this->deferredSubmissionId,
                'tenant_id_hash' => self::hashCorrelation($this->tenantId !== null ? (string) $this->tenantId : null),
                'reason_code' => 'processing_failed',
                'exception' => $hookException::class,
            ]);
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function correlationContext(object $row): array
    {
        return [
            'submission_id' => DeferredSubmissionStore::stringProperty($row, 'id') ?? $this->deferredSubmissionId,
            'form_id' => DeferredSubmissionStore::stringProperty($row, 'form_key'),
            'tenant_id_hash' => self::hashCorrelation(DeferredSubmissionStore::stringProperty($row, 'tenant_id')),
            'idempotency_hash' => DeferredSubmissionStore::stringProperty($row, 'idempotency_hash'),
        ];
    }

    private function intProperty(object $row, string $property, int $default): int
    {
        if (! property_exists($row, $property)) {
            return $default;
        }

        $value = $row->{$property};

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private static function hashCorrelation(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return hash('sha256', $value);
    }

    /**
     * @param  'error'|'warning'  $level
     * @param  array<string, mixed>  $context
     */
    private function logEvent(IlluminateContainer $container, string $level, string $message, array $context): void
    {
        try {
            if (! $container->bound('log')) {
                return;
            }

            if ($level === 'error') {
                Log::error($message, $context);
            } else {
                Log::warning($message, $context);
            }
        } catch (Throwable) {
            // Logging failures must never disrupt job processing or failed() cleanup.
        }
    }
}
