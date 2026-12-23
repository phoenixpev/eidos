<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class InvalidFieldConfigurationException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_field_configuration';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'Field configuration is invalid.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }
}
