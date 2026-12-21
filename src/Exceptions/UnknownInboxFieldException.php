<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Throwable;

final class UnknownInboxFieldException extends FormBuilderException
{
    public const ERROR_CODE = 'unknown_inbox_field';

    public const STATUS_CODE = 422;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'The requested inbox field is unknown or not projected.',
        array $context = [],
        ?Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous, $details);
    }

    public static function forField(string $fieldPath): self
    {
        return new self(
            message: "Inbox field [{$fieldPath}] is unknown or not projected for querying.",
            context: ['field' => $fieldPath],
            details: ['field' => $fieldPath],
        );
    }
}
