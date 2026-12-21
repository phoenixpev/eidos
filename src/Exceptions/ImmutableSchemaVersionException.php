<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Throwable;

final class ImmutableSchemaVersionException extends FormBuilderException
{
    public const ERROR_CODE = 'immutable_schema_version';

    public const STATUS_CODE = 409;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'Archived schema versions are immutable and cannot be updated.',
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous, $details);
    }

    public static function forHash(string $schemaHash): self
    {
        return new self(
            message: 'Archived schema versions are immutable and cannot be updated.',
            context: ['schema_hash' => $schemaHash],
            details: ['schema_hash' => $schemaHash],
        );
    }
}
