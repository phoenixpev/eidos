<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class InvalidSchemaDefinitionException extends FormBuilderException
{
    public const ERROR_CODE = 'invalid_schema_definition';

    public const STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'The form schema definition is invalid.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }
}
