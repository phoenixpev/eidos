<?php

declare(strict_types=1);

namespace Eidos\Forms\Security;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use ReflectionMethod;

final class FormLogRedactionTap
{
    public function __construct(
        private readonly ?RedactingLogProcessor $processor = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Attach RedactingLogProcessor (or an Octane-safe container proxy) to a Laravel/Monolog logger channel.
     */
    public function __invoke(mixed $logger): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $target = $this->resolveTargetLogger($logger);
        if (! is_object($target) || ! method_exists($target, 'pushProcessor')) {
            return;
        }

        $candidate = $this->processor ?? $this->createContainerProxy($this->container);

        if ($this->alreadyAttached($target, $candidate)) {
            return;
        }

        $pushProcessor = new ReflectionMethod($target, 'pushProcessor');
        if ($pushProcessor->isPublic()) {
            $pushProcessor->invoke($target, $candidate);
        }
    }

    private function isEnabled(): bool
    {
        $container = $this->container ?? IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return true;
        }

        return $container->make('config')->get('form-builder.security.redact_logs', true) !== false;
    }

    private function resolveTargetLogger(mixed $logger): mixed
    {
        if (! is_object($logger)) {
            return null;
        }

        if (method_exists($logger, 'pushProcessor')) {
            return $logger;
        }

        if (method_exists($logger, 'getLogger')) {
            $getLogger = new ReflectionMethod($logger, 'getLogger');
            if ($getLogger->isPublic()) {
                $inner = $getLogger->invoke($logger);
                if (is_object($inner) && method_exists($inner, 'pushProcessor')) {
                    return $inner;
                }
            }
        }

        return null;
    }

    private function createContainerProxy(?Container $container): object
    {
        return new readonly class($container)
        {
            public function __construct(
                private ?Container $container,
            ) {}

            public function __invoke(mixed $record): mixed
            {
                $resolvedContainer = $this->container ?? IlluminateContainer::getInstance();
                $processor = $resolvedContainer->bound(RedactingLogProcessor::class)
                    ? $resolvedContainer->make(RedactingLogProcessor::class)
                    : new RedactingLogProcessor;

                return $processor($record);
            }
        };
    }

    private function alreadyAttached(object $target, object $candidate): bool
    {
        if (! method_exists($target, 'getProcessors')) {
            return false;
        }

        $getProcessors = new ReflectionMethod($target, 'getProcessors');
        if (! $getProcessors->isPublic()) {
            return false;
        }

        $existing = $getProcessors->invoke($target);
        if (! is_array($existing)) {
            return false;
        }

        foreach ($existing as $item) {
            if ($this->processor !== null) {
                if ($item === $candidate) {
                    return true;
                }

                continue;
            }

            if (is_object($item) && $item::class === $candidate::class) {
                return true;
            }
        }

        return false;
    }
}
