<?php

declare(strict_types=1);

namespace Eidos\Forms\Security;

use Illuminate\Container\Container as IlluminateContainer;

final class FormLogRedactionTap
{
    public function __construct(
        private readonly ?RedactingLogProcessor $processor = null,
    ) {}

    /**
     * Attach RedactingLogProcessor to a Laravel/Monolog logger channel when supported.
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

        $processor = $this->resolveProcessor();

        if ($this->alreadyAttached($target, $processor)) {
            return;
        }

        $pushProcessor = [$target, 'pushProcessor'];
        if (is_callable($pushProcessor)) {
            $pushProcessor($processor);
        }
    }

    private function isEnabled(): bool
    {
        $container = IlluminateContainer::getInstance();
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
            $getLogger = [$logger, 'getLogger'];
            if (is_callable($getLogger)) {
                $inner = $getLogger();
                if (is_object($inner) && method_exists($inner, 'pushProcessor')) {
                    return $inner;
                }
            }
        }

        return null;
    }

    private function resolveProcessor(): RedactingLogProcessor
    {
        if ($this->processor !== null) {
            return $this->processor;
        }

        $container = IlluminateContainer::getInstance();
        if ($container->bound(RedactingLogProcessor::class)) {
            $resolved = $container->make(RedactingLogProcessor::class);
            if ($resolved instanceof RedactingLogProcessor) {
                return $resolved;
            }
        }

        return new RedactingLogProcessor;
    }

    private function alreadyAttached(object $target, RedactingLogProcessor $processor): bool
    {
        if (! method_exists($target, 'getProcessors')) {
            return false;
        }

        $getProcessors = [$target, 'getProcessors'];
        if (! is_callable($getProcessors)) {
            return false;
        }

        $existing = $getProcessors();
        if (! is_array($existing)) {
            return false;
        }

        foreach ($existing as $item) {
            if ($item === $processor) {
                return true;
            }
        }

        return false;
    }
}
