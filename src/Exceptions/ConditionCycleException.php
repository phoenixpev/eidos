<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class ConditionCycleException extends FormBuilderException
{
    public const ERROR_CODE = 'condition_cycle';

    public const STATUS_CODE = 422;

    /**
     * @param  list<string>  $cycle
     */
    public function __construct(
        public readonly array $cycle,
        ?string $message = null,
        ?\Throwable $previous = null,
    ) {
        $path = implode(' → ', $cycle);
        $resolvedMessage = $message ?? "Circular condition or formula dependency detected: {$path}.";

        parent::__construct($resolvedMessage, self::ERROR_CODE, self::STATUS_CODE, ['cycle' => $cycle], $previous);
    }
}
