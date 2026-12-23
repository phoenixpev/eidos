<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class ContextVariableResolutionException extends FormBuilderException
{
    public const ERROR_CODE = 'context_variable_resolution_failed';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'Failed to resolve context variable.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }
}
