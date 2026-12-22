<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\FormErrorCode;
use Throwable;

final class InvalidDestinationConfigException extends FormBuilderException
{
    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'Invalid destination configuration.',
        string $errorCode = FormErrorCode::InvalidDestinationConfig->value,
        int $statusCode = 422,
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, $errorCode, $statusCode, $context, $previous, $details);
    }
}
