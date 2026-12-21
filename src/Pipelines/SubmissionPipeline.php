<?php

declare(strict_types=1);

namespace Eidos\Forms\Pipelines;

use Closure;
use Eidos\Forms\Contracts\SubmissionStepContract;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class SubmissionPipeline
{
    public function __construct(private readonly ?Container $container = null) {}

    /**
     * @param  list<class-string<SubmissionStepContract>|SubmissionStepContract|Closure(SubmissionContext, Closure): mixed|callable(SubmissionContext, Closure): mixed>  $steps
     * @param  Closure(SubmissionContext): mixed  $destination
     */
    public function run(SubmissionContext $context, array $steps, Closure $destination): mixed
    {
        $pipeline = $destination;

        foreach (array_reverse($steps) as $step) {
            $next = $pipeline;
            $pipeline = function (SubmissionContext $ctx) use ($step, $next): mixed {
                $resolved = $this->resolveStep($step);

                if ($resolved instanceof SubmissionStepContract) {
                    return $resolved->handle($ctx, $next);
                }

                if ($resolved instanceof Closure) {
                    return $resolved($ctx, $next);
                }

                if (is_object($resolved) && is_callable($resolved)) {
                    return $resolved($ctx, $next);
                }

                throw new InvalidArgumentException('Submission pipeline steps must implement SubmissionStepContract, be a Closure, or be an invokable object.');
            };
        }

        return $pipeline($context);
    }

    private function resolveStep(mixed $step): mixed
    {
        if (is_string($step)) {
            if ($step === '') {
                throw new InvalidArgumentException('Submission pipeline step class name must not be empty.');
            }

            $container = $this->container ?? IlluminateContainer::getInstance();

            return $container->make($step);
        }

        return $step;
    }
}
