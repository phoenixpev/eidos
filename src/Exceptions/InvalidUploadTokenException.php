<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class InvalidUploadTokenException extends FormBuilderException
{
    public const ERROR_CODE = 'upload_not_found';

    public const STATUS_CODE = 404;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'The requested upload could not be found.',
        string $errorCode = self::ERROR_CODE,
        int $statusCode = self::STATUS_CODE,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $statusCode, $context, $previous);
    }
}
