<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Closure;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Duplicates\DuplicateCheck;
use Eidos\Forms\Duplicates\DuplicateDetectionService;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs post-submit silent duplicate detection off the request path.
 *
 * Intentionally avoids SerializesModels and stores scalar/plain-array arguments only.
 */
final class RunSilentDuplicateCheckJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

    /**
     * @param  array<string, mixed>  $values  Normalized plain values keyed by field path.
     */
    public function __construct(
        public readonly string $formKey,
        public readonly string $fieldPath,
        public readonly array $values,
        public readonly int|string|null $tenantId = null,
        public readonly ?string $submissionId = null,
        public readonly int|string|null $ignoreKey = null,
        public readonly ?string $checkName = null,
        public int $tries = 3,
        public int $timeout = 30,
    ) {}

    public function handle(): void
    {
        $container = IlluminateContainer::getInstance();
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

            if ($registry === null || ! $registry->hasForm($this->formKey)) {
                return;
            }

            $form = $registry->resolve($this->formKey);
            $check = $this->resolveCheckFromForm($form);
            if (! $check instanceof DuplicateCheck) {
                return;
            }

            $service = $container->bound(DuplicateDetectionService::class)
                ? $container->make(DuplicateDetectionService::class)
                : new DuplicateDetectionService($container);

            $service->runSilentCheck(
                check: $check,
                formKey: $this->formKey,
                fieldPath: $this->fieldPath,
                normalizedValues: $this->values,
                tenantId: $normalizedTenantId,
                submissionId: $this->submissionId,
                ignoreKey: $this->ignoreKey,
            );
        } finally {
            if ($teardown instanceof Closure) {
                try {
                    $teardown();
                } catch (Throwable $teardownException) {
                    $this->logError($container, 'Silent duplicate check job tenant teardown failed.', [
                        'form_key' => $this->formKey,
                        'field' => $this->fieldPath,
                        'tenant_id' => $normalizedTenantId,
                        'submission_id' => $this->submissionId,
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

        $this->logError($container, 'Silent duplicate check job failed.', [
            'form_key' => $this->formKey,
            'field' => $this->fieldPath,
            'tenant_id' => TenantContext::normalize($this->tenantId),
            'submission_id' => $this->submissionId,
            'exception' => $exception::class,
        ]);
    }

    private function resolveCheckFromForm(AbstractForm $form): ?DuplicateCheck
    {
        if ($this->checkName !== null && $this->checkName !== '') {
            if (preg_match('/^form:(\d+)\z/', $this->checkName, $matches) === 1) {
                $checks = $form->getConfig()->getDuplicateChecks();

                return $checks[(int) $matches[1]] ?? null;
            }

            if (method_exists($form, 'getDuplicateCheck')) {
                $named = $form->getDuplicateCheck($this->checkName);
                if ($named instanceof DuplicateCheck) {
                    return $named;
                }
            }
        }

        return $this->findFieldCheck($form->resolvedSchema(), null);
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findFieldCheck(array $nodes, ?string $prefix): ?DuplicateCheck
    {
        $normalizedTarget = preg_replace('/\.\d+(?=\.|\z)/', '.*', $this->fieldPath) ?? $this->fieldPath;

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $blockPrefix = "{$containerPath}.*.{$node->getDataKey()}";

                foreach ($node->getBlocks() as $block) {
                    $found = $this->findFieldCheck($block->getSchema(), $blockPrefix);
                    if ($found !== null) {
                        return $found;
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $repeaterPrefix = "{$containerPath}.*";
                $children = [...$node->getChildren(), ...$node->getPivotSchema()];

                $found = $this->findFieldCheck($children, $repeaterPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findFieldCheck($node->getChildren(), $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $nodePath = $node->getPath();
            if ($path !== $this->fieldPath && $path !== $normalizedTarget && $nodePath !== $this->fieldPath && $nodePath !== $normalizedTarget) {
                continue;
            }

            if (method_exists($node, 'getDuplicateCheck')) {
                $check = $node->getDuplicateCheck();
                if ($check instanceof DuplicateCheck) {
                    return $check;
                }
            }
        }

        return null;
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
