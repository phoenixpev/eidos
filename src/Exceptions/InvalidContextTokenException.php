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
        string $errorCode = self::ERROR_CODE,
        int $statusCode = self::STATUS_CODE,
    ) {
        parent::__construct($message, $errorCode, $statusCode, $context, $previous);
    }
}
