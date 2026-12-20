<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class InvalidContextTokenException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_context_token';

    public const STATUS_CODE = 403;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'The form context token is invalid or has expired.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }
}
